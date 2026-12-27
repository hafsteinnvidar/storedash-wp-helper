<?php
/**
 * Rewards credit ledger.
 *
 * The ledger table is the source of truth for customer balances. Credit-holding
 * rows (earn, manual, migrate, and positive reverse rows created when a refund
 * is returned as credit) carry a `remaining` column that is decremented FIFO
 * (soonest expiry first, then oldest) by spend / adjust / reverse / expire rows,
 * which carry `remaining = NULL` and record the touched rows in JSON `meta`.
 *
 * Balance = SUM(remaining) of unexpired credit-holding rows — so correctness
 * never depends on the expiry cron having run.
 *
 * Every write is idempotent via the UNIQUE `idem_key` column: a second call with
 * the same key returns the existing row and touches nothing.
 *
 * Every write that inserts a row or changes remaining / meta / customer_key sets the
 * row's `revision` = GREATEST(revision + 1, now in UNIX microseconds) in SQL,
 * so it rises on every change even under clock skew. Webhooks (row and each
 * affected[] entry) and the credit/ledger feed carry it; the Storedash mirror
 * applies only newer revisions and reconciles via feed_since_revision().
 *
 * Credit belongs to the account: shopper paths (credit/me, cart state,
 * checkout reserve) read and consume through the `*_for_user()` variants,
 * which select rows by `user_id`. The email-keyed reads stay only for the
 * merchant view (`credit/balance?email=`) and the feed; a merchant adjust
 * resolves the email to its account and uses consume_for_user().
 * `customer_key` is still written on every row (merchant views, webhooks,
 * Supabase mirror) and follows account email changes via rekey_user().
 *
 * Storage access goes through the protected `db_*` primitives so the FIFO /
 * idempotency logic can be unit-tested against an in-memory double.
 *
 * @package StoreDash\Credit
 * @since   1.17.0
 */

namespace StoreDash\Credit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_Error;

/**
 * Ledger operations.
 *
 * @since 1.17.0
 */
class Ledger {

	/**
	 * Row types (contract B).
	 */
	const TYPE_EARN    = 'earn';
	const TYPE_SPEND   = 'spend';
	const TYPE_REVERSE = 'reverse';
	const TYPE_EXPIRE  = 'expire';

	/**
	 * Rows one expiry batch selects (db_due_rows LIMIT).
	 */
	const EXPIRE_BATCH = 500;
	const TYPE_MANUAL  = 'manual';
	const TYPE_ADJUST  = 'adjust';
	const TYPE_MIGRATE = 'migrate';

	/**
	 * Table name (with prefix).
	 *
	 * @var string
	 */
	protected $table;

	/**
	 * Currency code written on new rows.
	 *
	 * @var string
	 */
	protected $currency;

	/**
	 * Constructor.
	 *
	 * @param string|null $currency Currency code (defaults to the store currency).
	 */
	public function __construct( $currency = null ) {
		global $wpdb;
		$this->table    = isset( $wpdb->prefix ) ? $wpdb->prefix . 'storedash_credit_ledger' : 'storedash_credit_ledger';
		$this->currency = null !== $currency ? (string) $currency : ( function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '' );
	}

	/**
	 * Normalize an email into the ledger customer key.
	 *
	 * @param string $email Email address.
	 * @return string Lower-cased, trimmed; '' when empty.
	 */
	public static function customer_key( $email ): string {
		return strtolower( trim( (string) $email ) );
	}

	/**
	 * Current UTC time in MySQL format.
	 *
	 * @return string
	 */
	protected function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * Current time in UNIX microseconds, as a digit string (no 32-bit int
	 * overflow). Floor for a row's next `revision`.
	 *
	 * @return string
	 */
	protected function now_revision(): string {
		$parts = explode( ' ', microtime() ); // "0.12345600 1764500000".
		return $parts[1] . substr( sprintf( '%.6F', (float) $parts[0] ), 2, 6 );
	}

	// ── Reads ─────────────────────────────────────────────────────────────

	/**
	 * Spendable balance for a customer.
	 *
	 * @internal Tests only; use open_summary() / open_summary_for_user().
	 *
	 * @param string $customer_key Customer key.
	 * @return float
	 */
	public function balance( string $customer_key ): float {
		if ( '' === $customer_key ) {
			return 0.0;
		}
		return round( $this->db_sum_open( $customer_key, $this->now() ), 4 );
	}

	/**
	 * Soonest-expiring open credit for a customer.
	 *
	 * @internal Tests only; use open_summary() / open_summary_for_user().
	 *
	 * @param string $customer_key Customer key.
	 * @return array|null { amount: float, at: string (UTC MySQL) } or null.
	 */
	public function expiring_next( string $customer_key ) {
		return $this->first_expiring( $this->open_rows( $customer_key ) );
	}

	/**
	 * First row with an expiry in a FIFO-ordered open-rows list.
	 *
	 * @param object[] $rows Open rows.
	 * @return array|null { amount, at } or null.
	 */
	protected function first_expiring( array $rows ) {
		foreach ( $rows as $row ) {
			if ( ! empty( $row->expires_at ) ) {
				return array(
					'amount' => (float) $row->remaining,
					'at'     => (string) $row->expires_at,
				);
			}
		}
		return null;
	}

	/**
	 * Open (unexpired, remaining > 0) credit rows, FIFO order.
	 *
	 * @param string $customer_key Customer key.
	 * @return object[]
	 */
	public function open_rows( string $customer_key ): array {
		if ( '' === $customer_key ) {
			return array();
		}
		return $this->db_open_rows( $customer_key, $this->now(), false );
	}

	/**
	 * Latest ledger entries for a customer.
	 *
	 * @param string $customer_key Customer key.
	 * @param int    $limit        Max rows.
	 * @return object[]
	 */
	public function entries( string $customer_key, int $limit = 50 ): array {
		if ( '' === $customer_key ) {
			return array();
		}
		return $this->db_rows_for_customer( $customer_key, $limit );
	}

	/**
	 * Balance + soonest expiry from ONE read of the open rows (audit
	 * 2026-12-02 CI-24). remaining is DECIMAL(19,4), so the rounded PHP sum
	 * equals SQL SUM.
	 *
	 * @param string $customer_key Customer key.
	 * @return array { balance: float, expiring_next: array|null }
	 */
	public function open_summary( string $customer_key ): array {
		return $this->summarize( $this->open_rows( $customer_key ) );
	}

	/**
	 * open_summary() for an account (rows stamped with its user id).
	 *
	 * @param int $user_id WordPress user id.
	 * @return array { balance: float, expiring_next: array|null }
	 */
	public function open_summary_for_user( int $user_id ): array {
		return $this->summarize( $this->open_rows_for_user( $user_id ) );
	}

	/**
	 * Sum + first expiring of FIFO-ordered open rows.
	 *
	 * @param object[] $rows Open rows.
	 * @return array { balance: float, expiring_next: array|null }
	 */
	protected function summarize( array $rows ): array {
		$sum = 0.0;
		foreach ( $rows as $row ) {
			$sum += (float) $row->remaining;
		}
		return array(
			'balance'       => round( $sum, 4 ),
			'expiring_next' => $this->first_expiring( $rows ),
		);
	}

	/**
	 * Spendable balance of an account (rows stamped with its user id).
	 *
	 * @param int $user_id WordPress user id.
	 * @return float
	 */
	public function balance_for_user( int $user_id ): float {
		if ( $user_id <= 0 ) {
			return 0.0;
		}
		return round( $this->db_sum_open_for_user( $user_id, $this->now() ), 4 );
	}

	/**
	 * Open credit rows of an account, FIFO order.
	 *
	 * @param int $user_id WordPress user id.
	 * @return object[]
	 */
	public function open_rows_for_user( int $user_id ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		return $this->db_open_rows_for_user( $user_id, $this->now(), false );
	}

	/**
	 * Latest ledger entries of an account.
	 *
	 * @param int $user_id WordPress user id.
	 * @param int $limit   Max rows.
	 * @return object[]
	 */
	public function entries_for_user( int $user_id, int $limit = 50 ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		return $this->db_rows_for_user( $user_id, $limit );
	}

