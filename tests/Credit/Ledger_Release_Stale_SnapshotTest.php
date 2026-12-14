<?php
/**
 * Two releases of one order at the same moment (audit 2026-12-14 CI-6).
 *
 * release_order() used to pick the spend row with a plain read before its
 * transaction and trust that copy's `partial_restored` / `released` meta. A
 * second release with a DIFFERENT idem key (cancel `release:{order}` racing an
 * item-return `release_refund:{refund}`, or two item-return refunds) started
 * from the same copy, waited on the first one's earn-row locks, then restored
 * the same credit again and overwrote the spend's meta.
 *
 * The race is modelled by handing the second call the spend row as it looked
 * before the first one committed. The spend must be re-read under lock inside
 * the transaction, so the stale copy changes nothing.
 *
 * @package StoreDash\Tests\Credit
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Credit\Ledger;

require_once __DIR__ . '/LedgerTest.php'; // Memory_Ledger.

/**
 * Memory ledger whose pre-transaction spend lookup can be pinned to an old
 * copy, and that can run a callback between that lookup and the transaction.
 */
class Stale_Spend_Ledger extends Memory_Ledger {

	/** @var object|null Spend row as a racing request read it; null = live lookup. */
	public $stale_spend = null;
	/** @var callable|null Runs once right before the next transaction opens. */
	public $before_begin = null;
	/** @var int[] Row ids read with the lock flag, in order. */
	public $locked_ids = array();

	protected function latest_unreleased_spend( int $order_id ) {
		if ( null !== $this->stale_spend ) {
			return clone $this->stale_spend;
		}
		return parent::latest_unreleased_spend( $order_id );
	}

	/** The live lookup, for capturing the copy a racing request would hold. */
	public function capture_spend( int $order_id ) {
		return parent::latest_unreleased_spend( $order_id );
	}

	protected function db_get( int $id, bool $lock = false ) {
		if ( $lock ) {
			$this->locked_ids[] = $id;
		}
		return parent::db_get( $id, $lock );
	}

	protected function db_begin(): void {
		if ( $this->before_begin ) {
			$hook               = $this->before_begin;
			$this->before_begin = null;
			$hook();
		}
		parent::db_begin();
	}
}

/**
 * @covers \StoreDash\Credit\Ledger::release_order
 */
class Ledger_Release_Stale_SnapshotTest extends TestCase {

	private const ORDER = 55;
	private const KEY   = 'a@b.is';

	/** @var Stale_Spend_Ledger */
	private $ledger;
	/** @var object Earn row. */
	private $earn;
	/** @var object Spend row of the order. */
	private $spend;

	protected function setUp(): void {
		parent::setUp();
		$this->ledger = new Stale_Spend_Ledger();

		// An order fully paid with 10,000 of credit.
		$earned = $this->ledger->add_credit(
			array(
				'customer_key' => self::KEY,
				'amount'       => 10000,
				'idem_key'     => 'earn:a',
				'order_id'     => 100,
			)
		);
		$this->assertNotInstanceOf( WP_Error::class, $earned );
		$this->earn = $earned['row'];

		$spent = $this->ledger->consume(
			self::KEY,
			10000,
			array(
				'idem_key' => 'spend:' . self::ORDER,
				'order_id' => self::ORDER,
			)
		);
		$this->assertNotInstanceOf( WP_Error::class, $spent );
		$this->spend = $spent['row'];
		$this->assertSame( 0.0, $this->ledger->balance( self::KEY ) );
	}

	private function spend_meta(): array {
		return json_decode( $this->ledger->rows[ $this->spend->id ]->meta, true );
	}

	/** Sum of every release (positive reverse) row written for the order. */
	private function total_restored(): float {
		$sum = 0.0;
		foreach ( $this->ledger->rows as $row ) {
			if ( Ledger::TYPE_REVERSE === $row->type && (int) $row->order_id === self::ORDER ) {
				$sum += (float) $row->amount;
			}
		}
		return $sum;
	}

	public function test_full_release_on_a_stale_snapshot_after_a_partial_restores_only_what_is_still_held(): void {
		// The cancel request reads the spend before the item-return commits.
		$this->ledger->stale_spend = $this->ledger->capture_spend( self::ORDER );

		$partial = $this->ledger->release_order( self::ORDER, 'release_refund:900', array(), 4000.0, true );
		$this->assertTrue( $partial['created'] );
		$this->assertSame( 4000.0, (float) $partial['row']->amount );

		$full = $this->ledger->release_order( self::ORDER, 'release:' . self::ORDER );

		$this->assertTrue( $full['created'] );
		$this->assertSame( 6000.0, (float) $full['row']->amount, 'only the 6,000 still held comes back' );
		$this->assertSame( 10000.0, (float) $this->ledger->rows[ $this->earn->id ]->remaining );
		$this->assertSame( 10000.0, $this->ledger->balance( self::KEY ), 'restored == allocated, never 14,000' );
		$this->assertSame( 10000.0, $this->total_restored() );

		$meta = $this->spend_meta();
		$this->assertSame( (int) $full['row']->id, (int) $meta['released'] );
		$this->assertEquals( array( $this->earn->id => 10000.0 ), $meta['partial_restored'] );

		$this->ledger->stale_spend = null;
		$this->assertNull( $this->ledger->release_order( self::ORDER, 'release:' . self::ORDER . ':2' ), 'spend is released' );
	}

