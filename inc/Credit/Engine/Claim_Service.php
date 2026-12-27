<?php
/**
 * "Claim past orders": rewards credit for a new account's earlier guest orders,
 * once the shopper has proven they own the email.
 *
 * Guest orders never earn (Earn_Handler). When a store turns on
 * `claim_past_orders`, a new customer account (`woocommerce_created_customer`:
 * checkout signup, My Account signup, headless customer-auth/register) whose
 * email matches recent eligible guest orders gets a one-time claim link,
 * emailed by Storedash (`credit.claim_requested` webhook). The link opens the
 * account's credit page (`?credit_claim_token=`); nothing happens on opening
 * it. The claim runs on a POST made while logged in as that same account
 * (`POST storedash/v1/credit/claim` for headless storefronts, the My Account
 * form for classic stores — Claim_Form): it links the orders to the account
 * and earns each one (`earn:{order_id}`; expiry counts from the claim). An
 * order still on its way to the earn status is linked only and earns through
 * Earn_Handler's normal status hook when it gets there.
 * On WooCommerce 11+ a verified email (`woocommerce_customer_email_verified`,
 * incl. via password reset) runs the same claim without a link.
 *
 * The token proves the email, the login proves the account: both are needed,
 * because account registration does not verify the email. With the token
 * alone, someone who registered an account with another person's email would
 * receive that person's guest orders (addresses, phone) and credit the moment
 * the person — or their mail scanner — opened the link (audit 2026-12-07 MF-3).
 *
 * Nothing links guest orders before the email is proven: customer-auth/register
 * deliberately does not (security audit 2026-10-13 #12), and an unverified
 * account email must never reach guest credit (audit 2026-12-02 MF-5).
 *
 * Token: 32 random bytes (hex) in the link; the account stores only its sha256,
 * the email it was issued for and the expiry (user meta `_storedash_credit_claim`).
 * Single use; a newer account creation replaces it; an account email change
 * voids it.
 *
 * WordPress / WooCommerce access goes through protected seams so the logic is
 * unit tested against a double.
 *
 * @package StoreDash\Credit\Engine
 * @since   1.37.0
 */

namespace StoreDash\Credit\Engine;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use StoreDash\Credit\Credit_Webhook;
use StoreDash\Credit\Ledger;
use StoreDash\Credit\Money;
use StoreDash\Credit\Settings;

/**
 * Claim flow.
 *
 * @since 1.37.0
 */
class Claim_Service {

	/**
	 * User meta holding the pending claim token.
	 */
	const META_TOKEN = '_storedash_credit_claim';

	/**
	 * User meta holding the ids of orders a claim started but did not finish
	 * earning. A linked order is no longer a guest order, so without this list
	 * a retry could not find it again.
	 */
	const META_UNFINISHED = '_storedash_credit_claim_unfinished';

	/**
	 * Token lifetime (seconds): 7 days.
	 */
	const TOKEN_TTL = 604800;

	/**
	 * Seconds per day (the claim window is in days).
	 */
	const DAY = 86400;

	/**
	 * Most past orders one claim looks at.
	 */
	const MAX_ORDERS = 100;

	/**
	 * Claim requests allowed per account per window.
	 */
	const RATE_MAX    = 20;
	const RATE_WINDOW = 600;

	/**
	 * Storefront account page for rewards credit (relative to the storefront URL).
	 */
	const STOREFRONT_CREDIT_PATH = '/minar-sidur/inneign';

	/**
	 * Query arg carrying the raw token in the emailed link.
	 */
	const LINK_PARAM = 'credit_claim_token';

	/**
	 * WooCommerce's `source` for an account made on the block checkout's order
	 * confirmation page ("create account after checkout").
	 */
	const SOURCE_DELAYED_ACCOUNT = 'delayed-account-creation';

	/**
	 * Claim results: the `status` redeem() answers, and the suffix of the REST
	 * error code (`storedash_credit_claim_{status}`).
	 */
	const RESULT_OK      = 'ok';
	const RESULT_INVALID = 'invalid';
	const RESULT_EXPIRED = 'expired';
	const RESULT_USED    = 'used';
	const RESULT_FAILED  = 'failed';

	/**
	 * Earn handler (does the actual earning).
	 *
	 * @var Earn_Handler
	 */
	protected $earn;

