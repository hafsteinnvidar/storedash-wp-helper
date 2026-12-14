<?php
/**
 * Credit that expired while an order held it is gone for good — but it did
 * pay for that order. A later re-reserve for the same order (Recalculate
 * shrinking the credit fee line, cancel/fail → reopen) must not take the
 * customer's other credit to pay that part a second time
 * (audit 2026-12-07 MF-5).
 *
 * @package StoreDash\Tests\Credit
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Credit\Engine\Refund_Handler;
use StoreDash\Credit\Engine\Spend_Handler;
use StoreDash\Credit\Settings;

require_once __DIR__ . '/Spend_HandlerTest.php'; // Memory_Ledger, Spend_Test_Order, stubs.

/**
 * @covers \StoreDash\Credit\Engine\Spend_Handler
 * @covers \StoreDash\Credit\Ledger::release_order
 */
class Spend_Expired_Credit_ReserveTest extends TestCase {

	const KEY = 'shopper@example.com';

	/** @var Memory_Ledger */
	private $ledger;
	/** @var Spend_Handler */
	private $handler;

	protected function setUp(): void {
		$GLOBALS['__test_price_decimals'] = 0;
		$GLOBALS['sd_test_user_lookup']   = static function ( $field, $user_id ) {
			$user             = new stdClass();
			$user->ID         = (int) $user_id;
			$user->user_email = self::KEY;
			return $user;
		};
		$GLOBALS['__seo_options'][ Settings::OPTION ] = array( 'enabled' => true );

		$this->ledger      = new Memory_Ledger();
		$this->handler     = new Spend_Handler( $this->ledger, new stdClass() );
		$this->ledger->now = '2026-01-01 00:00:00';
	}

	protected function tearDown(): void {
		$GLOBALS['__test_price_decimals'] = 2;
		unset( $GLOBALS['sd_test_user_lookup'], $GLOBALS['__seo_options'][ Settings::OPTION ] );
	}

	/**
	 * Two earn rows: `earn:old` expires 2026-02-01 (FIFO spends it first),
	 * `earn:new` (2000) lives until 2027.
	 *
	 * @param float $old Amount on the soon-expiring row.
	 */
	private function seed( float $old ): void {
		$this->ledger->add_credit( array( 'customer_key' => self::KEY, 'user_id' => 5, 'idem_key' => 'earn:old', 'amount' => $old, 'expires_at' => '2026-02-01 00:00:00' ) );
		$this->ledger->add_credit( array( 'customer_key' => self::KEY, 'user_id' => 5, 'idem_key' => 'earn:new', 'amount' => 2000, 'expires_at' => '2027-01-01 00:00:00' ) );
	}

	private function expire_old(): void {
		$this->ledger->now = '2026-03-01 00:00:00';
	}

	private function order( int $id, float $fee, string $status = 'processing' ): Spend_Test_Order {
		$order              = new Spend_Test_Order();
		$order->id          = $id;
		$order->customer_id = 5;
		$order->status      = $status;
		$order->lines       = array( 1 => new GC_Test_Item( 10000.0 ) );
		$order->fees        = array( 20 => new GC_Test_Item( -$fee, 1, array( Spend_Handler::FEE_ITEM_META => '1' ) ) );
		$order->total       = 10000.0 - $fee;
		$order->handler     = $this->handler;
		return $order;
	}

	// ── Classic order-pay (CI-25, 2026-12-14) ───────────────────────────

	public function test_order_pay_after_the_spent_credit_expired_takes_nothing_and_lets_payment_go_ahead(): void {
		$GLOBALS['__credit_test_notices'] = array();
		$this->seed( 1000 );
		$order = $this->order( 85, 1000, 'pending' );
		$this->handler->on_classic_order_processed( 85, array(), $order ); // FIFO takes earn:old.

		$this->expire_old();
		$order->update_status( 'failed' ); // Declined: the expired row cannot come back.
		$this->assertSame( 2000.0, $this->ledger->balance( self::KEY ) );

		$this->handler->on_before_pay_action( $order );

		$this->assertSame( array(), $GLOBALS['__credit_test_notices'], 'the expired credit already paid: no block' );
		$this->assertSame( 2000.0, $this->ledger->balance( self::KEY ), 'no other credit is taken' );
		$this->assertNull( $this->ledger->find_by_idem( 'spend:85:2' ) );
		$this->assertSame( '1', $order->meta[ Spend_Handler::META_RELEASED ] );
		$this->assertSame( 'failed', $order->get_status(), 'nothing held → no need for the pending step' );
		unset( $GLOBALS['__credit_test_notices'] );
	}

