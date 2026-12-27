<?php
/**
 * Ledger tests: FIFO consumption, release, reverse, expiry and the
 * idempotency guarantees the cross-repo contract relies on.
 *
 * Runs the real Ledger logic against an in-memory storage double (the
 * protected db_* primitives are overridden), so transactions are modelled as
 * plain snapshots and no MySQL is needed.
 *
 * @package StoreDash\Tests\Credit
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Credit\Ledger;

require_once __DIR__ . '/../../inc/Credit/Money.php';
require_once __DIR__ . '/../../inc/Credit/Ledger.php';

/**
 * In-memory ledger storage.
 */
class Memory_Ledger extends Ledger {

	/** @var array id => row (object) */
	public $rows = array();
	/** @var int */
	public $next_id = 1;
	/** @var string Fake "now" (UTC MySQL). */
	public $now = '2026-09-11 12:00:00';
	/** @var array|null Snapshot taken at db_begin() for rollback. */
	private $snapshot = null;
	/** @var int */
	public $commits = 0;
	/** @var int */
	public $rollbacks = 0;
	/** @var string|null Pinned revision clock (UNIX µs); null = real clock. */
	public $revision_clock = null;
	/** @var callable|null Called with the row id before a locking read (concurrency seam). */
	public $before_lock = null;
	/** @var int Row id whose remaining update throws (failed SQL seam); 0 = none. */
	public $fail_update_on = 0;
	/** @var int db_open_rows calls (query-count seam). */
	public $open_reads = 0;

	public function __construct() {
		parent::__construct( 'ISK' );
	}

	protected function now(): string {
		return $this->now;
	}

	protected function now_revision(): string {
		return null !== $this->revision_clock ? $this->revision_clock : parent::now_revision();
	}

	/** GREATEST(revision + 1, now_µs), as the SQL does. */
	private function bump_revision( int $id ): string {
		$next                          = max( (int) $this->rows[ $id ]->revision + 1, (int) $this->now_revision() );
		$this->rows[ $id ]->revision = (string) $next;
		return $this->rows[ $id ]->revision;
	}

	protected function db_find_by_idem( string $idem_key ) {
		foreach ( $this->rows as $row ) {
			if ( $row->idem_key === $idem_key ) {
				return clone $row;
			}
		}
		return null;
	}

	protected function db_get( int $id, bool $lock = false ) {
		if ( $lock && $this->before_lock ) {
			( $this->before_lock )( $id );
		}
		return isset( $this->rows[ $id ] ) ? clone $this->rows[ $id ] : null;
	}

	protected function db_insert( array $row ): int {
		foreach ( $this->rows as $existing ) {
			if ( $existing->idem_key === $row['idem_key'] ) {
				return 0; // UNIQUE violation.
			}
		}
		$id                = $this->next_id++;
		$row['id']         = $id;
		$this->rows[ $id ] = (object) $row;
		return $id;
	}

	protected function db_update_remaining( int $id, float $remaining ): ?string {
		if ( $id === $this->fail_update_on ) {
			throw new RuntimeException( 'Deadlock found when trying to get lock' );
		}
		$this->rows[ $id ]->remaining = round( $remaining, 4 );
		return $this->bump_revision( $id );
	}

	protected function db_update_meta( int $id, array $meta ): ?string {
		$this->rows[ $id ]->meta = json_encode( $meta );
		return $this->bump_revision( $id );
	}

	protected function db_update_remaining_meta( int $id, float $remaining, array $meta ): ?string {
		$this->rows[ $id ]->remaining = round( $remaining, 4 );
		$this->rows[ $id ]->meta      = json_encode( $meta );
		return $this->bump_revision( $id );
	}

	private function is_open( $row, string $now ): bool {
		return null !== $row->remaining && $row->remaining > 0 && ( empty( $row->expires_at ) || $row->expires_at > $now );
	}

	protected function db_open_rows( string $customer_key, string $now, bool $lock ): array {
		++$this->open_reads;
		$out = array();
		foreach ( $this->rows as $row ) {
			if ( $row->customer_key === $customer_key && $this->is_open( $row, $now ) ) {
				$out[] = clone $row;
			}
		}
		return $this->fifo( $out );
	}

	/** FIFO order: soonest expiry first (NULLS LAST), then oldest. */
	private function fifo( array $out ): array {
		usort(
			$out,
			static function ( $a, $b ) {
				$an = empty( $a->expires_at );
				$bn = empty( $b->expires_at );
				if ( $an !== $bn ) {
					return $an ? 1 : -1; // NULLS LAST.
				}
				if ( ! $an && $a->expires_at !== $b->expires_at ) {
					return strcmp( $a->expires_at, $b->expires_at );
				}
				if ( $a->created_at !== $b->created_at ) {
					return strcmp( $a->created_at, $b->created_at );
				}
				return $a->id <=> $b->id;
			}
		);
		return $out;
	}

	protected function db_sum_open( string $customer_key, string $now ): float {
		$sum = 0.0;
		foreach ( $this->db_open_rows( $customer_key, $now, false ) as $row ) {
			$sum += (float) $row->remaining;
		}
		return $sum;
	}

	protected function db_open_rows_for_user( int $user_id, string $now, bool $lock ): array {
		$out = array();
		foreach ( $this->rows as $row ) {
			if ( (int) $row->user_id === $user_id && $this->is_open( $row, $now ) ) {
				$out[] = clone $row;
			}
		}
		return $this->fifo( $out );
	}

	protected function db_sum_open_for_user( int $user_id, string $now ): float {
		$sum = 0.0;
		foreach ( $this->db_open_rows_for_user( $user_id, $now, false ) as $row ) {
			$sum += (float) $row->remaining;
		}
		return $sum;
	}

	protected function db_rows_for_user( int $user_id, int $limit ): array {
		$out = array();
		foreach ( array_reverse( $this->rows, true ) as $row ) {
			if ( (int) $row->user_id === $user_id ) {
				$out[] = clone $row;
			}
		}
		return array_slice( $out, 0, $limit );
	}