	/**
	 * Constructor.
	 *
	 * @param Earn_Handler|null $earn Earn handler.
	 */
	public function __construct( $earn = null ) {
		$this->earn = $earn ? $earn : new Earn_Handler();
	}

	/**
	 * Hooks: [ hook, method, priority, accepted args ].
	 *
	 * The verified hook runs before WooCommerce's own
	 * `wc_update_new_customer_past_orders` (priority 10), which links EVERY guest
	 * order and would leave none with customer id 0 to claim. On WooCommerce
	 * before 11 the hook never fires, so adding it is harmless there.
	 *
	 * @return array[]
	 */
	public function hooks(): array {
		return array(
			array( 'woocommerce_created_customer', 'on_created_customer', 20, 2 ),
			array( 'woocommerce_customer_email_verified', 'on_email_verified', 5, 1 ),
		);
	}

	/**
	 * Register hooks.
	 */
	public function register_hooks(): void {
		foreach ( $this->hooks() as $hook ) {
			add_action( $hook[0], array( $this, $hook[1] ), $hook[2], $hook[3] );
		}
	}

	// ── Triggers ──────────────────────────────────────────────────────────

	/**
	 * New customer account: send a claim link when past guest orders would earn.
	 *
	 * Never throws — account creation must not fail because of this.
	 *
	 * Block checkout's "create account after checkout" creates the account
	 * first and links the order just placed to it right after this hook, so
	 * here that order still looks like a past guest order. For that source the
	 * request waits for the end of the PHP request: by then the order belongs
	 * to the account and the claim email no longer counts it. That order also
	 * earns then: its status hooks already ran while it was a guest order.
	 *
	 * @param int   $user_id       New user id.
	 * @param array $customer_data WooCommerce's new-customer data (`source`).
	 * @return array|null The `claim` object sent, or null when nothing was sent (or it was put off).
	 */
	public function on_created_customer( $user_id, $customer_data = array() ) {
		if ( is_array( $customer_data ) && self::SOURCE_DELAYED_ACCOUNT === ( $customer_data['source'] ?? '' ) ) {
			$this->defer(
				function () use ( $user_id ) {
					$this->earn_linked_orders( (int) $user_id );
					$this->on_created_customer( $user_id );
				}
			);
			return null;
		}
		try {
			return $this->request_claim( (int) $user_id );
		} catch ( \Throwable $e ) {
			\StoreDash_Helpers::log_message( 'Rewards credit claim request failed: ' . $e->getMessage(), 'error', array( 'user_id' => (int) $user_id ) );
			return null;
		}
	}

	/**
	 * Normal earn for the order(s) WooCommerce linked to an account made in this
	 * same request. Linking changes no status, so an order already at the earn
	 * status would otherwise never earn. Not a claim: `credit.earned`, the
	 * enabled-at cut-off applies and `claim_past_orders` does not matter.
	 *
	 * Never throws.
	 *
	 * @param int $user_id New user id.
	 */
	protected function earn_linked_orders( int $user_id ): void {
		if ( $user_id <= 0 ) {
			return; // Customer id 0 would match guest orders.
		}
		try {
			foreach ( $this->linked_order_ids( $user_id ) as $order_id ) {
				$this->earn->on_status( $order_id );
			}
		} catch ( \Throwable $e ) {
			\StoreDash_Helpers::log_message( 'Rewards credit earn after account creation failed: ' . $e->getMessage(), 'error', array( 'user_id' => $user_id ) );
		}
	}

	/**
	 * WooCommerce 11+ verified the account email: claim without a link.
	 *
	 * @param int $user_id User id.
	 * @return array|null claim()'s result, or null when off / it could not run.
	 */
	public function on_email_verified( $user_id ) {
		$user_id = (int) $user_id;
		if ( ! $this->claim_enabled() || $user_id <= 0 ) {
			return null;
		}
		try {
			$result = $this->claim( $user_id );
			// A pending link has nothing left to do, unless an order failed: then
			// it is how the shopper retries.
			if ( 0 === $result['failed'] ) {
				$token = $this->read_token( $user_id );
				if ( $token && empty( $token['used'] ) ) {
					$token['used'] = $this->now();
					$this->write_token( $user_id, $token );
				}
			}
			return $result;
		} catch ( \Throwable $e ) {
			\StoreDash_Helpers::log_message( 'Rewards credit verified-email claim failed: ' . $e->getMessage(), 'error', array( 'user_id' => $user_id ) );
			return null;
		}
	}