	/**
	 * Reconciliation feed: rows created since a moment, oldest first.
	 *
	 * @param string $since_utc UTC MySQL datetime ('' = beginning of time).
	 * @param int    $page      1-based page.
	 * @param int    $per_page  Page size.
	 * @return array { rows: object[], total: int }
	 */
	public function feed( string $since_utc, int $page, int $per_page ): array {
		$page     = max( 1, $page );
		$per_page = max( 1, min( 500, $per_page ) );
		return array(
			'rows'  => $this->db_rows_since( $since_utc, ( $page - 1 ) * $per_page, $per_page ),
			'total' => $this->db_count_since( $since_utc ),
		);
	}

	/**
	 * Reconciliation feed by revision: rows inserted or changed at/after a
	 * revision, ordered by (revision, id). Keyset: pass the last row's revision
	 * + id as since_revision + after_id to get the rows strictly after it.
	 *
	 * @param string $since_revision Digit string (UNIX microseconds); '0' = all rows.
	 * @param int    $after_id       0 = include rows AT since_revision; else only ids above it there.
	 * @param int    $page           1-based page.
	 * @param int    $per_page       Page size.
	 * @return array { rows: object[], total: int }
	 */
	public function feed_since_revision( string $since_revision, int $after_id, int $page, int $per_page ): array {
		$page     = max( 1, $page );
		$per_page = max( 1, min( 500, $per_page ) );
		$after_id = max( 0, $after_id );
		return array(
			'rows'  => $this->db_rows_since_revision( $since_revision, $after_id, ( $page - 1 ) * $per_page, $per_page ),
			'total' => $this->db_count_since_revision( $since_revision, $after_id ),
		);
	}

	/**
	 * Fetch a row by id.
	 *
	 * @param int $id Row id.
	 * @return object|null
	 */
	public function get( int $id ) {
		return $this->db_get( $id );
	}

	/**
	 * Fetch a row by idempotency key.
	 *
	 * @param string $idem_key Idempotency key.
	 * @return object|null
	 */
	public function find_by_idem( string $idem_key ) {
		return $this->db_find_by_idem( $idem_key );
	}

	// ── Writes ────────────────────────────────────────────────────────────

	/**
	 * Add a credit-holding row (earn / manual / migrate / refund-as-credit).
	 *
	 * @param array $args {
	 *     @type string      $customer_key Required.
	 *     @type string      $idem_key     Required.
	 *     @type float       $amount       Required, > 0.
	 *     @type string      $type         earn|manual|migrate|reverse (default earn).
	 *     @type int|null    $user_id
	 *     @type int|null    $order_id
	 *     @type int|null    $refund_id
	 *     @type string|null $rule_id
	 *     @type string|null $note
	 *     @type string|null $expires_at   UTC MySQL datetime or null.
	 *     @type array       $meta
	 * }
	 * @return array|WP_Error { row: object, affected: array, created: bool }
	 */
	public function add_credit( array $args ) {
		$amount = round( (float) ( $args['amount'] ?? 0 ), 4 );
		if ( empty( $args['customer_key'] ) || empty( $args['idem_key'] ) ) {
			return new WP_Error( 'storedash_credit_invalid', 'customer_key and idem_key are required' );
		}
		if ( $amount <= 0 ) {
			return new WP_Error( 'storedash_credit_invalid_amount', 'Amount must be greater than zero' );
		}

		$existing = $this->db_find_by_idem( $args['idem_key'] );
		if ( $existing ) {
			return $this->result( $existing, array(), false );
		}

		$type = $args['type'] ?? self::TYPE_EARN;
		if ( ! in_array( $type, array( self::TYPE_EARN, self::TYPE_MANUAL, self::TYPE_MIGRATE, self::TYPE_REVERSE ), true ) ) {
			$type = self::TYPE_EARN;
		}

		$id = $this->db_insert( $this->new_row( $args, $type, $amount, $amount ) );
		if ( ! $id ) {
			// UNIQUE(idem_key) race: another request inserted first.
			$existing = $this->db_find_by_idem( $args['idem_key'] );
			return $existing ? $this->result( $existing, array(), false ) : new WP_Error( 'storedash_credit_db', 'Failed to insert ledger row' );
		}

		return $this->result( $this->db_get( $id ), array(), true );
	}

	/**
	 * Consume credit FIFO by email (customer key), whoever the rows belong to.
	 *
	 * No production caller: checkout spends and merchant adjusts go through
	 * consume_for_user(). This variant also takes rows with no user id (unclaimed
	 * guest credit under the same email), which the accounts-only rule forbids
	 * for any shopper or merchant spend — never build a spend path on it.
	 *
	 * Runs inside a transaction with the open rows locked (SELECT … FOR UPDATE),
	 * so two concurrent checkouts cannot both spend the same credit.
	 *
	 * @internal Tests only; use consume_for_user().
	 *
	 * @param string $customer_key Customer key.
	 * @param float  $amount       Positive amount to consume.
	 * @param array  $args         idem_key (required), type (spend|adjust), user_id, order_id, note, meta.
	 * @return array|WP_Error { row, affected: [{id, remaining, revision}], created }.
	 *                        WP_Error 'storedash_credit_insufficient' when balance < amount.
	 */
	public function consume( string $customer_key, float $amount, array $args ) {
		return $this->consume_scoped( $customer_key, null, $amount, $args );
	}

	/**
	 * Consume an account's credit FIFO (checkout spend, merchant adjust).
	 *
	 * Only rows stamped with this user id are touched, so credit sitting under
	 * the same email without the account (an unclaimed guest row) can never be
	 * spent by whoever registered that email.
	 *
	 * @param int    $user_id      WordPress user id (> 0).
	 * @param string $customer_key Key written on the new row (the account email).
	 * @param float  $amount       Positive amount to consume.
	 * @param array  $args         As consume(); user_id is forced to $user_id.
	 * @return array|WP_Error Same shape as consume().
	 */
	public function consume_for_user( int $user_id, string $customer_key, float $amount, array $args ) {
		if ( $user_id <= 0 ) {
			return new WP_Error( 'storedash_credit_invalid', 'user_id is required' );
		}
		$args['user_id'] = $user_id;
		return $this->consume_scoped( $customer_key, $user_id, $amount, $args );
	}

	/**
	 * Shared consume body. Open rows come from the user id when given,
	 * otherwise from the customer key.
	 *
	 * @param string   $customer_key Customer key (written on the new row).
	 * @param int|null $user_id      Scope to this account's rows; null = by key.
	 * @param float    $amount       Positive amount.
	 * @param array    $args         See consume().
	 * @return array|WP_Error
	 */
	protected function consume_scoped( string $customer_key, ?int $user_id, float $amount, array $args ) {
		$amount = round( $amount, 4 );
		if ( '' === $customer_key || empty( $args['idem_key'] ) ) {
			return new WP_Error( 'storedash_credit_invalid', 'customer_key and idem_key are required' );
		}
		if ( $amount <= 0 ) {
			return new WP_Error( 'storedash_credit_invalid_amount', 'Amount must be greater than zero' );
		}

		$type = ( isset( $args['type'] ) && self::TYPE_ADJUST === $args['type'] ) ? self::TYPE_ADJUST : self::TYPE_SPEND;

		$existing = $this->db_find_by_idem( $args['idem_key'] );
		if ( $existing ) {
			return $this->result( $existing, $this->affected_from_meta( $existing ), false );
		}

		$this->db_begin();
		try {
			$existing = $this->db_find_by_idem( $args['idem_key'] );
			if ( $existing ) {
				$this->db_commit();
				return $this->result( $existing, $this->affected_from_meta( $existing ), false );
			}

			$open      = null === $user_id
				? $this->db_open_rows( $customer_key, $this->now(), true )
				: $this->db_open_rows_for_user( $user_id, $this->now(), true );
			$available = 0.0;
			foreach ( $open as $row ) {
				$available += (float) $row->remaining;
			}

			if ( ! Money::gte( $available, $amount ) ) {
				$this->db_rollback();
				// A call with the same key may have committed while this one waited
				// for the lock: its row is the answer, not "insufficient" (CI-22).
				$existing = $this->db_find_by_idem( $args['idem_key'] );
				if ( $existing ) {
					return $this->result( $existing, $this->affected_from_meta( $existing ), false );
				}
				return new WP_Error(
					'storedash_credit_insufficient',
					'Insufficient rewards credit',
					array(
						'available' => round( $available, 4 ),
						'requested' => $amount,
					)
				);
			}

			$allocation = self::allocate_fifo( $open, $amount );
			$affected   = array();
			foreach ( $allocation as $row_id => $taken ) {
				$new_remaining = round( (float) $this->open_row_remaining( $open, $row_id ) - $taken, 4 );
				$revision      = $this->db_update_remaining( (int) $row_id, max( 0.0, $new_remaining ) );
				$affected[]    = $this->affected_entry( (int) $row_id, max( 0.0, $new_remaining ), $revision );
			}

			$meta                 = isset( $args['meta'] ) && is_array( $args['meta'] ) ? $args['meta'] : array();
			$meta['allocated']    = $allocation;
			$args['meta']         = $meta;
			$args['customer_key'] = $customer_key;

			$id = $this->db_insert( $this->new_row( $args, $type, -$amount, null ) );
			if ( ! $id ) {
				$this->db_rollback();
				$existing = $this->db_find_by_idem( $args['idem_key'] );
				return $existing ? $this->result( $existing, $this->affected_from_meta( $existing ), false ) : new WP_Error( 'storedash_credit_db', 'Failed to insert ledger row' );
			}

			$this->db_commit();
			return $this->result( $this->db_get( $id ), $affected, true );
		} catch ( \Throwable $e ) {
			$this->db_rollback();
			return new WP_Error( 'storedash_credit_db', $e->getMessage() );
		}
	}