	protected function db_user_rows_not_keyed( int $user_id, string $key, bool $lock ): array {
		$out = array();
		foreach ( $this->rows as $row ) {
			if ( (int) $row->user_id === $user_id && $row->customer_key !== $key ) {
				$out[] = clone $row;
			}
		}
		return $out;
	}

	protected function db_update_customer_key( int $id, string $key ): ?string {
		$this->rows[ $id ]->customer_key = $key;
		return $this->bump_revision( $id );
	}

	protected function db_due_rows( string $now ): array {
		$out = array();
		foreach ( $this->rows as $row ) {
			if ( null !== $row->remaining && $row->remaining > 0 && ! empty( $row->expires_at ) && $row->expires_at <= $now ) {
				$out[] = clone $row;
			}
		}
		return $out;
	}

	protected function db_rows_for_customer( string $customer_key, int $limit ): array {
		$out = array();
		foreach ( array_reverse( $this->rows, true ) as $row ) {
			if ( $row->customer_key === $customer_key ) {
				$out[] = clone $row;
			}
		}
		return array_slice( $out, 0, $limit );
	}

	protected function db_rows_since( string $since_utc, int $offset, int $limit ): array {
		$out = array();
		foreach ( $this->rows as $row ) {
			if ( '' === $since_utc || $row->created_at >= $since_utc ) {
				$out[] = clone $row;
			}
		}
		return array_slice( $out, $offset, $limit );
	}

	protected function db_count_since( string $since_utc ): int {
		return count( $this->db_rows_since( $since_utc, 0, PHP_INT_MAX ) );
	}

	protected function db_rows_since_revision( string $since_revision, int $after_id, int $offset, int $limit ): array {
		$since = (int) $since_revision;
		$out   = array();
		foreach ( $this->rows as $row ) {
			$rev = (int) $row->revision;
			if ( $rev > $since || ( $rev === $since && (int) $row->id > $after_id ) ) {
				$out[] = clone $row;
			}
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return array( (int) $a->revision, (int) $a->id ) <=> array( (int) $b->revision, (int) $b->id );
			}
		);
		return array_slice( $out, $offset, $limit );
	}

	protected function db_count_since_revision( string $since_revision, int $after_id ): int {
		return count( $this->db_rows_since_revision( $since_revision, $after_id, 0, PHP_INT_MAX ) );
	}

	protected function db_spend_rows_for_order( int $order_id ): array {
		$out = array();
		foreach ( $this->rows as $row ) {
			if ( (int) $row->order_id === $order_id && Ledger::TYPE_SPEND === $row->type ) {
				$out[] = clone $row;
			}
		}
		return $out;
	}

	protected function db_refund_credit_rows( int $order_id ): array {
		$out = array();
		foreach ( $this->rows as $row ) {
			if ( (int) $row->order_id === $order_id && Ledger::TYPE_REVERSE === $row->type && null !== $row->remaining && 0 === strpos( $row->idem_key, 'refund_credit:' ) ) {
				$out[] = clone $row;
			}
		}
		return $out;
	}

	protected function db_begin(): void {
		$this->snapshot = array_map(
			static function ( $row ) {
				return clone $row;
			},
			$this->rows
		);
	}

	protected function db_commit(): void {
		++$this->commits;
		$this->snapshot = null;
	}

	protected function db_rollback(): void {
		++$this->rollbacks;
		if ( null !== $this->snapshot ) {
			$this->rows     = $this->snapshot;
			$this->snapshot = null;
		}
	}
}

/**
 * Memory ledger where another request commits right before the locked
 * open-rows read (it held the lock this call was waiting for).
 */
class Racing_Consume_Ledger extends Memory_Ledger {
	/** @var callable|null Runs once, at the next locked open-rows read. */
	public $winner = null;

	protected function db_open_rows_for_user( int $user_id, string $now, bool $lock ): array {
		if ( $lock && $this->winner ) {
			$winner       = $this->winner;
			$this->winner = null;
			$winner();
		}
		return parent::db_open_rows_for_user( $user_id, $now, $lock );
	}
}

/**
 * @covers \StoreDash\Credit\Ledger
 */
class LedgerTest extends TestCase {

	/** @var Memory_Ledger */
	private $ledger;

	protected function setUp(): void {
		parent::setUp();
		$this->ledger = new Memory_Ledger();
	}

	/**
	 * Add an earn row.
	 *
	 * @return object Row.
	 */
	private function earn( string $idem, float $amount, $expires_at = null, ?string $created_at = null, string $key = 'a@b.is' ) {
		if ( null !== $created_at ) {
			$this->ledger->now = $created_at;
		}
		$result            = $this->ledger->add_credit(
			array(
				'customer_key' => $key,
				'amount'       => $amount,
				'idem_key'     => $idem,
				'order_id'     => 100,
				'expires_at'   => $expires_at,
			)
		);
		$this->ledger->now = '2026-09-11 12:00:00';
		$this->assertNotInstanceOf( WP_Error::class, $result );
		return $result['row'];
	}

	/**
	 * affected[] without the revision key (revisions are asserted separately).
	 *
	 * @param array $affected Affected entries.
	 * @return array [{id, remaining}]
	 */
	private function id_remaining( array $affected ): array {
		return array_map(
			static function ( $entry ) {
				unset( $entry['revision'] );
				return $entry;
			},
			$affected
		);
	}

	// ── add_credit ─────────────────────────────────────────────────────