	/**
	 * Build + send the claim request for an account.
	 *
	 * @param int $user_id User id.
	 * @return array|null The `claim` object sent, or null.
	 */
	public function request_claim( int $user_id ) {
		if ( ! $this->claim_enabled() || $user_id <= 0 ) {
			return null;
		}
		$user = $this->get_user( $user_id );
		if ( ! $user ) {
			return null;
		}
		$email = Ledger::customer_key( (string) $user->user_email );
		if ( '' === $email ) {
			return null;
		}

		$estimate = $this->estimate( $email, $user_id );
		if ( $estimate['order_count'] <= 0 ) {
			return null;
		}

		$token = $this->issue_token( $user_id, $email );
		$claim = array(
			'user_id'             => $user_id,
			'email'               => $email,
			'first_name'          => $this->first_name( $user, $estimate['orders'] ),
			'claim_url'           => $this->claim_url( $token['raw'] ),
			'expires_at'          => gmdate( 'Y-m-d\TH:i:s\Z', $token['expires'] ),
			'order_count'         => $estimate['order_count'],
			'estimated_amount'    => Money::to_decimal_string( $estimate['amount'], wc_get_price_decimals() ),
			// The in-transit part of the above: earned when those orders reach
			// the earn status, not on the claim (the email says so).
			'pending_order_count' => $estimate['pending_order_count'],
			'pending_amount'      => Money::to_decimal_string( $estimate['pending_amount'], wc_get_price_decimals() ),
			'currency'            => $this->currency(),
			'token_id'            => substr( $token['hash'], 0, 12 ),
		);

		$this->send_webhook( $claim );
		return $claim;
	}

	// ── Eligibility + estimate ────────────────────────────────────────────

	/**
	 * Order statuses that count as earned for the store's earn setting.
	 *
	 * @param array $settings Normalized settings.
	 * @return string[]
	 */
	public static function earn_statuses( array $settings ): array {
		return 'processing' === ( $settings['earn_on_status'] ?? 'completed' )
			? array( 'processing', 'completed' )
			: array( 'completed' );
	}

	/**
	 * Statuses of an order still on its way to the earn status ("in transit").
	 *
	 * @param array $settings Normalized settings.
	 * @return string[]
	 */
	public static function in_transit_statuses( array $settings ): array {
		return 'processing' === ( $settings['earn_on_status'] ?? 'completed' )
			? array( 'on-hold' )
			: array( 'processing', 'on-hold' );
	}