	/**
	 * Return part of a spend as a fresh credit-holding row (money refund of an
	 * order part-paid with credit).
	 *
	 * Credit whose earning order was refunded / cancelled while it was spent
	 * here (`clawback_owed` on the earn row) is kept instead of handed back, as
	 * release_order() does (audit 2026-12-24 CI-13). The new row holds the rest
	 * and is written even when nothing is left (amount and remaining 0), so a
	 * replay never settles the same debt twice.
	 *
	 * Which earn rows the refund covers is recorded on all three sides:
	 * - new row:   `gross` (what the refund covered, before debt), `from` (earn
	 *              row id → credit this row holds for it), `clawed_on_release`
	 *              (earn row id → debt settled);
	 * - spend row: `refund_credited` (earn row id → gross already returned), so
	 *              neither a later refund nor a release counts it again;
	 * - earn row:  `refund_credit_rows` (ids of the new rows), so reverse_earn()
	 *              can take the credit back from there.
	 *
	 * @param int   $spend_id Spend row id.
	 * @param float $gross    Credit the refund covers, before any debt (> 0).
	 * @param array $args     As add_credit(); amount and type are set here.
	 * @return array|WP_Error|null { row, affected, created }; null when the spend was already released.
	 */
	public function refund_spend_as_credit( int $spend_id, float $gross, array $args ) {
		$gross = round( $gross, 4 );
		if ( empty( $args['customer_key'] ) || empty( $args['idem_key'] ) ) {
			return new WP_Error( 'storedash_credit_invalid', 'customer_key and idem_key are required' );
		}
		if ( $gross <= 0 ) {
			return new WP_Error( 'storedash_credit_invalid_amount', 'Amount must be greater than zero' );
		}

		$existing = $this->db_find_by_idem( $args['idem_key'] );
		if ( $existing ) {
			return $this->result( $existing, array(), false );
		}

		$this->db_begin();
		try {
			// Same lock order as release_order(): the spend, then its earn rows.
			$spend      = $this->db_get( $spend_id, true );
			$spend_meta = $spend ? $this->decode_meta( $spend ) : array();
			if ( ! empty( $spend_meta['released'] ) ) {
				$this->db_rollback();
				return null;
			}

			$returned  = $this->amount_map( $spend_meta, 'partial_restored' );
			$credited  = $this->amount_map( $spend_meta, 'refund_credited' );
			$earns     = array();
			$available = array();
			foreach ( $this->amount_map( $spend_meta, 'allocated' ) as $row_id => $taken ) {
				$left = round( $taken - ( $returned[ $row_id ] ?? 0.0 ) - ( $credited[ $row_id ] ?? 0.0 ), 4 );
				if ( $left <= Money::EPSILON ) {
					continue; // All of it is back already.
				}
				$earn = $this->db_get( $row_id, true );
				if ( $earn ) {
					$earns[ $row_id ]     = $earn;
					$available[ $row_id ] = $left;
				}
			}

			// Debt first, then hand back the rest in the order it was spent.
			$left   = $gross;
			$clawed = array();
			$from   = array();
			foreach ( $earns as $row_id => $earn ) {
				$owed = (float) ( $this->decode_meta( $earn )['clawback_owed'] ?? 0 );
				$net  = round( min( $owed, $available[ $row_id ], $left ), 4 );
				if ( $net > Money::EPSILON ) {
					$clawed[ $row_id ]    = $net;
					$available[ $row_id ] = round( $available[ $row_id ] - $net, 4 );
					$left                 = round( $left - $net, 4 );
				}
			}
			$net_credit = $left > Money::EPSILON ? $left : 0.0;
			foreach ( $available as $row_id => $can_return ) {
				$part = round( min( $can_return, $left ), 4 );
				if ( $part > Money::EPSILON ) {
					$from[ $row_id ] = $part;
					$left            = round( $left - $part, 4 );
				}
			}

			$meta          = isset( $args['meta'] ) && is_array( $args['meta'] ) ? $args['meta'] : array();
			$meta['gross'] = $gross;
			if ( ! empty( $from ) ) {
				$meta['from'] = $from;
			}
			if ( ! empty( $clawed ) ) {
				$meta['clawed_on_release'] = $clawed;
			}
			$args['meta'] = $meta;

			$id = $this->db_insert( $this->new_row( $args, self::TYPE_REVERSE, $net_credit, $net_credit ) );
			if ( ! $id ) {
				$this->db_rollback();
				$existing = $this->db_find_by_idem( $args['idem_key'] );
				return $existing ? $this->result( $existing, array(), false ) : new WP_Error( 'storedash_credit_db', 'Failed to insert ledger row' );
			}

			$affected = array();
			foreach ( $earns as $row_id => $earn ) {
				$covered = round( ( $clawed[ $row_id ] ?? 0.0 ) + ( $from[ $row_id ] ?? 0.0 ), 4 );
				if ( $covered <= 0 ) {
					continue;
				}
				$credited[ $row_id ] = round( ( $credited[ $row_id ] ?? 0.0 ) + $covered, 4 );
				$earn_meta           = $this->decode_meta( $earn );
				if ( isset( $clawed[ $row_id ] ) ) {
					$earn_meta['clawback_owed'] = round( (float) $earn_meta['clawback_owed'] - $clawed[ $row_id ], 4 );
				}
				if ( isset( $from[ $row_id ] ) ) {
					$earn_meta['refund_credit_rows']   = isset( $earn_meta['refund_credit_rows'] ) && is_array( $earn_meta['refund_credit_rows'] ) ? $earn_meta['refund_credit_rows'] : array();
					$earn_meta['refund_credit_rows'][] = $id;
				}
				$revision   = $this->db_update_meta( $row_id, $earn_meta );
				$affected[] = $this->affected_entry( $row_id, (float) $earn->remaining, $revision );
			}
			if ( ! empty( $affected ) ) {
				$spend_meta['refund_credited'] = $credited;
				$this->db_update_meta( $spend_id, $spend_meta );
			}

			$this->db_commit();
			return $this->result( $this->db_get( $id ), $affected, true );
		} catch ( \Throwable $e ) {
			$this->db_rollback();
			return new WP_Error( 'storedash_credit_db', $e->getMessage() );
		}
	}