	private function release_meta( string $idem ): array {
		$row = $this->ledger->find_by_idem( $idem );
		$this->assertNotNull( $row, $idem );
		return (array) json_decode( (string) $row->meta, true );
	}

	// ── Recalculate shrinks the credit fee line ─────────────────────────

	public function test_fee_shrink_after_the_spent_credit_expired_takes_no_other_credit(): void {
		$this->seed( 1000 );
		$order = $this->order( 80, 1000 );
		$this->handler->on_classic_order_processed( 80, array(), $order ); // FIFO takes earn:old.
		$this->assertSame( 2000.0, $this->ledger->balance( self::KEY ) );

		$this->expire_old();
		$order->fees[20]->set_total( -800 ); // Recalculate shrank the credit line.
		$this->handler->on_fees_adjusted( $order );

		$this->assertSame( 2000.0, $this->ledger->balance( self::KEY ), 'shrink must never take more credit' );
		$this->assertNull( $this->ledger->find_by_idem( 'spend:80:2' ), 'the expired 1000 already covers the 800 line' );
		$this->assertSame( 800.0, (float) $order->meta[ Spend_Handler::META_APPLIED ], 'applied follows the fee line' );
		$this->assertSame( '1', $order->meta[ Spend_Handler::META_RELEASED ], 'nothing is held any more' );

		// Nothing held → a later cancel and reopen change nothing either.
		$order->update_status( 'cancelled' );
		$order->update_status( 'processing' );
		$this->assertSame( 2000.0, $this->ledger->balance( self::KEY ) );
	}

	public function test_fee_shrink_with_part_of_the_spend_expired_gives_back_the_difference(): void {
		$this->seed( 600 );
		$order = $this->order( 82, 1000 );
		$this->handler->on_classic_order_processed( 82, array(), $order ); // 600 earn:old + 400 earn:new.
		$this->assertSame( 1600.0, $this->ledger->balance( self::KEY ) );

		$this->expire_old();
		$order->fees[20]->set_total( -800 );
		$this->handler->on_fees_adjusted( $order );

		$this->assertSame( 1800.0, $this->ledger->balance( self::KEY ), 'line shrank by 200 → 200 back, nothing more taken' );
		$spend = $this->ledger->find_by_idem( 'spend:82:2' );
		$this->assertSame( -200.0, (float) $spend->amount, '800 line = 600 expired (already paid) + 200 held' );
		$this->assertSame( 800.0, (float) $order->meta[ Spend_Handler::META_APPLIED ] );
		$this->assertSame( '0', $order->meta[ Spend_Handler::META_RELEASED ] );

		// Cancel returns what is held; reopening takes exactly that again.
		$order->update_status( 'cancelled' );
		$this->assertSame( 2000.0, $this->ledger->balance( self::KEY ) );
		$order->update_status( 'processing' );
		$this->assertSame( 1800.0, $this->ledger->balance( self::KEY ) );
	}

	// ── Cancel / fail → reopen ──────────────────────────────────────────

	public function test_cancel_then_reopen_across_an_expiry_does_not_charge_twice(): void {
		$this->seed( 1000 );
		$order = $this->order( 81, 1000 );
		$this->handler->on_classic_order_processed( 81, array(), $order ); // FIFO takes earn:old.

		$this->expire_old();
		$order->update_status( 'cancelled' ); // Release: the expired row cannot come back.
		$this->assertSame( 2000.0, $this->ledger->balance( self::KEY ) );
		$this->assertSame( 1000.0, (float) $this->release_meta( 'release:81' )['expired_skipped'] );

		$order->update_status( 'processing' );
		$this->assertSame( 2000.0, $this->ledger->balance( self::KEY ), 'reopen must not charge the expired part again' );
		$this->assertNull( $this->ledger->find_by_idem( 'spend:81:2' ) );
	}