	/**
	 * Past guest orders this email could claim: customer id 0, billing email =
	 * the email, created inside the claim window, at the earn status (or a
	 * later paid one), not earned yet, not fully refunded. Oldest first.
	 *
	 * Also the ones still in transit (in_transit_statuses()), which claim()
	 * links but does not earn: Earn_Handler's status hook earns them when they
	 * reach the earn status, like any account order. That hook skips orders
	 * created before credit was switched on, so an in-transit order from before
	 * then is left out here — neither counted in the email nor linked.
	 *
	 * @param string $email Customer key (lower-cased email).
	 * @return \WC_Order[]
	 */
	public function eligible_orders( string $email ): array {
		$settings = Settings::get();
		$email    = Ledger::customer_key( $email );
		if ( '' === $email ) {
			return array();
		}
		$in_transit = self::in_transit_statuses( $settings );
		$statuses   = array_merge( self::earn_statuses( $settings ), $in_transit );
		$since      = $this->now() - (int) $settings['claim_past_orders_days'] * self::DAY;
		$enabled_at = Settings::enabled_at();
		$earn_from  = '' !== $enabled_at ? strtotime( $enabled_at . ' UTC' ) : false;

		$out = array();
		foreach ( $this->find_candidate_orders( $email, $since, $statuses ) as $order ) {
			if ( ! $order instanceof \WC_Order || $order instanceof \WC_Order_Refund ) {
				continue;
			}
			if ( (int) $order->get_customer_id() !== 0 ) {
				continue;
			}
			if ( Ledger::customer_key( (string) $order->get_billing_email() ) !== $email ) {
				continue;
			}
			if ( ! in_array( $order->get_status(), $statuses, true ) ) {
				continue;
			}
			$created = $order->get_date_created();
			if ( ! $created || $created->getTimestamp() < $since ) {
				continue;
			}
			// In transit: only when Earn_Handler's status hook will earn it later
			// (same enabled-at cut-off as Earn_Handler::maybe_earn()).
			if ( in_array( $order->get_status(), $in_transit, true ) && ( false === $earn_from || $created->getTimestamp() < $earn_from ) ) {
				continue;
			}
			if ( '' !== (string) $order->get_meta( Earn_Handler::META_EARNED, true ) ) {
				continue;
			}
			$total = (float) $order->get_total();
			if ( $total > 0 && (float) $order->get_total_refunded() >= $total - Money::EPSILON ) {
				continue;
			}
			$out[] = $order;
			if ( count( $out ) >= self::MAX_ORDERS ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * What claiming would give this email (no writes). Orders that would earn
	 * nothing (no rule matches, excluded products) are left out of the count.
	 * Orders still in transit are counted with what they would earn today; that
	 * credit arrives when the order reaches the earn status, not on the claim.
	 *
	 * The orders are still guest orders here; claim() links each to the account
	 * before it earns. Pass that account so rules gated on the customer (role,
	 * first order) match the same way in both.
	 *
	 * `pending_order_count` / `pending_amount` are the in-transit share of
	 * `order_count` / `amount` (what arrives later, not on the claim).
	 *
	 * @param string $email   Customer key.
	 * @param int    $user_id Account the orders would be linked to (0 = score them as guest orders).
	 * @return array { order_count: int, amount: float, pending_order_count: int, pending_amount: float, orders: \WC_Order[] }
	 */
	public function estimate( string $email, int $user_id = 0 ): array {
		$settings      = Settings::get();
		$earn_statuses = self::earn_statuses( $settings );
		$orders        = array();
		$amount        = 0.0;
		$pending_count = 0;
		$pending       = 0.0;
		foreach ( $this->eligible_orders( $email ) as $order ) {
			$calc = $this->earn->calculate( $order, $settings, $user_id );
			if ( null === $calc ) {
				continue;
			}
			$orders[] = $order;
			$amount  += (float) $calc['amount'];
			// Same split as claim(): not at the earn status = earned later.
			if ( ! in_array( $order->get_status(), $earn_statuses, true ) ) {
				++$pending_count;
				$pending += (float) $calc['amount'];
			}
		}
		return array(
			'order_count'         => count( $orders ),
			'amount'              => round( $amount, 4 ),
			'pending_order_count' => $pending_count,
			'pending_amount'      => round( $pending, 4 ),
			'orders'              => $orders,
		);
	}

	// ── Claim ─────────────────────────────────────────────────────────────

	/**
	 * Link the account's eligible past guest orders to it and earn each one
	 * that is at the earn status. An order still in transit is linked only: it
	 * is an account order from now on, so Earn_Handler's status hook earns it
	 * when it gets there (`credit.earned`, like any account order).
	 *
	 * Safe to repeat: linked orders are no longer guest orders, and the earn is
	 * idempotent (`_storedash_credit_earned` + `earn:{order_id}`).
	 *
	 * The ids of the orders to earn are saved before anything is linked and
	 * removed as each one is done, so a repeat also finishes orders an earlier
	 * claim linked but could not earn. One failing order does not stop the rest.
	 *
	 * @param int $user_id User id.
	 * @return array { orders: int (linked now, or by an earlier unfinished claim), earned: int (earned now), amount: float (earned now), failed: int (left for a retry) }
	 */
	public function claim( int $user_id ): array {
		$out  = array(
			'orders' => 0,
			'earned' => 0,
			'amount' => 0.0,
			'failed' => 0,
		);
		$user = $this->get_user( $user_id );
		if ( ! $user ) {
			return $out;
		}
		$settings      = Settings::get();
		$earn_statuses = self::earn_statuses( $settings );
		$email         = Ledger::customer_key( (string) $user->user_email );

		$stored     = $this->read_unfinished( $user_id );
		$unfinished = $stored;
		$orders     = array();
		foreach ( $this->eligible_orders( $email ) as $order ) {
			$orders[ $order->get_id() ] = $order;
			if ( in_array( $order->get_status(), $earn_statuses, true ) ) {
				$unfinished[] = $order->get_id();
			}
		}
		$unfinished = array_values( array_unique( $unfinished ) );
		if ( $unfinished !== $stored ) {
			$this->write_unfinished( $user_id, $unfinished );
		}

		$keep = array();
		foreach ( array_unique( array_merge( array_keys( $orders ), $unfinished ) ) as $order_id ) {
			try {
				$order = $orders[ $order_id ] ?? $this->load_order( $order_id );
				if ( ! isset( $orders[ $order_id ] ) && ! $this->can_finish( $order, $user_id, $email, $earn_statuses ) ) {
					continue;
				}
				if ( 0 === (int) $order->get_customer_id() ) {
					$order = $this->link_for_claim( $order, $user );
				}
				++$out['orders'];
				if ( ! in_array( $order->get_status(), $earn_statuses, true ) ) {
					continue; // In transit: Earn_Handler's status hook earns it later.
				}
				$result = $this->earn->maybe_earn( $order, $settings, true );
				if ( is_array( $result ) && ! empty( $result['row'] ) ) {
					++$out['earned'];
					$out['amount'] += (float) $result['row']->amount;
				} elseif ( '' === (string) $order->get_meta( Earn_Handler::META_EARNED, true ) && null !== $this->earn->calculate( $order, $settings ) ) {
					// maybe_earn() answers null both for "nothing to earn" and for a
					// failed ledger write; this order would earn, so it was the latter.
					++$out['failed'];
					$keep[] = $order_id;
				}
			} catch ( \Throwable $e ) {
				\StoreDash_Helpers::log_message(
					'Rewards credit claim failed for an order: ' . $e->getMessage(),
					'error',
					array(
						'user_id'  => $user_id,
						'order_id' => $order_id,
					)
				);
				++$out['failed'];
				if ( in_array( $order_id, $unfinished, true ) ) {
					$keep[] = $order_id;
				}
			}
		}
		if ( $keep !== $unfinished ) {
			$this->write_unfinished( $user_id, $keep );
		}
		$out['amount'] = round( $out['amount'], 4 );
		return $out;
	}

	/**
	 * Whether an order from the unfinished list may still be claimed by this
	 * account: a guest order or already its own, with its email, at the earn
	 * status and not earned.
	 *
	 * @param mixed    $order         Order, or anything else when it is gone.
	 * @param int      $user_id       Account.
	 * @param string   $email         Account's customer key.
	 * @param string[] $earn_statuses Earn statuses.
	 * @return bool
	 */
	protected function can_finish( $order, int $user_id, string $email, array $earn_statuses ): bool {
		return $order instanceof \WC_Order
			&& ! $order instanceof \WC_Order_Refund
			&& in_array( (int) $order->get_customer_id(), array( 0, $user_id ), true )
			&& '' !== $email
			&& Ledger::customer_key( (string) $order->get_billing_email() ) === $email
			&& in_array( $order->get_status(), $earn_statuses, true )
			&& '' === (string) $order->get_meta( Earn_Handler::META_EARNED, true );
	}

	/**
	 * Link an order, tolerating an error raised after the link was saved (a
	 * listener on WooCommerce's past-order hook): the order then belongs to the
	 * account and must still earn.
	 *
	 * @param \WC_Order $order Guest order.
	 * @param object    $user  WP_User.
	 * @return \WC_Order The linked order.
	 * @throws \Throwable When the order was not linked.
	 */
	protected function link_for_claim( \WC_Order $order, $user ) {
		try {
			$this->link_order( $order, $user );
			return $order;
		} catch ( \Throwable $e ) {
			// Read it again: the object in hand carries the new customer id even
			// when saving it failed.
			$saved = $this->load_order( $order->get_id() );
			if ( ! $saved instanceof \WC_Order || (int) $saved->get_customer_id() !== (int) $user->ID ) {
				throw $e;
			}
			\StoreDash_Helpers::log_message(
				'Rewards credit claim: error after linking an order: ' . $e->getMessage(),
				'error',
				array(
					'user_id'  => (int) $user->ID,
					'order_id' => $order->get_id(),
				)
			);
			return $saved;
		}
	}

	/**
	 * Redeem a claim token for the logged-in account: verify, mark used, claim.
	 *
	 * `$user_id` must be the account the request is authenticated as — never a
	 * value from the request. The token was issued to one account, so a shopper
	 * logged in as any other account gets `invalid`.
	 *
	 * Rate limited per account, not per IP: a headless storefront calls this
	 * server-to-server, so every shopper of the store arrives from the same IP
	 * and one bucket would lock them all out. The IP is only the bucket when
	 * there is no account (logged out, which is refused anyway).
	 *
	 * @param int    $user_id Logged-in user id (0 = logged out → invalid).
	 * @param string $raw     Raw token from the link.
	 * @param string $ip      Client IP, used only when there is no account ('' = unknown, not limited).
	 * @return array|null { status: ok|invalid|expired|used|failed, orders, earned, amount },
	 *                    or null when the account is over the rate limit. `failed` =
	 *                    some orders are not done yet; the same link works again.
	 */
	public function redeem( int $user_id, string $raw, string $ip ) {
		$bucket = $user_id > 0 ? 'u' . $user_id : $ip;
		if ( '' !== $bucket && ! $this->rate_limit_ok( $bucket ) ) {
			return null;
		}

		$out = array(
			'status' => $this->claim_enabled() ? $this->verify( $user_id, $raw ) : self::RESULT_INVALID,
			'orders' => 0,
			'earned' => 0,
			'amount' => 0.0,
		);
		if ( self::RESULT_OK !== $out['status'] ) {
			return $out;
		}

		// Mark used before the work, so a double submit cannot run it twice; the
		// claim itself is idempotent anyway.
		$token         = $this->read_token( $user_id );
		$token['used'] = $this->now();
		$this->write_token( $user_id, $token );

		try {
			$claimed = $this->claim( $user_id );
		} catch ( \Throwable $e ) {
			\StoreDash_Helpers::log_message( 'Rewards credit claim failed: ' . $e->getMessage(), 'error', array( 'user_id' => $user_id ) );
			$claimed = array( 'failed' => 1 );
		}
		$failed = $claimed['failed'];
		unset( $claimed['failed'] );
		$out = array_merge( $out, $claimed );
		if ( $failed > 0 ) {
			$out['status'] = self::RESULT_FAILED;
			$this->reopen_token( $user_id, (string) $token['hash'] );
		}
		return $out;
	}

	// ── Token ─────────────────────────────────────────────────────────────

	/**
	 * Issue (and store) a fresh token for an account, replacing any older one.
	 *
	 * @param int    $user_id User id.
	 * @param string $email   Customer key the token is bound to.
	 * @return array { raw, hash, expires }
	 */
	public function issue_token( int $user_id, string $email ): array {
		$raw     = $this->random_token();
		$hash    = hash( 'sha256', $raw );
		$expires = $this->now() + self::TOKEN_TTL;
		$this->write_token(
			$user_id,
			array(
				'hash'    => $hash,
				'email'   => Ledger::customer_key( $email ),
				'expires' => $expires,
				'used'    => 0,
				'created' => $this->now(),
			)
		);
		return array(
			'raw'     => $raw,
			'hash'    => $hash,
			'expires' => $expires,
		);
	}

	/**
	 * Make a token usable again after a claim that did not finish. Only that
	 * token: one issued meanwhile is left as it is.
	 *
	 * @param int    $user_id User id.
	 * @param string $hash    Stored hash of the token the claim used.
	 */
	protected function reopen_token( int $user_id, string $hash ): void {
		$token = $this->read_token( $user_id );
		if ( $token && ( $token['hash'] ?? '' ) === $hash ) {
			$token['used'] = 0;
			$this->write_token( $user_id, $token );
		}
	}

	/**
	 * Check a link token.
	 *
	 * @param int    $user_id User id from the link.
	 * @param string $raw     Raw token from the link.
	 * @return string ok|invalid|expired|used
	 */
	public function verify( int $user_id, string $raw ): string {
		if ( $user_id <= 0 || ! preg_match( '/^[a-f0-9]{64}$/', $raw ) ) {
			return self::RESULT_INVALID;
		}
		$token = $this->read_token( $user_id );
		if ( ! $token || empty( $token['hash'] ) || ! hash_equals( (string) $token['hash'], hash( 'sha256', $raw ) ) ) {
			return self::RESULT_INVALID;
		}
		if ( ! empty( $token['used'] ) ) {
			return self::RESULT_USED;
		}
		if ( $this->now() > (int) ( $token['expires'] ?? 0 ) ) {
			return self::RESULT_EXPIRED;
		}
		// Bound to the email it was sent to: an account email change voids it.
		$user = $this->get_user( $user_id );
		if ( ! $user || Ledger::customer_key( (string) $user->user_email ) !== (string) ( $token['email'] ?? '' ) ) {
			return self::RESULT_INVALID;
		}
		return self::RESULT_OK;
	}

	// ── URLs ──────────────────────────────────────────────────────────────

	/**
	 * The emailed claim link: the account's credit page with the token. Opening
	 * it claims nothing; the page asks the logged-in shopper to confirm.
	 *
	 * @param string $raw Raw token.
	 * @return string
	 */
	public function claim_url( string $raw ): string {
		return self::with_query( $this->account_url(), array( self::LINK_PARAM => $raw ) );
	}

	/**
	 * The account credit page: the storefront's when the store is headless,
	 * WooCommerce My Account otherwise.
	 *
	 * @return string
	 */
	public function account_url(): string {
		$storefront = rtrim( (string) get_option( 'storedash_storefront_url', '' ), '/' );
		return '' !== $storefront ? $storefront . self::STOREFRONT_CREDIT_PATH : $this->my_account_url();
	}

	/**
	 * Append query args to a URL that may already carry some.
	 *
	 * @param string $url  URL.
	 * @param array  $args Args.
	 * @return string
	 */
	protected static function with_query( string $url, array $args ): string {
		return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 );
	}

	// ── Seams (WordPress / WooCommerce) ───────────────────────────────────

	/**
	 * Whether the store has rewards credit AND claiming switched on.
	 *
	 * @return bool
	 */
	public function claim_enabled(): bool {
		$settings = Settings::get();
		return ! empty( $settings['enabled'] ) && ! empty( $settings['claim_past_orders'] );
	}

	/**
	 * Run a callback at the end of this PHP request.
	 *
	 * @param callable $callback Callback.
	 */
	protected function defer( callable $callback ): void {
		add_action( 'shutdown', $callback );
	}

	/**
	 * Unix time.
	 *
	 * @return int
	 */
	protected function now(): int {
		return time();
	}

	/**
	 * 32 random bytes as hex.
	 *
	 * @return string
	 */
	protected function random_token(): string {
		return bin2hex( random_bytes( 32 ) );
	}

	/**
	 * User by id.
	 *
	 * @param int $user_id User id.
	 * @return object|null
	 */
	protected function get_user( int $user_id ) {
		$user = get_user_by( 'id', $user_id );
		return $user ? $user : null;
	}

	/**
	 * Stored token, or null.
	 *
	 * @param int $user_id User id.
	 * @return array|null
	 */
	protected function read_token( int $user_id ) {
		$token = $this->user_meta( $user_id, self::META_TOKEN );
		return is_array( $token ) ? $token : null;
	}

	/**
	 * Store the token.
	 *
	 * @param int   $user_id User id.
	 * @param array $token   Token record.
	 */
	protected function write_token( int $user_id, array $token ): void {
		update_user_meta( $user_id, self::META_TOKEN, $token );
	}

	/**
	 * Ids of orders an earlier claim did not finish.
	 *
	 * @param int $user_id User id.
	 * @return int[]
	 */
	protected function read_unfinished( int $user_id ): array {
		$ids = $this->user_meta( $user_id, self::META_UNFINISHED );
		return is_array( $ids ) ? array_values( array_filter( array_map( 'intval', $ids ) ) ) : array();
	}

	/**
	 * Store the unfinished order ids (none = remove the meta).
	 *
	 * @param int   $user_id   User id.
	 * @param int[] $order_ids Order ids.
	 */
	protected function write_unfinished( int $user_id, array $order_ids ): void {
		if ( empty( $order_ids ) ) {
			delete_user_meta( $user_id, self::META_UNFINISHED );
			return;
		}
		update_user_meta( $user_id, self::META_UNFINISHED, $order_ids );
	}

	/**
	 * Order by id.
	 *
	 * @param int $order_id Order id.
	 * @return \WC_Order|false
	 */
	protected function load_order( int $order_id ) {
		return wc_get_order( $order_id );
	}

	/**
	 * Orders that belong to an account. Only used in the request that created
	 * the account, so these are the ones linked in that request.
	 *
	 * @param int $user_id User id.
	 * @return int[]
	 */
	protected function linked_order_ids( int $user_id ): array {
		$ids = wc_get_orders(
			array(
				'customer_id' => $user_id,
				'type'        => 'shop_order',
				'return'      => 'ids',
				'limit'       => 10,
			)
		);
		return is_array( $ids ) ? array_map( 'intval', $ids ) : array();
	}

	/**
	 * Guest orders with this billing email in the window and statuses
	 * (the same query WooCommerce's own past-order linking uses).
	 *
	 * @param string   $email    Customer key.
	 * @param int      $since    Unix time.
	 * @param string[] $statuses Statuses.
	 * @return \WC_Order[]
	 */
	protected function find_candidate_orders( string $email, int $since, array $statuses ): array {
		$orders = wc_get_orders(
			array(
				'customer'     => array( array( 0, $email ) ),
				'status'       => $statuses,
				'date_created' => '>=' . $since,
				'orderby'      => 'date',
				'order'        => 'ASC',
				'limit'        => self::MAX_ORDERS,
				'type'         => 'shop_order',
			)
		);
		return is_array( $orders ) ? $orders : array();
	}

	/**
	 * Link a past guest order to the account, like WooCommerce's
	 * wc_update_new_customer_past_orders() does for one order.
	 *
	 * @param \WC_Order $order Order.
	 * @param object    $user  WP_User.
	 */
	protected function link_order( \WC_Order $order, $user ): void {
		$order->set_customer_id( (int) $user->ID );
		$order->add_order_note( __( 'Linked to the customer account after the customer confirmed the email (rewards credit claim).', 'storedash' ) );
		$order->save();

		if ( method_exists( $order, 'has_downloadable_item' ) && $order->has_downloadable_item() && class_exists( '\WC_Data_Store' ) && function_exists( 'wc_downloadable_product_permissions' ) ) {
			\WC_Data_Store::load( 'customer-download' )->delete_by_order_id( $order->get_id() );
			wc_downloadable_product_permissions( $order->get_id(), true );
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own hook, fired like wc_update_new_customer_past_orders().
		do_action( 'woocommerce_update_new_customer_past_order', $order->get_id(), $user );
	}

	/**
	 * First name for the email: account, then billing profile, then the
	 * latest order's billing name.
	 *
	 * @param object      $user   WP_User.
	 * @param \WC_Order[] $orders Eligible orders (oldest first).
	 * @return string
	 */
	protected function first_name( $user, array $orders ): string {
		$name = trim( (string) ( $user->first_name ?? '' ) );
		if ( '' === $name ) {
			$name = trim( (string) $this->user_meta( (int) $user->ID, 'billing_first_name' ) );
		}
		if ( '' === $name && ! empty( $orders ) ) {
			$name = trim( (string) end( $orders )->get_billing_first_name() );
		}
		return $name;
	}

	/**
	 * One user meta value.
	 *
	 * @param int    $user_id User id.
	 * @param string $key     Meta key.
	 * @return mixed
	 */
	protected function user_meta( int $user_id, string $key ) {
		return get_user_meta( $user_id, $key, true );
	}

	/**
	 * WooCommerce My Account URL (home when there is none).
	 *
	 * @return string
	 */
	protected function my_account_url(): string {
		$url = function_exists( 'wc_get_page_permalink' ) ? (string) wc_get_page_permalink( 'myaccount' ) : '';
		return '' !== $url ? $url : home_url( '/' );
	}

	/**
	 * Store currency.
	 *
	 * @return string
	 */
	protected function currency(): string {
		return get_woocommerce_currency();
	}

	/**
	 * Send the webhook.
	 *
	 * @param array $claim Claim object.
	 * @return bool
	 */
	protected function send_webhook( array $claim ): bool {
		return Credit_Webhook::send_claim_requested( $claim );
	}

	/**
	 * Count one request for a bucket; false once it is over the limit.
	 *
	 * @param string $bucket `u{user id}` for an account, else the client IP.
	 * @return bool
	 */
	protected function rate_limit_ok( string $bucket ): bool {
		$key   = 'storedash_credit_claim_rl_' . md5( $bucket );
		$count = (int) get_transient( $key );
		if ( $count >= self::RATE_MAX ) {
			return false;
		}
		set_transient( $key, $count + 1, self::RATE_WINDOW );
		return true;
	}
}