	public function test_partial_release_on_a_stale_snapshot_after_a_full_release_restores_nothing(): void {
		// The item-return request reads the spend before the cancel commits.
		$this->ledger->stale_spend = $this->ledger->capture_spend( self::ORDER );

		$full = $this->ledger->release_order( self::ORDER, 'release:' . self::ORDER );
		$this->assertSame( 10000.0, (float) $full['row']->amount );
		$rows_after_full = count( $this->ledger->rows );

		$partial = $this->ledger->release_order( self::ORDER, 'release_refund:900', array(), 4000.0, true );

		$this->assertNull( $partial, 'nothing left to release' );
		$this->assertCount( $rows_after_full, $this->ledger->rows, 'no second release row' );
		$this->assertSame( 10000.0, $this->ledger->balance( self::KEY ), 'never 14,000' );
		$this->assertSame( 10000.0, $this->total_restored() );
		$this->assertSame( (int) $full['row']->id, (int) $this->spend_meta()['released'], 'the released stamp survives' );
	}

	public function test_second_partial_on_a_stale_snapshot_adds_to_what_the_first_gave_back(): void {
		// Two item-return refunds read the spend at the same moment.
		$this->ledger->stale_spend = $this->ledger->capture_spend( self::ORDER );

		$first  = $this->ledger->release_order( self::ORDER, 'release_refund:900', array(), 7000.0, true );
		$second = $this->ledger->release_order( self::ORDER, 'release_refund:901', array(), 7000.0, true );

		$this->assertSame( 7000.0, (float) $first['row']->amount );
		$this->assertSame( 3000.0, (float) $second['row']->amount, 'only 3,000 was still held' );
		$this->assertSame( 10000.0, $this->ledger->balance( self::KEY ) );
		$this->assertSame( 10000.0, $this->total_restored() );

		$meta = $this->spend_meta();
		$this->assertEquals( array( $this->earn->id => 10000.0 ), $meta['partial_restored'] );
		$this->assertSame( (int) $second['row']->id, (int) $meta['released'], 'all back: the second partial is final' );
		$this->assertTrue( json_decode( $second['row']->meta, true )['final'] );
	}

	public function test_stale_partial_does_not_wipe_an_earlier_partial_from_the_spend_meta(): void {
		$this->ledger->stale_spend = $this->ledger->capture_spend( self::ORDER );

		$this->ledger->release_order( self::ORDER, 'release_refund:900', array(), 4000.0, true );
		$this->ledger->release_order( self::ORDER, 'release_refund:901', array(), 4000.0, true );

		$this->assertEquals( array( $this->earn->id => 8000.0 ), $this->spend_meta()['partial_restored'] );
		$this->assertArrayNotHasKey( 'released', $this->spend_meta() );

		// A later cancel (fresh read) gives back the last 2,000, not 6,000.
		$this->ledger->stale_spend = null;
		$full                      = $this->ledger->release_order( self::ORDER, 'release:' . self::ORDER );

		$this->assertSame( 2000.0, (float) $full['row']->amount );
		$this->assertSame( 10000.0, $this->ledger->balance( self::KEY ) );
		$this->assertSame( 10000.0, $this->total_restored() );
	}

	public function test_spend_row_is_locked_before_the_earn_rows(): void {
		$this->ledger->locked_ids = array();

		$this->ledger->release_order( self::ORDER, 'release:' . self::ORDER );

		$this->assertSame(
			array( (int) $this->spend->id, (int) $this->earn->id ),
			$this->ledger->locked_ids,
			'lock order: spend row first, then the rows it took from'
		);
	}

	public function test_same_key_release_that_lands_before_the_transaction_is_replayed(): void {
		$key = 'release:' . self::ORDER;
		// Another request with the SAME key commits between the first idem check and the transaction.
		$this->ledger->before_begin = function () use ( $key ) {
			$this->ledger->release_order( self::ORDER, $key );
		};

		$result = $this->ledger->release_order( self::ORDER, $key );

		$this->assertFalse( $result['created'], 'replay, not a second release' );
		$this->assertSame( 10000.0, (float) $result['row']->amount );
		$this->assertSame( 10000.0, $this->ledger->balance( self::KEY ) );
		$this->assertSame( 10000.0, $this->total_restored() );
		$this->assertSame( 0, $this->ledger->rollbacks, 'the replay is answered inside the transaction, nothing to undo' );
	}

	public function test_spend_deleted_before_the_lock_releases_nothing(): void {
		$this->ledger->stale_spend = $this->ledger->capture_spend( self::ORDER );
		unset( $this->ledger->rows[ $this->spend->id ] );
		$rows = count( $this->ledger->rows );

		$this->assertNull( $this->ledger->release_order( self::ORDER, 'release:' . self::ORDER ) );
		$this->assertCount( $rows, $this->ledger->rows );
		$this->assertSame( 0.0, $this->ledger->balance( self::KEY ) );
	}
}