	public function test_repeated_cancel_and_reopen_keeps_counting_the_expired_part(): void {
		$this->seed( 600 );
		$order = $this->order( 83, 1000 );
		$this->handler->on_classic_order_processed( 83, array(), $order ); // 600 earn:old + 400 earn:new.
		$this->expire_old();
		$this->assertSame( 1600.0, $this->ledger->balance( self::KEY ) );

		$order->update_status( 'cancelled' );
		$this->assertSame( 2000.0, $this->ledger->balance( self::KEY ), 'the 400 still valid comes back' );
		$order->update_status( 'processing' );
		$this->assertSame( 1600.0, $this->ledger->balance( self::KEY ), 'reopen takes back exactly what the cancel returned' );
		$this->assertSame( -400.0, (float) $this->ledger->find_by_idem( 'spend:83:2' )->amount );

		$order->update_status( 'cancelled' );
		$this->assertSame( 2000.0, $this->ledger->balance( self::KEY ) );
		$order->update_status( 'processing' );
		$this->assertSame( 1600.0, $this->ledger->balance( self::KEY ), 'second reopen: still 400, not the full 1000' );
		$this->assertSame( -400.0, (float) $this->ledger->find_by_idem( 'spend:83:3' )->amount );
	}

	public function test_reopen_after_refund_credit_and_an_expiry_takes_back_what_the_cancel_returned(): void {
		$this->seed( 600 );
		$order = $this->order( 84, 1000 );
		$this->handler->on_classic_order_processed( 84, array(), $order ); // 600 earn:old + 400 earn:new.

		// Half of the cash refunded → 500 back as refund credit.
		$m = new ReflectionMethod( Refund_Handler::class, 'refund_as_credit' );
		if ( PHP_VERSION_ID < 80100 ) {
			$m->setAccessible( true );
		}
		$m->invokeArgs( new Refund_Handler( $this->ledger ), array( $order, new WC_Order_Refund( 940, 4500.0 ), 0.5, 0 ) );
		$this->assertSame( 500.0, $this->ledger->refunded_as_credit_total( 84 ) );

		$this->expire_old();
		$before = $this->ledger->balance( self::KEY );

		$order->update_status( 'cancelled' ); // Cap 500: earn:old expired, earn:new gives its 400.
		$this->assertSame( $before + 400.0, $this->ledger->balance( self::KEY ) );
		$this->assertSame( 100.0, (float) $this->release_meta( 'release:84' )['expired_skipped'], 'only the part of the cap that expiry ate' );

		$order->update_status( 'processing' );
		$this->assertSame( $before, $this->ledger->balance( self::KEY ), 'cancel + reopen is a no-op on the balance' );
		$this->assertSame( -400.0, (float) $this->ledger->find_by_idem( 'spend:84:2' )->amount );
	}

	// ── Nothing expired: rows exactly as before ─────────────────────────

	public function test_without_an_expiry_release_rows_and_re_reserves_are_unchanged(): void {
		$this->seed( 600 );
		$order = $this->order( 85, 1000 );
		$this->handler->on_classic_order_processed( 85, array(), $order ); // 600 earn:old + 400 earn:new.

		$order->fees[20]->set_total( -800 );
		$this->handler->on_fees_adjusted( $order ); // Nothing expired yet.
		$this->assertArrayNotHasKey( 'expired_skipped', $this->release_meta( 'release:85' ) );
		$this->assertSame( -800.0, (float) $this->ledger->find_by_idem( 'spend:85:2' )->amount, 'full new amount re-reserved' );
		$this->assertSame( 1800.0, $this->ledger->balance( self::KEY ) );

		$order->update_status( 'cancelled' );
		$this->assertArrayNotHasKey( 'expired_skipped', $this->release_meta( 'release:85:2' ) );
		$order->update_status( 'processing' );
		$this->assertSame( -800.0, (float) $this->ledger->find_by_idem( 'spend:85:3' )->amount );
		$this->assertSame( 1800.0, $this->ledger->balance( self::KEY ) );
	}
}