	/**
	 * Release the credit consumed by an order (cancelled / failed order), or
	 * part of it (items returned on a fully credit-paid order).
	 *
	 * Restores `remaining` on exactly the rows the spend row took from (rows
	 * that have since expired are not restored — that credit is gone) and
	 * writes a positive `reverse` row with `remaining = NULL` whose amount is
	 * what was actually restored (0 when everything expired; the row is still
	 * written so the spend is marked released).
	 *
	 * What earlier partial releases already gave back is tracked per touched
	 * row in the spend's meta (`partial_restored`), so neither a later partial
	 * nor the final full release restores the same credit twice. A partial
	 * release marks the spend released (and its row meta `final`) only once
	 * everything it took is back.
	 *
	 * A full release that could not restore credit because it expired while
	 * the order held it records that amount in its row meta
	 * (`expired_skipped`, absent when nothing expired; under a cap only the
	 * part of the cap expiry ate). That credit did pay for the order, so a
	 * later re-reserve for the same order must not take it again.
	 *
	 * @param int        $order_id Order id.
	 * @param string     $idem_key Idempotency key (release:{order_id}[:n], release_refund:{refund_id}).
	 * @param array      $args     user_id, note.
	 * @param float|null $cap      Restore at most this much in total; null = everything still held.
	 * @param bool       $partial  Partial release: leave the spend unreleased unless it is all back.
	 * @return array|WP_Error|null { row, affected, created }; null when nothing to release.
	 */
	public function release_order( int $order_id, string $idem_key, array $args = array(), ?float $cap = null, bool $partial = false ) {
		$existing = $this->db_find_by_idem( $idem_key );
		if ( $existing ) {
			return $this->result( $existing, $this->affected_from_meta( $existing ), false );
		}

		$spend = $this->latest_unreleased_spend( $order_id );
		if ( ! $spend ) {
			return null;
		}

		$this->db_begin();
		try {
			$existing = $this->db_find_by_idem( $idem_key );
			if ( $existing ) {
				$this->db_commit();
				return $this->result( $existing, $this->affected_from_meta( $existing ), false );
			}

			// Re-read the spend under lock: a release with another idem key may
			// have changed its meta since the read above (audit 2026-12-14 CI-6).
			$spend      = $this->db_get( (int) $spend->id, true );
			$spend_meta = $spend ? $this->decode_meta( $spend ) : array();
			if ( ! $spend || ! empty( $spend_meta['released'] ) ) {
				$this->db_rollback();
				return null;
			}

			$allocation = $this->affected_from_meta( $spend, 'allocated' );
			$before     = array();
			if ( isset( $spend_meta['partial_restored'] ) && is_array( $spend_meta['partial_restored'] ) ) {
				foreach ( $spend_meta['partial_restored'] as $id => $amt ) {
					$before[ (int) $id ] = (float) $amt;
				}
			}
			// Returned as refund credit already (refund_spend_as_credit()).
			$credited = $this->amount_map( $spend_meta, 'refund_credited' );
			$affected = array();
			$restored = 0.0;
			$per_row  = array();
			$clawed   = array();
			$expired  = 0.0;
			$cap_left = null === $cap ? null : round( max( 0.0, $cap ), 4 );
			$now      = $this->now();

			foreach ( $allocation as $row_id => $taken ) {
				if ( null !== $cap_left && $cap_left <= Money::EPSILON ) {
					break;
				}
				$held = round( (float) $taken - ( $before[ (int) $row_id ] ?? 0.0 ) - ( $credited[ (int) $row_id ] ?? 0.0 ), 4 );
				if ( $held <= Money::EPSILON ) {
					continue; // Already given back by an earlier partial release or refund.
				}
				$earn = $this->db_get( (int) $row_id, true );
				if ( ! $earn ) {
					continue;
				}
				if ( ! empty( $earn->expires_at ) && $earn->expires_at <= $now ) {
					$expired += $held;
					continue; // Expired meanwhile — cannot come back.
				}
				$give = null === $cap_left ? $held : round( min( $held, $cap_left ), 4 );
				if ( null !== $cap_left ) {
					$cap_left = round( $cap_left - $give, 4 );
				}
				$per_row[ (int) $row_id ] = $give;

				// Credit its earning order's refund/cancel could not claw back
				// (it was spent here) is kept now instead of restored (CI-6).
				$earn_meta     = $this->decode_meta( $earn );
				$owed          = round( (float) ( $earn_meta['clawback_owed'] ?? 0 ), 4 );
				$net           = $owed > Money::EPSILON ? round( min( $give, $owed ), 4 ) : 0.0;
				$back          = round( $give - $net, 4 );
				$new_remaining = round( (float) $earn->remaining + $back, 4 );
				if ( $net > 0 ) {
					$earn_meta['clawback_owed'] = round( $owed - $net, 4 );
					$clawed[ (int) $row_id ]    = $net;
					$revision                   = $back > 0
						? $this->db_update_remaining_meta( (int) $row_id, $new_remaining, $earn_meta )
						: $this->db_update_meta( (int) $row_id, $earn_meta );
				} else {
					$revision = $this->db_update_remaining( (int) $row_id, $new_remaining );
				}
				$restored  += $back;
				$affected[] = $this->affected_entry( (int) $row_id, $new_remaining, $revision );
			}

			$after = $before;
			foreach ( $per_row as $id => $give ) {
				$after[ $id ] = round( ( $after[ $id ] ?? 0.0 ) + $give, 4 );
			}
			$final = ! $partial || round( array_sum( $allocation ) - array_sum( $after ) - array_sum( $credited ), 4 ) <= Money::EPSILON;

			$meta = array(
				'released_spend_id' => (int) $spend->id,
				'allocated'         => ( null === $cap && empty( $before ) && empty( $credited ) ) ? $allocation : $per_row,
				'restored'          => $restored,
			);
			if ( null !== $cap ) {
				$meta['cap'] = round( $cap, 4 );
			}
			if ( ! empty( $clawed ) ) {
				$meta['clawed_on_release'] = $clawed;
			}
			// Full release only: what expiry kept from coming back (capped at the
			// part of the cap no live row filled).
			$expired = null === $cap_left ? round( $expired, 4 ) : round( min( $expired, $cap_left ), 4 );
			if ( ! $partial && $expired > Money::EPSILON ) {
				$meta['expired_skipped'] = $expired;
			}
			if ( $partial ) {
				$meta['partial'] = true;
				$meta['final']   = $final;
			}
			$row_args = array(
				'customer_key' => $spend->customer_key,
				'user_id'      => $args['user_id'] ?? $spend->user_id,
				'order_id'     => $order_id,
				'idem_key'     => $idem_key,
				'note'         => $args['note'] ?? null,
				'meta'         => $meta,
			);

			$id = $this->db_insert( $this->new_row( $row_args, self::TYPE_REVERSE, $restored, null ) );
			if ( ! $id ) {
				$this->db_rollback();
				$existing = $this->db_find_by_idem( $idem_key );
				return $existing ? $this->result( $existing, $this->affected_from_meta( $existing ), false ) : new WP_Error( 'storedash_credit_db', 'Failed to insert ledger row' );
			}

			if ( $partial || ! empty( $before ) ) {
				$spend_meta['partial_restored'] = $after;
			}
			if ( $final ) {
				$spend_meta['released'] = (int) $id;
			}
			$this->db_update_meta( (int) $spend->id, $spend_meta );

			$this->db_commit();
			return $this->result( $this->db_get( $id ), $affected, true );
		} catch ( \Throwable $e ) {
			$this->db_rollback();
			return new WP_Error( 'storedash_credit_db', $e->getMessage() );
		}
	}