	public function test_add_credit_sets_remaining_and_is_idempotent(): void {
		$first  = $this->ledger->add_credit(
			array(
				'customer_key' => 'a@b.is',
				'amount'       => 100,
				'idem_key'     => 'earn:1',
			)
		);
		$second = $this->ledger->add_credit(
			array(
				'customer_key' => 'a@b.is',
				'amount'       => 999,
				'idem_key'     => 'earn:1',
			)
		);

		$this->assertTrue( $first['created'] );
		$this->assertFalse( $second['created'] );
		$this->assertSame( $first['row']->id, $second['row']->id );
		$this->assertSame( 100.0, (float) $first['row']->remaining );
		$this->assertSame( 100.0, $this->ledger->balance( 'a@b.is' ) );
		$this->assertCount( 1, $this->ledger->rows );
	}

	public function test_add_credit_rejects_non_positive_amounts(): void {
		$result = $this->ledger->add_credit(
			array(
				'customer_key' => 'a@b.is',
				'amount'       => 0,
				'idem_key'     => 'earn:0',
			)
		);
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'storedash_credit_invalid_amount', $result->get_error_code() );
	}

	// ── FIFO ───────────────────────────────────────────────────────────

	public function test_allocate_fifo_is_pure_and_partial(): void {
		$rows = array(
			(object) array( 'id' => 1, 'remaining' => 30 ),
			(object) array( 'id' => 2, 'remaining' => 50 ),
			(object) array( 'id' => 3, 'remaining' => 40 ),
		);
		$this->assertSame( array( 1 => 30.0, 2 => 45.0 ), Ledger::allocate_fifo( $rows, 75 ) );
		$this->assertSame( array( 1 => 10.0 ), Ledger::allocate_fifo( $rows, 10 ) );
		$this->assertSame( array(), Ledger::allocate_fifo( $rows, 0 ) );
	}

	public function test_consume_takes_soonest_expiry_first_then_oldest_nulls_last(): void {
		$never   = $this->earn( 'earn:never', 100, null, '2026-01-01 00:00:00' );
		$late    = $this->earn( 'earn:late', 100, '2027-12-01 00:00:00', '2026-02-01 00:00:00' );
		$soon    = $this->earn( 'earn:soon', 100, '2026-12-01 00:00:00', '2026-03-01 00:00:00' );
		$expired = $this->earn( 'earn:expired', 100, '2026-01-01 00:00:00', '2025-01-01 00:00:00' );

		$this->assertSame( 300.0, $this->ledger->balance( 'a@b.is' ), 'expired row is excluded from balance without any cron' );

		$result = $this->ledger->consume(
			'a@b.is',
			150,
			array(
				'idem_key' => 'spend:9',
				'order_id' => 9,
			)
		);

		$this->assertTrue( $result['created'] );
		$this->assertSame( -150.0, (float) $result['row']->amount );
		$this->assertNull( $result['row']->remaining );
		$this->assertSame(
			array(
				array( 'id' => $soon->id, 'remaining' => 0.0 ),
				array( 'id' => $late->id, 'remaining' => 50.0 ),
			),
			$this->id_remaining( $result['affected'] )
		);
		$this->assertSame( 100.0, (float) $this->ledger->rows[ $never->id ]->remaining, 'never-expiring credit is consumed last' );
		$this->assertSame( 100.0, (float) $this->ledger->rows[ $expired->id ]->remaining, 'expired credit is never consumed' );
		$this->assertSame( 150.0, $this->ledger->balance( 'a@b.is' ) );

		$meta = json_decode( $result['row']->meta, true );
		$this->assertSame( array( $soon->id => 100.0, $late->id => 50.0 ), array_map( 'floatval', $meta['allocated'] ) );
		$this->assertSame( 1, $this->ledger->commits );
	}

	public function test_consume_is_idempotent_by_key(): void {
		$this->earn( 'earn:1', 100 );
		$first  = $this->ledger->consume( 'a@b.is', 40, array( 'idem_key' => 'spend:1' ) );
		$second = $this->ledger->consume( 'a@b.is', 40, array( 'idem_key' => 'spend:1' ) );

		$this->assertTrue( $first['created'] );
		$this->assertFalse( $second['created'] );
		$this->assertSame( $first['row']->id, $second['row']->id );
		$this->assertSame( 60.0, $this->ledger->balance( 'a@b.is' ), 'replay must not consume twice' );
		$this->assertSame( array( array( 'id' => 1, 'remaining' => 60.0 ) ), $this->id_remaining( $second['affected'] ) );
	}

	public function test_consume_rejects_insufficient_balance_and_rolls_back(): void {
		$this->earn( 'earn:1', 100 );
		$result = $this->ledger->consume( 'a@b.is', 100.01, array( 'idem_key' => 'spend:2' ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'storedash_credit_insufficient', $result->get_error_code() );
		$this->assertSame( 100.0, $this->ledger->balance( 'a@b.is' ) );
		$this->assertCount( 1, $this->ledger->rows );
		$this->assertSame( 1, $this->ledger->rollbacks );
	}

	/** @return array[] */
	public function same_key_race_cases(): array {
		return array(
			'same key: the winner is replayed'   => array( 'spend:9', true ),
			'other key: the balance really is 0' => array( 'spend:10', false ),
		);
	}

	/** @dataProvider same_key_race_cases */
	public function test_ci22_consume_that_waited_for_the_same_key_returns_its_row( string $winner_key, bool $replayed ): void {
		$ledger = new Racing_Consume_Ledger();
		$ledger->add_credit(
			array(
				'customer_key' => 'a@b.is',
				'user_id'      => 5,
				'idem_key'     => 'earn:1',
				'amount'       => 100,
			)
		);
		$ledger->winner = static function () use ( $ledger, $winner_key ) {
			$ledger->consume_for_user( 5, 'a@b.is', 100, array( 'idem_key' => $winner_key ) );
		};

		$result = $ledger->consume_for_user( 5, 'a@b.is', 100, array( 'idem_key' => 'spend:9' ) );

		if ( $replayed ) {
			$this->assertIsArray( $result );
			$this->assertFalse( $result['created'] );
			$this->assertSame( 'spend:9', $result['row']->idem_key );
		} else {
			$this->assertInstanceOf( WP_Error::class, $result );
			$this->assertSame( 'storedash_credit_insufficient', $result->get_error_code() );
		}
		$this->assertSame( 0.0, $ledger->balance_for_user( 5 ) );
		$this->assertCount( 2, $ledger->rows, 'spent once' );
	}

	public function test_consume_never_crosses_customers(): void {
		$this->earn( 'earn:a', 100, null, null, 'a@b.is' );
		$this->earn( 'earn:c', 100, null, null, 'c@d.is' );

		$result = $this->ledger->consume( 'a@b.is', 150, array( 'idem_key' => 'spend:x' ) );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 100.0, $this->ledger->balance( 'c@d.is' ) );
	}

	public function test_adjust_type_is_preserved(): void {
		$this->earn( 'earn:1', 100 );
		$result = $this->ledger->consume(
			'a@b.is',
			10,
			array(
				'idem_key' => 'adjust:k',
				'type'     => Ledger::TYPE_ADJUST,
				'note'     => 'oops',
			)
		);
		$this->assertSame( Ledger::TYPE_ADJUST, $result['row']->type );
		$this->assertSame( 'oops', $result['row']->note );
	}

	// ── release ────────────────────────────────────────────────────────

	public function test_release_restores_exactly_the_consumed_rows_and_is_idempotent(): void {
		$a = $this->earn( 'earn:a', 30, '2026-12-01 00:00:00', '2026-01-01 00:00:00' );
		$b = $this->earn( 'earn:b', 50, null, '2026-02-01 00:00:00' );

		$this->ledger->consume(
			'a@b.is',
			60,
			array(
				'idem_key' => 'spend:77',
				'order_id' => 77,
			)
		);
		$this->assertSame( 20.0, $this->ledger->balance( 'a@b.is' ) );

		$first = $this->ledger->release_order( 77, 'release:77' );
		$this->assertTrue( $first['created'] );
		$this->assertSame( Ledger::TYPE_REVERSE, $first['row']->type );
		$this->assertSame( 60.0, (float) $first['row']->amount );
		$this->assertNull( $first['row']->remaining, 'release row holds no credit itself' );
		$this->assertSame(
			array(
				array( 'id' => $a->id, 'remaining' => 30.0 ),
				array( 'id' => $b->id, 'remaining' => 50.0 ),
			),
			$this->id_remaining( $first['affected'] )
		);
		$this->assertSame( 80.0, $this->ledger->balance( 'a@b.is' ) );

		$second = $this->ledger->release_order( 77, 'release:77' );
		$this->assertFalse( $second['created'] );
		$this->assertSame( 80.0, $this->ledger->balance( 'a@b.is' ), 'replay must not restore twice' );

		// A third call with a NEW key finds nothing left to release (spend marked released).
		$this->assertNull( $this->ledger->release_order( 77, 'release:77:2' ) );
	}

	public function test_release_does_not_resurrect_credit_that_expired_meanwhile(): void {
		$a = $this->earn( 'earn:a', 30, '2026-09-11 13:00:00' ); // expires in one hour
		$this->ledger->consume(
			'a@b.is',
			30,
			array(
				'idem_key' => 'spend:5',
				'order_id' => 5,
			)
		);

		$this->ledger->now = '2026-09-12 00:00:00'; // past expiry
		$result            = $this->ledger->release_order( 5, 'release:5' );

		$this->assertTrue( $result['created'] );
		$this->assertSame( array(), $result['affected'] );
		$this->assertSame( 0.0, (float) $result['row']->amount, 'release row = what was actually restored' );
		$this->assertSame( 0.0, (float) $this->ledger->rows[ $a->id ]->remaining );
		$this->assertSame( 0.0, $this->ledger->balance( 'a@b.is' ) );
		$this->assertNull( $this->ledger->release_order( 5, 'release:5:2' ), 'zero row still marks the spend released' );
	}

	public function test_release_amount_counts_only_the_unexpired_part(): void {
		$this->earn( 'earn:a', 30, '2026-09-11 13:00:00', '2026-01-01 00:00:00' ); // expires in one hour
		$this->earn( 'earn:b', 50, null, '2026-02-01 00:00:00' );
		$this->ledger->consume( 'a@b.is', 60, array( 'idem_key' => 'spend:6', 'order_id' => 6 ) );

		$this->ledger->now = '2026-09-12 00:00:00';
		$result            = $this->ledger->release_order( 6, 'release:6' );

		$this->assertSame( 30.0, (float) $result['row']->amount );
		$this->assertSame( 50.0, $this->ledger->balance( 'a@b.is' ) );
	}

	public function test_release_with_cap_restores_only_the_cap(): void {
		$a = $this->earn( 'earn:a', 30, '2026-12-01 00:00:00', '2026-01-01 00:00:00' );
		$b = $this->earn( 'earn:b', 50, null, '2026-02-01 00:00:00' );
		$this->ledger->consume( 'a@b.is', 60, array( 'idem_key' => 'spend:8', 'order_id' => 8 ) );

		$result = $this->ledger->release_order( 8, 'release:8', array(), 40.0 );

		$this->assertTrue( $result['created'] );
		$this->assertSame( 40.0, (float) $result['row']->amount );
		$this->assertNull( $result['row']->remaining );
		$this->assertSame( 60.0, $this->ledger->balance( 'a@b.is' ), '20 left + 40 restored' );
		$this->assertSame( 30.0, (float) $this->ledger->rows[ $a->id ]->remaining );
		$this->assertSame( 30.0, (float) $this->ledger->rows[ $b->id ]->remaining );
		$meta = json_decode( $result['row']->meta, true );
		$this->assertEquals( array( $a->id => 30.0, $b->id => 10.0 ), $meta['allocated'] );
		$this->assertEquals( 40.0, $meta['cap'] );
		$this->assertNull( $this->ledger->release_order( 8, 'release:8:2' ), 'spend marked released' );
	}

	public function test_refund_half_as_credit_then_release_returns_exactly_applied(): void {
		$this->earn( 'earn:a', 100 );
		$this->ledger->consume( 'a@b.is', 80, array( 'idem_key' => 'spend:9', 'order_id' => 9 ) );
		$this->ledger->add_credit(
			array(
				'customer_key' => 'a@b.is',
				'idem_key'     => 'refund_credit:901',
				'amount'       => 40,
				'type'         => Ledger::TYPE_REVERSE,
				'order_id'     => 9,
			)
		);
		$already = $this->ledger->refunded_as_credit_total( 9 );
		$this->assertSame( 40.0, $already );

		$result = $this->ledger->release_order( 9, 'release:9', array(), 80 - $already );

		$this->assertSame( 40.0, (float) $result['row']->amount );
		$this->assertSame( 100.0, $this->ledger->balance( 'a@b.is' ), 'refund 40 + release 40 == applied 80' );
	}

	// ── CI-6: clawback owed on spent earn credit ───────────────────────

	private function spend_all( int $order_id, float $amount ): void {
		$this->ledger->consume(
			'a@b.is',
			$amount,
			array(
				'idem_key' => 'spend:' . $order_id,
				'order_id' => $order_id,
			)
		);
	}

	public function test_ci6_refund_then_cancel_of_a_spent_earn_keeps_it_on_release_without_double_count(): void {
		$e = $this->earn( 'earn:a', 1000 );
		$this->spend_all( 200, 1000 );

		$this->assertNull( $this->ledger->reverse_earn( $e->id, 500, 'reverse:r1' ), 'all spent: nothing taken' );
		$this->assertNull( $this->ledger->reverse_earn( $e->id, 500, 'reverse:r1' ), 'replay adds nothing' );
		$this->assertNull( $this->ledger->reverse_earn( $e->id, 1000, 'reverse_cancel:100:1' ) );
		$this->assertEquals( 1000.0, json_decode( $this->ledger->rows[ $e->id ]->meta, true )['clawback_owed'], 'target capped at the earn, not 500 + 1000' );

		$release = $this->ledger->release_order( 200, 'release:200' );

		$this->assertEquals( 0.0, (float) $release['row']->amount, 'nothing restored' );
		$this->assertEquals( array( $e->id => 1000 ), json_decode( $release['row']->meta, true )['clawed_on_release'] );
		$this->assertSame( 0.0, $this->ledger->balance( 'a@b.is' ) );
		$this->assertEquals( 0.0, json_decode( $this->ledger->rows[ $e->id ]->meta, true )['clawback_owed'] );
	}

	public function test_ci6_full_refund_before_release_restores_nothing(): void {
		$e = $this->earn( 'earn:a', 1000 );
		$this->spend_all( 201, 1000 );
		$this->ledger->reverse_earn( $e->id, 1000, 'reverse:r1' );

		$release = $this->ledger->release_order( 201, 'release:201' );

		$this->assertTrue( $release['created'] );
		$this->assertSame( 0.0, $this->ledger->balance( 'a@b.is' ) );
	}

	public function test_ci6_partly_spent_earn_cancelled_then_spend_released(): void {
		$e = $this->earn( 'earn:a', 1000 );
		$this->spend_all( 202, 400 );

		$cancel = $this->ledger->reverse_earn( $e->id, 1000, 'reverse_cancel:100:1' );
		$this->assertEquals( -600.0, (float) $cancel['row']->amount );
		$this->assertEquals( 400.0, json_decode( $this->ledger->rows[ $e->id ]->meta, true )['clawback_owed'] );

		$release = $this->ledger->release_order( 202, 'release:202' );

		$this->assertEquals( 0.0, (float) $release['row']->amount );
		$this->assertSame( 0.0, $this->ledger->balance( 'a@b.is' ), 'the cancelled order earned nothing in the end' );
	}

	public function test_ci6_half_refund_of_a_partly_spent_earn_restores_the_kept_half(): void {
		$e = $this->earn( 'earn:a', 1000 );
		$this->spend_all( 203, 400 );

		$this->ledger->reverse_earn( $e->id, 500, 'reverse:r1' ); // 600 unspent → take 500, owe 0.
		$this->assertSame( 100.0, $this->ledger->balance( 'a@b.is' ) );

		$release = $this->ledger->release_order( 203, 'release:203' );

		$this->assertEquals( 400.0, (float) $release['row']->amount );
		$this->assertSame( 500.0, $this->ledger->balance( 'a@b.is' ), 'customer keeps the unrefunded half of the earn' );
	}

	public function test_ci7_reverse_earn_skips_an_expired_unswept_earn(): void {
		$e = $this->earn( 'earn:a', 100, '2026-09-01 00:00:00', '2026-01-01 00:00:00' ); // Expired before now (09-11), cron not run.
		$before = count( $this->ledger->rows );

		$this->assertNull( $this->ledger->reverse_earn( $e->id, 100, 'reverse_cancel:100:1' ) );

		$this->assertCount( $before, $this->ledger->rows, 'no reverse row' );
		$this->assertSame( 100.0, (float) $this->ledger->rows[ $e->id ]->remaining, 'left for the expiry sweep' );
	}

	public function test_ci24_open_summary_matches_balance_and_expiring_next_in_one_read(): void {
		$this->earn( 'earn:a', 30.25, '2026-12-01 00:00:00' );
		$this->earn( 'earn:b', 50, null );
		$this->earn( 'earn:old', 99, '2026-09-01 00:00:00' ); // Expired: not counted.
		$this->ledger->open_reads = 0;

		$summary = $this->ledger->open_summary( 'a@b.is' );

		$this->assertSame( 1, $this->ledger->open_reads );
		$this->assertSame( $this->ledger->balance( 'a@b.is' ), $summary['balance'] );
		$this->assertSame( 80.25, $summary['balance'] );
		$this->assertSame( $this->ledger->expiring_next( 'a@b.is' ), $summary['expiring_next'] );
		$this->assertSame( array( 'balance' => 0.0, 'expiring_next' => null ), $this->ledger->open_summary( '' ) );
		$this->assertSame( array( 'balance' => 0.0, 'expiring_next' => null ), $this->ledger->open_summary_for_user( 0 ) );
	}

	public function test_release_without_spend_returns_null(): void {
		$this->assertNull( $this->ledger->release_order( 404, 'release:404' ) );
	}

	// ── reverse_earn ───────────────────────────────────────────────────

	public function test_reverse_earn_is_capped_at_remaining_and_idempotent(): void {
		$earn = $this->earn( 'earn:1', 100 );
		$this->ledger->consume( 'a@b.is', 70, array( 'idem_key' => 'spend:1' ) );

		$result = $this->ledger->reverse_earn( $earn->id, 50, 'reverse:r1', array( 'refund_id' => 900 ) );
		$this->assertTrue( $result['created'] );
		$this->assertSame( -30.0, (float) $result['row']->amount, 'only the unspent 30 can be clawed back' );
		$this->assertSame( 900, (int) $result['row']->refund_id );
		$this->assertSame( array( array( 'id' => $earn->id, 'remaining' => 0.0 ) ), $this->id_remaining( $result['affected'] ) );
		$this->assertSame( 0.0, $this->ledger->balance( 'a@b.is' ) );

		$again = $this->ledger->reverse_earn( $earn->id, 50, 'reverse:r1' );
		$this->assertFalse( $again['created'] );
		$this->assertCount( 3, $this->ledger->rows );

		$this->assertNull( $this->ledger->reverse_earn( $earn->id, 50, 'reverse:r2' ), 'nothing left → null, no row' );
	}

	// ── expire_batch ───────────────────────────────────────────────────

	public function test_expire_due_writes_one_row_per_earn_and_is_idempotent(): void {
		$old = $this->earn( 'earn:old', 40, '2026-09-01 00:00:00' );
		$new = $this->earn( 'earn:new', 60, '2027-09-01 00:00:00' );

		$this->assertSame( 60.0, $this->ledger->balance( 'a@b.is' ), 'balance ignores expired credit before any cron run' );

		$results = $this->ledger->expire_batch()['results'];
		$this->assertCount( 1, $results );
		$this->assertSame( Ledger::TYPE_EXPIRE, $results[0]['row']->type );
		$this->assertSame( -40.0, (float) $results[0]['row']->amount );
		$this->assertSame( 'expire:' . $old->id, $results[0]['row']->idem_key );
		$this->assertSame( array( array( 'id' => $old->id, 'remaining' => 0.0 ) ), $this->id_remaining( $results[0]['affected'] ) );
		$this->assertSame( 0.0, (float) $this->ledger->rows[ $old->id ]->remaining );
		$this->assertSame( 60.0, (float) $this->ledger->rows[ $new->id ]->remaining );

		$this->assertSame( array(), $this->ledger->expire_batch()['results'], 'second run finds nothing' );
		$this->assertCount( 3, $this->ledger->rows );
	}

	public function test_ci25_expiry_uses_the_locked_remaining_not_the_batch_snapshot(): void {
		$e = $this->earn( 'earn:old', 10, '2026-09-01 00:00:00' );
		// A claw-back lands between the batch SELECT and the row's update.
		$this->ledger->before_lock = function ( int $id ) use ( $e ) {
			if ( $id === (int) $e->id ) {
				$this->ledger->rows[ $id ]->remaining = 6.0;
			}
		};

		$results = $this->ledger->expire_batch()['results'];

		$this->assertSame( -6.0, (float) $results[0]['row']->amount );
		$this->assertEquals( array( $e->id => 6.0 ), json_decode( $results[0]['row']->meta, true )['allocated'] );
	}

	public function test_ci9_expire_batch_reports_selected_and_progressed(): void {
		$this->earn( 'earn:a', 10, '2026-09-01 00:00:00' );
		$this->earn( 'earn:b', 10, '2026-09-02 00:00:00' );

		$batch = $this->ledger->expire_batch();

		$this->assertSame( 2, $batch['selected'] );
		$this->assertSame( 2, $batch['progressed'] );
		$this->assertCount( 2, $batch['results'] );
	}

	public function test_expiry_that_throws_is_rolled_back_logged_and_the_batch_goes_on(): void {
		$a = $this->earn( 'earn:a', 10, '2026-09-01 00:00:00' );
		$b = $this->earn( 'earn:b', 20, '2026-09-02 00:00:00' );
		$this->ledger->fail_update_on = (int) $a->id;
		StoreDash_Helpers::$logs      = array();

		$batch = $this->ledger->expire_batch();

		$this->assertSame( 10.0, (float) $this->ledger->rows[ $a->id ]->remaining, 'failed row rolled back' );
		$this->assertCount( 1, $batch['results'], 'the next row still expires' );
		$this->assertSame( 'expire:' . $b->id, $batch['results'][0]['row']->idem_key );
		$this->assertSame( 1, $batch['progressed'] );
		$this->assertCount( 1, StoreDash_Helpers::$logs );
		$this->assertStringContainsString( 'Rewards credit expiry failed', StoreDash_Helpers::$logs[0]['message'] );
		$this->assertStringContainsString( 'Deadlock', StoreDash_Helpers::$logs[0]['message'] );
		$this->assertSame( array( 'row_id' => (int) $a->id ), StoreDash_Helpers::$logs[0]['context'] );
		StoreDash_Helpers::$logs = array();
	}

	public function test_ci8_failed_write_inside_a_transaction_returns_wp_error_and_rolls_back(): void {
		$a = $this->earn( 'earn:a', 30 );
		$b = $this->earn( 'earn:b', 50 );
		$this->ledger->fail_update_on = (int) $b->id; // e.g. deadlock victim mid-allocation.
		$before                       = count( $this->ledger->rows );

		$result = $this->ledger->consume(
			'a@b.is',
			60,
			array(
				'idem_key' => 'spend:9',
				'order_id' => 9,
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'storedash_credit_db', $result->get_error_code() );
		$this->assertCount( $before, $this->ledger->rows, 'no spend row' );
		$this->assertSame( 30.0, (float) $this->ledger->rows[ $a->id ]->remaining, 'earlier decrement rolled back' );

		$this->ledger->fail_update_on = 0;
		$this->ledger->consume( 'a@b.is', 60, array( 'idem_key' => 'spend:10', 'order_id' => 10 ) );
		$this->ledger->fail_update_on = (int) $b->id;
		$release                      = $this->ledger->release_order( 10, 'release:10' );
		$this->assertInstanceOf( WP_Error::class, $release );
		$this->assertNull( $this->ledger->find_by_idem( 'release:10' ), 'no release row' );
		$this->assertSame( 20.0, $this->ledger->balance( 'a@b.is' ), 'nothing half-restored' );
	}

	public function test_ci8_real_primitives_throw_on_failed_sql(): void {
		$saved           = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = new class() {
			public $prefix     = 'wp_';
			public $last_error = '';
			public function prepare( $sql, ...$args ) {
				return $sql;
			}
			public function query( $sql ) {
				$this->last_error = 'Deadlock found when trying to get lock';
				return false;
			}
			public function get_row( $sql ) {
				$this->last_error = 'Lock wait timeout exceeded';
				return null;
			}
			public function get_var( $sql ) {
				return null;
			}
		};
		try {
			$ledger = new Ledger( 'ISK' );
			foreach ( array(
				array( 'db_update_remaining', array( 1, 0.0 ) ),
				array( 'db_update_meta', array( 1, array() ) ),
				array( 'db_update_remaining_meta', array( 1, 0.0, array() ) ),
				array( 'db_update_customer_key', array( 1, 'x@y.is' ) ),
				array( 'db_get', array( 1, true ) ),
			) as $call ) {
				$method = new ReflectionMethod( Ledger::class, $call[0] );
				if ( PHP_VERSION_ID < 80100 ) {
					$method->setAccessible( true );
				}
				try {
					$method->invokeArgs( $ledger, $call[1] );
					$this->fail( $call[0] . ' swallowed the SQL error' );
				} catch ( RuntimeException $e ) {
					$this->assertNotSame( '', $e->getMessage() );
				}
			}
			$plain = new ReflectionMethod( Ledger::class, 'db_get' );
			if ( PHP_VERSION_ID < 80100 ) {
				$plain->setAccessible( true );
			}
			$this->assertNull( $plain->invoke( $ledger, 1, false ), 'unlocked read: not found stays null' );
		} finally {
			$GLOBALS['wpdb'] = $saved;
		}
	}

	public function test_expire_due_self_heals_when_expire_row_exists_but_remaining_was_not_zeroed(): void {
		$old = $this->earn( 'earn:old', 40, '2026-09-01 00:00:00' );
		$this->ledger->expire_batch();
		$this->ledger->rows[ $old->id ]->remaining = 40.0; // simulate a crash between insert and update

		$this->assertSame( array(), $this->ledger->expire_batch()['results'] );
		$this->assertSame( 0.0, (float) $this->ledger->rows[ $old->id ]->remaining );
		$this->assertCount( 2, $this->ledger->rows, 'no duplicate expire row' );
	}

	// ── reads ──────────────────────────────────────────────────────────

	public function test_expiring_next_and_feed(): void {
		$this->earn( 'earn:a', 10, null, '2026-01-01 00:00:00' );
		$this->earn( 'earn:b', 20, '2026-11-01 00:00:00', '2026-02-01 00:00:00' );
		$this->earn( 'earn:c', 30, '2026-10-01 00:00:00', '2026-03-01 00:00:00' );

		$this->assertSame(
			array(
				'amount' => 30.0,
				'at'     => '2026-10-01 00:00:00',
			),
			$this->ledger->expiring_next( 'a@b.is' )
		);

		$feed = $this->ledger->feed( '2026-02-01 00:00:00', 1, 1 );
		$this->assertSame( 2, $feed['total'] );
		$this->assertCount( 1, $feed['rows'] );
		$this->assertSame( 'earn:b', $feed['rows'][0]->idem_key );

		$this->assertSame( 0.0, $this->ledger->balance( '' ) );
		$this->assertSame( 'a@b.is', Ledger::customer_key( '  A@B.is ' ) );
	}

	// ── CI-31: per-row revision (mirror stale-write guard + reconcile feed) ──

	/**
	 * Revision of the stored row.
	 *
	 * @param int $id Row id.
	 * @return int
	 */
	private function rev( int $id ): int {
		return (int) $this->ledger->rows[ $id ]->revision;
	}

	/**
	 * The affected[] entry for a row id.
	 *
	 * @param array $affected Affected entries.
	 * @param int   $id       Row id.
	 * @return array
	 */
	private function affected_for( array $affected, int $id ): array {
		foreach ( $affected as $entry ) {
			if ( $entry['id'] === $id ) {
				return $entry;
			}
		}
		$this->fail( "row {$id} not in affected[]" );
	}

	public function test_ci31_every_write_path_raises_the_row_revision_even_with_a_stuck_or_backward_clock(): void {
		$this->ledger->revision_clock = '1000';
		$a = $this->earn( 'earn:a', 100, '2026-12-01 00:00:00', '2026-01-01 00:00:00' );
		$b = $this->earn( 'earn:b', 100, null, '2026-02-01 00:00:00' );
		$this->assertSame( '1000', $this->ledger->rows[ $a->id ]->revision, 'insert stamps the clock' );
		$this->assertSame( '1000', $this->ledger->rows[ $b->id ]->revision );

		// consume (clock stuck): +1 per write, reported on each affected entry.
		$spend = $this->ledger->consume( 'a@b.is', 150, array( 'idem_key' => 'spend:1', 'order_id' => 1 ) );
		$this->assertSame( 1001, $this->rev( $a->id ) );
		$this->assertSame( 1001, $this->rev( $b->id ) );
		$this->assertSame( '1001', $this->affected_for( $spend['affected'], $a->id )['revision'] );
		$this->assertSame( '1001', $this->affected_for( $spend['affected'], $b->id )['revision'] );
		$this->assertSame( '1000', (string) $spend['row']->revision, 'the new spend row is stamped on insert' );

		// Idempotent replay reports the live revision, never a stale one.
		$replay = $this->ledger->consume( 'a@b.is', 150, array( 'idem_key' => 'spend:1', 'order_id' => 1 ) );
		$this->assertSame( '1001', $this->affected_for( $replay['affected'], $a->id )['revision'] );

		// release (clock went BACKWARD): still strictly increasing; the spend
		// row's meta.released write bumps the spend row too.
		$this->ledger->revision_clock = '500';
		$spend_before                 = $this->rev( (int) $spend['row']->id );
		$release                      = $this->ledger->release_order( 1, 'release:1' );
		$this->assertSame( 1002, $this->rev( $a->id ) );
		$this->assertSame( 1002, $this->rev( $b->id ) );
		$this->assertSame( '1002', $this->affected_for( $release['affected'], $b->id )['revision'] );
		$this->assertGreaterThan( $spend_before, $this->rev( (int) $spend['row']->id ), 'meta.released bumps the spend row' );

		// reverse_earn (clock jumps forward): takes the clock.
		$this->ledger->revision_clock = '9000';
		$reverse                      = $this->ledger->reverse_earn( $b->id, 10, 'reverse:r1' );
		$this->assertSame( 9000, $this->rev( $b->id ) );
		$this->assertSame( '9000', $reverse['affected'][0]['revision'] );

		// expire_batch (a was at 1002; the clock is ahead, so it takes the clock).
		$this->ledger->now = '2026-12-02 00:00:00';
		$expired           = $this->ledger->expire_batch()['results'];
		$this->assertCount( 1, $expired );
		$this->assertSame( 9000, $this->rev( $a->id ) );
		$this->assertSame( '9000', $expired[0]['affected'][0]['revision'] );

		// add_credit (manual / refund-as-credit) stamps its own row.
		$this->ledger->revision_clock = '9500';
		$grant                        = $this->ledger->add_credit(
			array(
				'customer_key' => 'a@b.is',
				'idem_key'     => 'grant:1',
				'amount'       => 5,
				'type'         => Ledger::TYPE_MANUAL,
			)
		);
		$this->assertSame( '9500', (string) $grant['row']->revision );
	}

	public function test_ci31_feed_since_revision_returns_changed_rows_in_revision_order_with_keyset(): void {
		$this->ledger->revision_clock = '1000';
		$a                            = $this->earn( 'earn:a', 100, null, '2026-01-01 00:00:00' );
		$this->ledger->revision_clock = '2000';
		$b                            = $this->earn( 'earn:b', 100, null, '2026-02-01 00:00:00' );
		$this->ledger->revision_clock = '3000';
		$c                            = $this->earn( 'earn:c', 100, null, '2026-03-01 00:00:00' );

		// An OLD row changes later: created_at mode would never return it again.
		$this->ledger->revision_clock = '4000';
		$spend                        = $this->ledger->consume( 'a@b.is', 30, array( 'idem_key' => 'spend:2' ) );
		$this->assertSame( 4000, $this->rev( $a->id ) );

		$feed = $this->ledger->feed_since_revision( '3500', 0, 1, 500 );
		$this->assertSame( 2, $feed['total'] );
		$this->assertSame(
			array( $a->id, (int) $spend['row']->id ),
			array_map( 'intval', array_column( $feed['rows'], 'id' ) ),
			'changed earn row + new spend row, ordered by (revision, id)'
		);
		$this->assertSame( 70.0, (float) $feed['rows'][0]->remaining, 'feed carries the current remaining' );

		// '0' = everything; keyset after (4000, a) leaves only the spend row.
		$this->assertSame( 4, $this->ledger->feed_since_revision( '0', 0, 1, 500 )['total'] );
		$keyset = $this->ledger->feed_since_revision( '4000', $a->id, 1, 500 );
		$this->assertSame( array( (int) $spend['row']->id ), array_map( 'intval', array_column( $keyset['rows'], 'id' ) ) );

		// Paging + per_page clamp.
		$page2 = $this->ledger->feed_since_revision( '0', 0, 2, 1 );
		$this->assertSame( array( $c->id ), array_map( 'intval', array_column( $page2['rows'], 'id' ) ), 'revision order: b(2000), c(3000), a(4000), spend(4000)' );
		$this->assertCount( 4, $this->ledger->feed_since_revision( '0', 0, 1, 9999 )['rows'] );
		$this->assertSame( $b->id, (int) $this->ledger->feed_since_revision( '0', 0, 1, 1 )['rows'][0]->id );
	}

	public function test_ci31_format_row_carries_revision_as_a_string_only_when_known(): void {
		$row = (object) array(
			'id'           => '42',
			'customer_key' => 'a@b.is',
			'user_id'      => null,
			'type'         => 'earn',
			'amount'       => '10.0000',
			'remaining'    => '10.0000',
			'currency'     => 'ISK',
			'order_id'     => null,
			'refund_id'    => null,
			'rule_id'      => null,
			'note'         => null,
			'expires_at'   => null,
			'created_at'   => '2026-09-11 16:00:00',
			'revision'     => '1757606400000000',
		);
		$this->assertSame( '1757606400000000', \StoreDash\Credit\Money::format_row( $row, '999999', 0 )['revision'] );

		unset( $row->revision );
		$this->assertArrayNotHasKey( 'revision', \StoreDash\Credit\Money::format_row( $row, '999999', 0 ), 'pre-column rows: no key, the mirror applies them unguarded' );
	}
}