	/**
	 * Claw back part of an earned row (refund).
	 *
	 * Decrements the earn row's `remaining` (capped at what is left) and writes a
	 * negative `reverse` row. Credit that was spent and came back through a refund
	 * sits in another row (refund_spend_as_credit()): what the earn row cannot
	 * cover is taken from there, up to the part that row holds for this earn
	 * (audit 2026-12-24 CI-13). Such a row is lowered in the same transaction and
	 * listed in `allocated`; meta `earn_id` always names the earn reversed.
	 *
	 * What could not be taken because it was already spent is remembered on the
	 * earn row (meta `clawback_owed`, a target capped at what was never
	 * reversed; `reversed_total`; `clawback_keys` per idem key so a replay adds
	 * nothing). When the spend that used it is later released, release_order()
	 * keeps that part instead of restoring it (audit 2026-12-02 CI-6).
	 *
	 * @param int    $earn_row_id Earn row id.
	 * @param float  $amount      Requested claw-back (positive).
	 * @param string $idem_key    Idempotency key (reverse:{refund_id}).
	 * @param array  $args        refund_id, order_id, user_id, note.
	 * @return array|WP_Error|null { row, affected, created }; null when nothing left to reverse.
	 */
	public function reverse_earn( int $earn_row_id, float $amount, string $idem_key, array $args = array() ) {
		$existing = $this->db_find_by_idem( $idem_key );
		if ( $existing ) {
			return $this->result( $existing, $this->affected_from_meta( $existing ), false );
		}

		$this->db_begin();
		try {
			$earn = $this->db_get( $earn_row_id, true );
			if ( ! $earn || null === $earn->remaining ) {
				$this->db_rollback();
				return null;
			}
			$earn_meta = $this->decode_meta( $earn );
			if ( isset( $earn_meta['clawback_keys'] ) && is_array( $earn_meta['clawback_keys'] ) && array_key_exists( $idem_key, $earn_meta['clawback_keys'] ) ) {
				// Replay of a claw-back that found nothing to take: its debt is on
				// record, and may since have been settled. Never take it again. (A row
				// exists only when the same call just committed in parallel.)
				$this->db_rollback();
				$existing = $this->db_find_by_idem( $idem_key );
				return $existing ? $this->result( $existing, $this->affected_from_meta( $existing ), false ) : null;
			}
			$amount    = round( max( 0.0, $amount ), 4 );
			$expired   = ! empty( $earn->expires_at ) && $earn->expires_at <= $this->now();
			$from_earn = $expired ? 0.0 : round( min( (float) $earn->remaining, $amount ), 4 );
			$replaced  = $this->take_from_refund_credit( $earn_row_id, $earn_meta, round( $amount - $from_earn, 4 ) );
			$take      = round( $from_earn + array_sum( $replaced['taken'] ), 4 );
			if ( $expired ) {
				if ( $take <= 0 ) {
					// Expired (maybe not swept yet): worthless, nothing to claw back (CI-7).
					$this->db_rollback();
					return null;
				}
				$amount = $take; // No debt on expired credit.
			}
			$earn_meta = $this->clawback_meta( $earn, $idem_key, $amount, $take );
			if ( $take <= 0 ) {
				if ( null === $earn_meta ) {
					$this->db_rollback();
					return null;
				}
				$this->db_update_meta( $earn_row_id, $earn_meta );
				$this->db_commit();
				return null;
			}

			$new_remaining = round( (float) $earn->remaining - $from_earn, 4 );
			$revision      = $this->db_update_remaining_meta( $earn_row_id, $new_remaining, $earn_meta );
			$allocated     = ( $from_earn > 0 ? array( $earn_row_id => $from_earn ) : array() ) + $replaced['taken'];
			$affected      = array_merge( array( $this->affected_entry( $earn_row_id, $new_remaining, $revision ) ), $replaced['affected'] );

			$row_args = array(
				'customer_key' => $earn->customer_key,
				'user_id'      => $args['user_id'] ?? $earn->user_id,
				'order_id'     => $args['order_id'] ?? $earn->order_id,
				'refund_id'    => $args['refund_id'] ?? null,
				'rule_id'      => $earn->rule_id,
				'idem_key'     => $idem_key,
				'note'         => $args['note'] ?? null,
				'meta'         => array(
					'allocated' => $allocated,
					'earn_id'   => $earn_row_id,
				),
			);

			$id = $this->db_insert( $this->new_row( $row_args, self::TYPE_REVERSE, -$take, null ) );
			if ( ! $id ) {
				$this->db_rollback();
				$existing = $this->db_find_by_idem( $idem_key );
				return $existing ? $this->result( $existing, $this->affected_from_meta( $existing ), false ) : new WP_Error( 'storedash_credit_db', 'Failed to insert ledger row' );
			}

			$this->db_commit();
			return $this->result( $this->db_get( $id ), $affected, true );
		} catch ( \Throwable $e ) {
			$this->db_rollback();
			return new WP_Error( 'storedash_credit_db', $e->getMessage() );
		}
	}

	/**
	 * Take a claw-back from the refund credit rows that hold an earn row's
	 * credit now. Runs inside reverse_earn()'s transaction, earn row locked.
	 *
	 * @param int   $earn_row_id Earn row id.
	 * @param array $earn_meta   Its meta (`refund_credit_rows`; absent = none).
	 * @param float $amount      Most to take.
	 * @return array { taken: row id => amount, affected: array[] }
	 */
	private function take_from_refund_credit( int $earn_row_id, array $earn_meta, float $amount ): array {
		$out = array(
			'taken'    => array(),
			'affected' => array(),
		);
		$ids = isset( $earn_meta['refund_credit_rows'] ) && is_array( $earn_meta['refund_credit_rows'] ) ? $earn_meta['refund_credit_rows'] : array();
		foreach ( $ids as $row_id ) {
			if ( $amount <= Money::EPSILON ) {
				break;
			}
			$row_id = (int) $row_id;
			$row    = $this->db_get( $row_id, true );
			if ( ! $row || null === $row->remaining || ( ! empty( $row->expires_at ) && $row->expires_at <= $this->now() ) ) {
				continue;
			}
			$meta = $this->decode_meta( $row );
			$from = $this->amount_map( $meta, 'from' );
			$take = round( min( $from[ $earn_row_id ] ?? 0.0, (float) $row->remaining, $amount ), 4 );
			if ( $take <= Money::EPSILON ) {
				continue;
			}
			$from[ $earn_row_id ]    = round( $from[ $earn_row_id ] - $take, 4 );
			$meta['from']            = $from;
			$new_remaining           = round( (float) $row->remaining - $take, 4 );
			$revision                = $this->db_update_remaining_meta( $row_id, $new_remaining, $meta );
			$out['taken'][ $row_id ] = $take;
			$out['affected'][]       = $this->affected_entry( $row_id, $new_remaining, $revision );
			$amount                  = round( $amount - $take, 4 );
		}
		return $out;
	}

	/**
	 * Expire at most EXPIRE_BATCH due rows (credit-holding rows whose expiry
	 * has passed).
	 *
	 * Bookkeeping only — the balance query already ignores expired rows. Writes
	 * one `expire` row per earn row (idem expire:{earn_id}) and zeroes `remaining`.
	 *
	 * Each row is re-read under lock inside its transaction, so a claw-back
	 * that landed after the batch SELECT is not counted again in the expire
	 * row (audit 2026-12-02 CI-25).
	 *
	 * @return array { results: array[], selected: int, progressed: int } —
	 *               progressed = rows expired or self-healed (CI-9: the cron
	 *               loops while full batches make progress).
	 */
	public function expire_batch(): array {
		$results    = array();
		$now        = $this->now();
		$due_rows   = $this->db_due_rows( $now );
		$progressed = 0;

		foreach ( $due_rows as $due ) {
			$idem     = 'expire:' . (int) $due->id;
			$existing = $this->db_find_by_idem( $idem );
			if ( $existing ) {
				// Expire row already written (previous run died mid-way): self-heal remaining.
				try {
					$this->db_update_remaining( (int) $due->id, 0.0 );
					++$progressed;
				} catch ( \Throwable $e ) {
					\StoreDash_Helpers::log_message( 'Rewards credit expiry self-heal failed: ' . $e->getMessage(), 'error', array( 'row_id' => (int) $due->id ) );
				}
				continue;
			}

			$this->db_begin();
			try {
				$locked = $this->db_get( (int) $due->id, true );
				if ( ! $locked || null === $locked->remaining || round( (float) $locked->remaining, 4 ) <= 0 ) {
					$this->db_rollback();
					continue;
				}
				$remaining = round( (float) $locked->remaining, 4 );

				$revision = $this->db_update_remaining( (int) $due->id, 0.0 );
				$id       = $this->db_insert(
					$this->new_row(
						array(
							'customer_key' => $locked->customer_key,
							'user_id'      => $locked->user_id,
							'order_id'     => $locked->order_id,
							'rule_id'      => $locked->rule_id,
							'idem_key'     => $idem,
							'meta'         => array( 'allocated' => array( (int) $due->id => $remaining ) ),
						),
						self::TYPE_EXPIRE,
						-$remaining,
						null
					)
				);
				if ( ! $id ) {
					$this->db_rollback();
					continue;
				}
				$this->db_commit();
				++$progressed;
				$results[] = $this->result(
					$this->db_get( $id ),
					array( $this->affected_entry( (int) $due->id, 0.0, $revision ) ),
					true
				);
			} catch ( \Throwable $e ) {
				$this->db_rollback();
				\StoreDash_Helpers::log_message( 'Rewards credit expiry failed: ' . $e->getMessage(), 'error', array( 'row_id' => (int) $due->id ) );
			}
		}

		return array(
			'results'    => $results,
			'selected'   => count( $due_rows ),
			'progressed' => $progressed,
		);
	}

	/**
	 * Move an account's rows to its new email after an account email change.
	 *
	 * Every row stamped with the user id whose customer_key differs from the
	 * new key gets the new key and a bumped revision, in one locked
	 * transaction. Rows without the user id (guest rows under the old email)
	 * are never touched: they were not proven to be this account's.
	 *
	 * @param int    $user_id WordPress user id.
	 * @param string $new_key New customer key (lower-cased email).
	 * @return object[] The changed rows as stored after the write.
	 */
	public function rekey_user( int $user_id, string $new_key ): array {
		$new_key = self::customer_key( $new_key );
		if ( $user_id <= 0 || '' === $new_key ) {
			return array();
		}

		$this->db_begin();
		try {
			$ids = array();
			foreach ( $this->db_user_rows_not_keyed( $user_id, $new_key, true ) as $row ) {
				$this->db_update_customer_key( (int) $row->id, $new_key );
				$ids[] = (int) $row->id;
			}
			$this->db_commit();
		} catch ( \Throwable $e ) {
			$this->db_rollback();
			\StoreDash_Helpers::log_message( 'Rewards credit re-key failed: ' . $e->getMessage(), 'error', array( 'user_id' => $user_id ) );
			return array();
		}

		$out = array();
		foreach ( $ids as $id ) {
			$row = $this->db_get( $id );
			if ( $row ) {
				$out[] = $row;
			}
		}
		return $out;
	}

	// ── Pure helpers ──────────────────────────────────────────────────────

	/**
	 * FIFO allocation of an amount across open rows.
	 *
	 * Pure function — unit tested. Rows must already be in FIFO order.
	 *
	 * @param object[] $rows   Open rows with `id` and `remaining`.
	 * @param float    $amount Amount to allocate.
	 * @return array Map of row id => amount taken (only rows that were touched).
	 */
	public static function allocate_fifo( array $rows, float $amount ): array {
		$left       = round( $amount, 4 );
		$allocation = array();

		foreach ( $rows as $row ) {
			if ( $left <= Money::EPSILON ) {
				break;
			}
			$remaining = (float) $row->remaining;
			if ( $remaining <= 0 ) {
				continue;
			}
			$take = round( min( $remaining, $left ), 4 );
			if ( $take <= 0 ) {
				continue;
			}
			$allocation[ (int) $row->id ] = $take;
			$left                         = round( $left - $take, 4 );
		}

		return $allocation;
	}

	/**
	 * Read the `allocated` (or any) map out of a row's JSON meta as [{id, remaining}]
	 * or as the raw id => amount map.
	 *
	 * @param object $row Ledger row.
	 * @param string $key 'affected' returns [{id, remaining}] shape derived from the
	 *                    stored allocation; 'allocated' returns id => taken map.
	 * @return array
	 */
	protected function affected_from_meta( $row, string $key = 'affected' ): array {
		$meta      = $this->decode_meta( $row );
		$allocated = isset( $meta['allocated'] ) && is_array( $meta['allocated'] ) ? $meta['allocated'] : array();

		if ( 'allocated' === $key ) {
			$out = array();
			foreach ( $allocated as $id => $taken ) {
				$out[ (int) $id ] = (float) $taken;
			}
			return $out;
		}

		// Re-read current remaining for the touched rows (idempotent replays
		// report the live state, never a stale snapshot).
		$out = array();
		foreach ( $allocated as $id => $taken ) {
			$earn  = $this->db_get( (int) $id );
			$out[] = $this->affected_entry( (int) $id, $earn ? (float) $earn->remaining : 0.0, $earn->revision ?? null );
		}
		return $out;
	}

	/**
	 * One affected[] entry. `revision` (the touched row's revision after the
	 * change) is left out when unknown, so the mirror falls back to applying it.
	 *
	 * @param int        $id        Touched row id.
	 * @param float      $remaining Its remaining after the change.
	 * @param mixed|null $revision  Its revision after the change.
	 * @return array { id, remaining[, revision] }
	 */
	protected function affected_entry( int $id, float $remaining, $revision ): array {
		$entry = array(
			'id'        => $id,
			'remaining' => $remaining,
		);
		if ( null !== $revision && '' !== (string) $revision ) {
			$entry['revision'] = (string) $revision;
		}
		return $entry;
	}

	/**
	 * Decode a row's JSON meta.
	 *
	 * @param object $row Ledger row.
	 * @return array
	 */
	protected function decode_meta( $row ): array {
		if ( empty( $row->meta ) ) {
			return array();
		}
		$decoded = is_array( $row->meta ) ? $row->meta : json_decode( (string) $row->meta, true );
		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * A row id => amount map out of decoded row meta (empty when absent).
	 *
	 * @param array  $meta Decoded meta.
	 * @param string $key  Meta key.
	 * @return array
	 */
	private function amount_map( array $meta, string $key ): array {
		$out = array();
		if ( isset( $meta[ $key ] ) && is_array( $meta[ $key ] ) ) {
			foreach ( $meta[ $key ] as $id => $amount ) {
				$out[ (int) $id ] = (float) $amount;
			}
		}
		return $out;
	}

	/**
	 * Earn row meta after a claw-back request, or null when nothing changes.
	 *
	 * @param object $earn     Locked earn row.
	 * @param string $idem_key Claw-back idem key.
	 * @param float  $amount   Requested claw-back.
	 * @param float  $take     What is actually taken now.
	 * @return array|null
	 */
	protected function clawback_meta( $earn, string $idem_key, float $amount, float $take ): ?array {
		$meta     = $this->decode_meta( $earn );
		$keys     = isset( $meta['clawback_keys'] ) && is_array( $meta['clawback_keys'] ) ? $meta['clawback_keys'] : array();
		$reversed = round( (float) ( $meta['reversed_total'] ?? 0 ), 4 );
		$owed     = round( (float) ( $meta['clawback_owed'] ?? 0 ), 4 );
		$short    = round( max( 0.0, $amount ) - $take, 4 );
		$new_owed = round( max( 0.0, min( $owed + $short, (float) $earn->amount - $reversed - $take ) ), 4 );
		if ( $take <= 0 && abs( $new_owed - $owed ) <= Money::EPSILON ) {
			return null;
		}

		$keys[ $idem_key ]      = $short;
		$meta['reversed_total'] = round( $reversed + $take, 4 );
		$meta['clawback_owed']  = $new_owed;
		$meta['clawback_keys']  = $keys;
		return $meta;
	}

	/**
	 * The most recent spend row for an order that has not been released.
	 *
	 * @param int $order_id Order id.
	 * @return object|null
	 */
	protected function latest_unreleased_spend( int $order_id ) {
		$rows = $this->db_spend_rows_for_order( $order_id );
		$last = null;
		foreach ( $rows as $row ) {
			$meta = $this->decode_meta( $row );
			if ( empty( $meta['released'] ) ) {
				$last = $row;
			}
		}
		return $last;
	}

	/**
	 * Remaining of a row in an already-fetched open-rows list.
	 *
	 * @param object[] $open   Open rows.
	 * @param int      $row_id Row id.
	 * @return float
	 */
	private function open_row_remaining( array $open, $row_id ): float {
		foreach ( $open as $row ) {
			if ( (int) $row->id === (int) $row_id ) {
				return (float) $row->remaining;
			}
		}
		return 0.0;
	}

	/**
	 * Build a row array for insertion.
	 *
	 * @param array      $args      Caller args.
	 * @param string     $type      Row type.
	 * @param float      $amount    Signed amount.
	 * @param float|null $remaining Remaining (credit-holding rows) or null.
	 * @return array
	 */
	protected function new_row( array $args, string $type, float $amount, $remaining ): array {
		$expires_at = $args['expires_at'] ?? null;
		return array(
			'customer_key' => (string) $args['customer_key'],
			'user_id'      => ! empty( $args['user_id'] ) ? (int) $args['user_id'] : null,
			'type'         => $type,
			'amount'       => round( $amount, 4 ),
			'remaining'    => null === $remaining ? null : round( $remaining, 4 ),
			'currency'     => $this->currency,
			'order_id'     => ! empty( $args['order_id'] ) ? (int) $args['order_id'] : null,
			'refund_id'    => ! empty( $args['refund_id'] ) ? (int) $args['refund_id'] : null,
			'rule_id'      => ! empty( $args['rule_id'] ) ? substr( (string) $args['rule_id'], 0, 36 ) : null,
			'note'         => isset( $args['note'] ) && '' !== $args['note'] ? (string) $args['note'] : null,
			'meta'         => isset( $args['meta'] ) && is_array( $args['meta'] ) && ! empty( $args['meta'] ) ? wp_json_encode( $args['meta'] ) : null,
			'expires_at'   => ( is_string( $expires_at ) && '' !== $expires_at ) ? $expires_at : null,
			'idem_key'     => substr( (string) $args['idem_key'], 0, 191 ),
			'created_at'   => $this->now(),
			'revision'     => $this->now_revision(),
		);
	}

	/**
	 * Uniform result shape.
	 *
	 * @param object $row      Ledger row.
	 * @param array  $affected Affected rows [{id, remaining}].
	 * @param bool   $created  Whether this call created the row.
	 * @return array
	 */
	protected function result( $row, array $affected, bool $created ): array {
		return array(
			'row'      => $row,
			'affected' => $affected,
			'created'  => $created,
		);
	}

	// ── Storage primitives ($wpdb) — overridden by the unit-test double ─────

	/**
	 * Find by idempotency key.
	 *
	 * @param string $idem_key Key.
	 * @return object|null
	 */
	protected function db_find_by_idem( string $idem_key ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix + literal.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->table} WHERE idem_key = %s", $idem_key ) );
		return $row ? $row : null;
	}

	/**
	 * Fetch by id, optionally locking the row.
	 *
	 * @param int  $id   Row id.
	 * @param bool $lock SELECT … FOR UPDATE (inside a transaction).
	 * @return object|null
	 */
	protected function db_get( int $id, bool $lock = false ) {
		global $wpdb;
		$suffix = $lock ? ' FOR UPDATE' : '';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix + literal; suffix is a literal.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->table} WHERE id = %d{$suffix}", $id ) );
		if ( $lock && '' !== (string) $wpdb->last_error ) {
			// Lock wait timeout / deadlock: InnoDB rolled the transaction back,
			// so stop instead of carrying on in autocommit (CI-8).
			throw new \RuntimeException( (string) $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- DB error text; caught inside the ledger and logged / returned as WP_Error, never echoed as HTML.
		}
		return $row ? $row : null;
	}

	/**
	 * Insert a row.
	 *
	 * @param array $row Column => value.
	 * @return int Inserted id, 0 on failure.
	 */
	protected function db_insert( array $row ): int {
		global $wpdb;
		$formats = array();
		foreach ( $row as $key => $value ) {
			if ( null === $value ) {
				$formats[] = null; // wpdb::insert writes NULL for null values.
			} elseif ( in_array( $key, array( 'user_id', 'order_id', 'refund_id' ), true ) ) {
				$formats[] = '%d';
			} elseif ( in_array( $key, array( 'amount', 'remaining' ), true ) ) {
				$formats[] = '%f';
			} else {
				$formats[] = '%s';
			}
		}
		$ok = $wpdb->insert( $this->table, $row, $formats );
		if ( false === $ok ) {
			\StoreDash_Helpers::log_message( 'Rewards credit ledger insert failed: ' . $wpdb->last_error, 'error', array( 'idem_key' => $row['idem_key'] ?? '' ) );
			return 0;
		}
		return (int) $wpdb->insert_id;
	}

	/**
	 * Update a row's remaining and bump its revision.
	 *
	 * @param int   $id        Row id.
	 * @param float $remaining New remaining.
	 * @return string|null The row's revision after the write.
	 */
	protected function db_update_remaining( int $id, float $remaining ): ?string {
		global $wpdb;
		$ok = $wpdb->query(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix + literal.
				"UPDATE {$this->table} SET remaining = %f, revision = GREATEST(revision + 1, CAST(%s AS UNSIGNED)) WHERE id = %d",
				round( $remaining, 4 ),
				$this->now_revision(),
				$id
			)
		);
		if ( false === $ok ) {
			throw new \RuntimeException( (string) $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- DB error text; caught inside the ledger and logged / returned as WP_Error, never echoed as HTML.
		}
		return $this->db_get_revision( $id );
	}

	/**
	 * Set a row's `remaining` and JSON meta in one write (one revision bump).
	 *
	 * @param int   $id        Row id.
	 * @param float $remaining New remaining.
	 * @param array $meta      Meta.
	 * @return string|null The row's revision after the write.
	 */
	protected function db_update_remaining_meta( int $id, float $remaining, array $meta ): ?string {
		global $wpdb;
		$ok = $wpdb->query(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix + literal.
				"UPDATE {$this->table} SET remaining = %f, meta = %s, revision = GREATEST(revision + 1, CAST(%s AS UNSIGNED)) WHERE id = %d",
				round( $remaining, 4 ),
				wp_json_encode( $meta ),
				$this->now_revision(),
				$id
			)
		);
		if ( false === $ok ) {
			throw new \RuntimeException( (string) $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- DB error text; caught inside the ledger and logged / returned as WP_Error, never echoed as HTML.
		}
		return $this->db_get_revision( $id );
	}

	/**
	 * Replace a row's JSON meta and bump its revision.
	 *
	 * @param int   $id   Row id.
	 * @param array $meta Meta.
	 * @return string|null The row's revision after the write.
	 */
	protected function db_update_meta( int $id, array $meta ): ?string {
		global $wpdb;
		$ok = $wpdb->query(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix + literal.
				"UPDATE {$this->table} SET meta = %s, revision = GREATEST(revision + 1, CAST(%s AS UNSIGNED)) WHERE id = %d",
				wp_json_encode( $meta ),
				$this->now_revision(),
				$id
			)
		);
		if ( false === $ok ) {
			throw new \RuntimeException( (string) $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- DB error text; caught inside the ledger and logged / returned as WP_Error, never echoed as HTML.
		}
		return $this->db_get_revision( $id );
	}

	/**
	 * A row's current revision.
	 *
	 * @param int $id Row id.
	 * @return string|null
	 */
	protected function db_get_revision( int $id ): ?string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix + literal.
		$revision = $wpdb->get_var( $wpdb->prepare( "SELECT revision FROM {$this->table} WHERE id = %d", $id ) );
		return null === $revision ? null : (string) $revision;
	}

	/**
	 * Open credit-holding rows in FIFO order.
	 *
	 * @param string $customer_key Customer key.
	 * @param string $now          UTC MySQL datetime.
	 * @param bool   $lock         SELECT … FOR UPDATE.
	 * @return object[]
	 */
	protected function db_open_rows( string $customer_key, string $now, bool $lock ): array {
		global $wpdb;
		$suffix = $lock ? ' FOR UPDATE' : '';
		$rows   = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix + literal; suffix is a literal.
				"SELECT * FROM {$this->table}
				WHERE customer_key = %s AND remaining IS NOT NULL AND remaining > 0
				AND (expires_at IS NULL OR expires_at > %s)
				ORDER BY (expires_at IS NULL) ASC, expires_at ASC, created_at ASC, id ASC{$suffix}",
				$customer_key,
				$now
			)
		);
		if ( $lock && '' !== (string) $wpdb->last_error ) {
			// Failed locking read (deadlock / lock wait timeout): an empty result
			// here is not "no rows". Stop so the caller rolls back (CI-94).
			throw new \RuntimeException( (string) $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- DB error text; caught inside the ledger and logged / returned as WP_Error, never echoed as HTML.
		}
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Sum of open credit for a customer.
	 *
	 * @internal Only balance() reads it, and that is tests only.
	 *
	 * @param string $customer_key Customer key.
	 * @param string $now          UTC MySQL datetime.
	 * @return float
	 */
	protected function db_sum_open( string $customer_key, string $now ): float {
		global $wpdb;
		$sum = $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix + literal.
				"SELECT COALESCE(SUM(remaining), 0) FROM {$this->table}
				WHERE customer_key = %s AND remaining IS NOT NULL AND remaining > 0
				AND (expires_at IS NULL OR expires_at > %s)",
				$customer_key,
				$now
			)
		);
		return (float) $sum;
	}

	/**
	 * Open credit-holding rows of an account in FIFO order.
	 *
	 * @param int    $user_id WordPress user id.
	 * @param string $now     UTC MySQL datetime.
	 * @param bool   $lock    SELECT … FOR UPDATE.
	 * @return object[]
	 */
	protected function db_open_rows_for_user( int $user_id, string $now, bool $lock ): array {
		global $wpdb;
		$suffix = $lock ? ' FOR UPDATE' : '';
		$rows   = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix + literal; suffix is a literal.
				"SELECT * FROM {$this->table}
				WHERE user_id = %d AND remaining IS NOT NULL AND remaining > 0
				AND (expires_at IS NULL OR expires_at > %s)
				ORDER BY (expires_at IS NULL) ASC, expires_at ASC, created_at ASC, id ASC{$suffix}",
				$user_id,
				$now
			)
		);
		if ( $lock && '' !== (string) $wpdb->last_error ) {
			// Failed locking read (deadlock / lock wait timeout): an empty result
			// here is not "no rows". Stop so the caller rolls back (CI-94).
			throw new \RuntimeException( (string) $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- DB error text; caught inside the ledger and logged / returned as WP_Error, never echoed as HTML.
		}
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Sum of an account's open credit.
	 *
	 * @param int    $user_id WordPress user id.
	 * @param string $now     UTC MySQL datetime.
	 * @return float
	 */
	protected function db_sum_open_for_user( int $user_id, string $now ): float {
		global $wpdb;
		$sum = $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix + literal.
				"SELECT COALESCE(SUM(remaining), 0) FROM {$this->table}
				WHERE user_id = %d AND remaining IS NOT NULL AND remaining > 0
				AND (expires_at IS NULL OR expires_at > %s)",
				$user_id,
				$now
			)
		);
		return (float) $sum;
	}

	/**
	 * Latest rows of an account.
	 *
	 * @param int $user_id WordPress user id.
	 * @param int $limit   Max rows.
	 * @return object[]
	 */
	protected function db_rows_for_user( int $user_id, int $limit ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix + literal.
				"SELECT * FROM {$this->table} WHERE user_id = %d ORDER BY id DESC LIMIT %d",
				$user_id,
				max( 1, $limit )
			)
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * An account's rows whose customer_key is not the given key.
	 *
	 * @param int    $user_id WordPress user id.
	 * @param string $key     Customer key.
	 * @param bool   $lock    SELECT … FOR UPDATE.
	 * @return object[]
	 */
	protected function db_user_rows_not_keyed( int $user_id, string $key, bool $lock ): array {
		global $wpdb;
		$suffix = $lock ? ' FOR UPDATE' : '';
		$rows   = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix + literal; suffix is a literal.
				"SELECT * FROM {$this->table} WHERE user_id = %d AND customer_key <> %s ORDER BY id ASC{$suffix}",
				$user_id,
				$key
			)
		);
		if ( $lock && '' !== (string) $wpdb->last_error ) {
			// Failed locking read (deadlock / lock wait timeout): an empty result
			// here is not "no rows". Stop so the caller rolls back (CI-94).
			throw new \RuntimeException( (string) $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- DB error text; caught inside the ledger and logged / returned as WP_Error, never echoed as HTML.
		}
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Set a row's customer_key and bump its revision.
	 *
	 * @param int    $id  Row id.
	 * @param string $key Customer key.
	 * @return string|null The row's revision after the write.
	 */
	protected function db_update_customer_key( int $id, string $key ): ?string {
		global $wpdb;
		$ok = $wpdb->query(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix + literal.
				"UPDATE {$this->table} SET customer_key = %s, revision = GREATEST(revision + 1, CAST(%s AS UNSIGNED)) WHERE id = %d",
				$key,
				$this->now_revision(),
				$id
			)
		);
		if ( false === $ok ) {
			throw new \RuntimeException( (string) $wpdb->last_error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- DB error text; caught inside the ledger and logged / returned as WP_Error, never echoed as HTML.
		}
		return $this->db_get_revision( $id );
	}

	/**
	 * Credit-holding rows whose expiry has passed but still hold credit.
	 *
	 * @param string $now UTC MySQL datetime.
	 * @return object[]
	 */
	protected function db_due_rows( string $now ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix + literal.
				"SELECT * FROM {$this->table}
				WHERE remaining IS NOT NULL AND remaining > 0 AND expires_at IS NOT NULL AND expires_at <= %s
				ORDER BY expires_at ASC, id ASC LIMIT %d",
				$now,
				self::EXPIRE_BATCH
			)
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Latest rows for a customer.
	 *
	 * @param string $customer_key Customer key.
	 * @param int    $limit        Max rows.
	 * @return object[]
	 */
	protected function db_rows_for_customer( string $customer_key, int $limit ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix + literal.
				"SELECT * FROM {$this->table} WHERE customer_key = %s ORDER BY id DESC LIMIT %d",
				$customer_key,
				max( 1, $limit )
			)
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Rows created since a moment (oldest first, paged).
	 *
	 * @param string $since_utc UTC MySQL datetime or ''.
	 * @param int    $offset    Offset.
	 * @param int    $limit     Limit.
	 * @return object[]
	 */
	protected function db_rows_since( string $since_utc, int $offset, int $limit ): array {
		global $wpdb;
		if ( '' === $since_utc ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix + literal.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$this->table} ORDER BY id ASC LIMIT %d OFFSET %d", $limit, $offset ) );
		} else {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix + literal.
					"SELECT * FROM {$this->table} WHERE created_at >= %s ORDER BY id ASC LIMIT %d OFFSET %d",
					$since_utc,
					$limit,
					$offset
				)
			);
		}
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Count rows created since a moment.
	 *
	 * @param string $since_utc UTC MySQL datetime or ''.
	 * @return int
	 */
	protected function db_count_since( string $since_utc ): int {
		global $wpdb;
		if ( '' === $since_utc ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix + literal.
			return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$this->table}" );
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix + literal.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$this->table} WHERE created_at >= %s", $since_utc ) );
	}

	/**
	 * Rows at/after a revision, ordered by (revision, id), paged. With
	 * after_id > 0, rows AT since_revision only count when their id is above it.
	 *
	 * @param string $since_revision Digit string.
	 * @param int    $after_id       Keyset tie-break id.
	 * @param int    $offset         Offset.
	 * @param int    $limit          Limit.
	 * @return object[]
	 */
	protected function db_rows_since_revision( string $since_revision, int $after_id, int $offset, int $limit ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix + literal.
				"SELECT * FROM {$this->table}
				WHERE revision > CAST(%s AS UNSIGNED) OR (revision = CAST(%s AS UNSIGNED) AND id > %d)
				ORDER BY revision ASC, id ASC LIMIT %d OFFSET %d",
				$since_revision,
				$since_revision,
				$after_id,
				$limit,
				$offset
			)
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Count for db_rows_since_revision().
	 *
	 * @param string $since_revision Digit string.
	 * @param int    $after_id       Keyset tie-break id.
	 * @return int
	 */
	protected function db_count_since_revision( string $since_revision, int $after_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix + literal.
				"SELECT COUNT(*) FROM {$this->table}
				WHERE revision > CAST(%s AS UNSIGNED) OR (revision = CAST(%s AS UNSIGNED) AND id > %d)",
				$since_revision,
				$since_revision,
				$after_id
			)
		);
	}

	/**
	 * Spend rows for an order (oldest first).
	 *
	 * @param int $order_id Order id.
	 * @return object[]
	 */
	protected function db_spend_rows_for_order( int $order_id ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix + literal.
				"SELECT * FROM {$this->table} WHERE order_id = %d AND type = %s ORDER BY id ASC",
				$order_id,
				self::TYPE_SPEND
			)
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Credit an order's refunds returned as credit, before any debt that was
	 * settled from it (row meta `gross`; older rows without it: the amount).
	 *
	 * @param int $order_id Order id.
	 * @return float
	 */
	public function refunded_as_credit_total( int $order_id ): float {
		$total = 0.0;
		foreach ( $this->db_refund_credit_rows( $order_id ) as $row ) {
			$meta   = $this->decode_meta( $row );
			$total += (float) ( $meta['gross'] ?? $row->amount );
		}
		return round( $total, 4 );
	}

	/**
	 * Refund-as-credit rows of an order.
	 *
	 * @param int $order_id Order id.
	 * @return object[]
	 */
	protected function db_refund_credit_rows( int $order_id ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix + literal.
				"SELECT * FROM {$this->table}
				WHERE order_id = %d AND type = %s AND remaining IS NOT NULL AND idem_key LIKE %s",
				$order_id,
				self::TYPE_REVERSE,
				'refund_credit:%'
			)
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Begin a transaction.
	 */
	protected function db_begin(): void {
		global $wpdb;
		$wpdb->query( 'START TRANSACTION' );
	}

	/**
	 * Commit.
	 */
	protected function db_commit(): void {
		global $wpdb;
		$wpdb->query( 'COMMIT' );
	}

	/**
	 * Roll back.
	 */
	protected function db_rollback(): void {
		global $wpdb;
		$wpdb->query( 'ROLLBACK' );
	}
}
