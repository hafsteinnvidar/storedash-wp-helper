<?php
/**
 * Refund_Handler earned-credit claw-back:
 * - refunds after an earn that already excluded earlier refunds (MF-7);
 * - cancelling an order that earned credit (CI-32), incl. reopen → re-earn.
 *
 * Real Earn_Handler / Refund_Handler / Ledger logic on the in-memory ledger.
 *
 * @package StoreDash\Tests\Credit
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Credit\Engine\Earn_Handler;
use StoreDash\Credit\Engine\Refund_Handler;
use StoreDash\Credit\Ledger;
use StoreDash\Credit\Settings;

require_once __DIR__ . '/credit-engine-stubs.php';
require_once __DIR__ . '/../GiftCard/order-doubles.php'; // WC_Order_Refund double.

/**
 * @covers \StoreDash\Credit\Engine\Refund_Handler
 */
class Refund_Handler_EarnTest extends TestCase {

	const KEY = 'guest@x.com';

	/** @var Memory_Ledger */
	private $ledger;
	/** @var Earn_Handler */
	private $earn;
	/** @var Refund_Handler */
	private $refunds;

	protected function setUp(): void {
		$GLOBALS['__seo_options'][ Settings::OPTION ]            = array(
			'enabled'                 => true,
			'earn_on_status'          => 'completed',
			'refund_credit_as_credit' => false,
		);
		$GLOBALS['__seo_options'][ Settings::ENABLED_AT_OPTION ] = '2026-10-01 00:00:00';
		// Only accounts earn: the orders belong to user 9 (account email = KEY).
		$GLOBALS['sd_test_user_lookup']                          = static function ( $field, $value ) {
			if ( 'id' === $field && 9 === (int) $value ) {
				return (object) array(
					'ID'         => 9,
					'user_email' => self::KEY,
					'roles'      => array( 'customer' ),
				);
			}
			return false;
		};
		$this->ledger  = new Memory_Ledger();
		$rules         = new Credit_Test_Rules(
			array(
				array(
					'supabase_id' => 'r1',
					'name'        => '10%',
					'enabled'     => true,
					'priority'    => 0,
					'kind'        => 'percent',
					'value'       => 10,
					'conditions'  => array(),
				),
			)
		);
		$this->earn    = new Earn_Handler( $this->ledger, $rules, new Credit_Test_Eligibility() );
		$this->refunds = new Refund_Handler( $this->ledger );
	}

	protected function tearDown(): void {
		unset(
			$GLOBALS['__seo_options'][ Settings::OPTION ],
			$GLOBALS['__seo_options'][ Settings::ENABLED_AT_OPTION ],
			$GLOBALS['sd_test_user_lookup']
		);
		$GLOBALS['__test_wc_order'] = null;
	}

	private function order( int $id, float $total ): Credit_Test_Order {
		$order                = new Credit_Test_Order();
		$order->id            = $id;
		$order->total         = $total;
		$order->status        = 'completed';
		$order->billing_email = self::KEY;
		$order->customer_id   = 9;
		$order->lines         = array( new Credit_Test_Line( $total, 0.0, new WC_Product( 7 ) ) );
		return $order;
	}

	private function earn( Credit_Test_Order $order ) {
		return $this->earn->maybe_earn( $order, Settings::get() );
	}

	private function refund( Credit_Test_Order $order, int $refund_id, float $amount ): void {
		$refund                = new WC_Order_Refund( $refund_id, $amount );
		$order->refund_list[]  = $refund;
		$order->refunded      += $amount;
		$this->refunds->on_refund( $order, $refund );
	}

	private function cancel( Credit_Test_Order $order ): void {
		$order->status = 'cancelled';
		$this->refunds->on_cancelled( $order );
	}

	/** @return object[] */
	private function rows_by_prefix( string $prefix ): array {
		return array_values(
			array_filter(
				$this->ledger->rows,
				static function ( $row ) use ( $prefix ) {
					return 0 === strpos( $row->idem_key, $prefix );
				}
			)
		);
	}

	// --- MF-7 -------------------------------------------------------------

	public function test_mf7_refund_after_earn_prorates_against_unrefunded_base(): void {
		// T=100: 50 refunded while processing, then completed (earns 10% of 50 = 5),
		// then the other 50 is refunded → the whole earn goes back.
		$order           = $this->order( 500, 100.0 );
		$order->refunded = 50.0;
		$this->earn( $order );
		$this->assertEquals( 5.0, $this->ledger->balance( self::KEY ) );

		$this->refund( $order, 9001, 50.0 );

		$reverse = $this->ledger->find_by_idem( 'reverse:9001' );
		$this->assertNotNull( $reverse );
		$this->assertEquals( -5.0, (float) $reverse->amount );
		$this->assertEquals( 0.0, $this->ledger->balance( self::KEY ) );
	}

	public function test_mf7_order_earned_before_the_fix_keeps_order_total_share(): void {
		$order = $this->order( 501, 100.0 );
		$this->earn( $order );
		$order->delete_meta_data( Earn_Handler::META_EARNED_REFUNDED_BASE ); // Legacy order: no meta.

		$this->refund( $order, 9002, 50.0 );

		$this->assertEquals( -5.0, (float) $this->ledger->find_by_idem( 'reverse:9002' )->amount );
		$this->assertEquals( 5.0, $this->ledger->balance( self::KEY ) );
	}

	// --- CI-32 ------------------------------------------------------------

	public function test_ci32_cancel_reverses_earned_credit(): void {
		$order = $this->order( 600, 100.0 );
		$this->earn( $order );
		$this->assertEquals( 10.0, $this->ledger->balance( self::KEY ) );

		$this->cancel( $order );

		$row = $this->ledger->find_by_idem( 'reverse_cancel:600:1' );
		$this->assertNotNull( $row );
		$this->assertSame( Ledger::TYPE_REVERSE, $row->type );
		$this->assertEquals( -10.0, (float) $row->amount );
		$this->assertEquals( 0.0, $this->ledger->balance( self::KEY ) );
		$this->assertStringContainsString( 'after cancellation', end( $order->notes ) );
		$this->assertSame( '', $order->get_meta( Earn_Handler::META_EARNED ) );
		$this->assertSame( 1, (int) $order->get_meta( Earn_Handler::META_EARN_CANCELS ) );
	}

	public function test_ci32_cancel_after_partial_refund_reverses_only_the_remainder(): void {
		$order = $this->order( 601, 100.0 );
		$this->earn( $order );
		$this->refund( $order, 9003, 50.0 ); // Reverses 5.

		$this->cancel( $order );

		$this->assertEquals( -5.0, (float) $this->ledger->find_by_idem( 'reverse_cancel:601:1' )->amount );
		$this->assertEquals( 0.0, $this->ledger->balance( self::KEY ) );
		$this->assertSame( '', $order->get_meta( Earn_Handler::META_EARNED ), 'fully clawed back → reopen may re-earn' );
	}

	public function test_ci32_double_cancel_is_idempotent(): void {
		$order = $this->order( 602, 100.0 );
		$this->earn( $order );

		$this->cancel( $order );
		$this->cancel( $order );

		$this->assertCount( 1, $this->rows_by_prefix( 'reverse_cancel:602:' ) );
		$this->assertEquals( 0.0, $this->ledger->balance( self::KEY ) );
	}

	public function test_ci32_cancel_reopen_re_earns_once_then_cancel_again_reverses_it(): void {
		$order = $this->order( 603, 100.0 );
		$this->earn( $order );
		$this->cancel( $order );

		$order->status = 'completed'; // Reopened.
		$again         = $this->earn( $order );
		$this->assertNotNull( $again );
		$this->assertSame( 'earn:603:2', $again['row']->idem_key );
		$this->assertNull( $this->earn( $order ), 're-earns only once' );
		$this->assertEquals( 10.0, $this->ledger->balance( self::KEY ) );

		$this->cancel( $order );

		$this->assertEquals( -10.0, (float) $this->ledger->find_by_idem( 'reverse_cancel:603:2' )->amount );
		$this->assertEquals( 0.0, $this->ledger->balance( self::KEY ) );
	}

	public function test_ci4_refund_reversal_of_the_first_earn_does_not_count_for_the_re_earn(): void {
		$order = $this->order( 606, 100.0 );
		$this->earn( $order );                // E1 = 10.
		$this->refund( $order, 6061, 50.0 );  // reverse:6061 = -5 from E1.
		$this->cancel( $order );              // Other 5 → fully → meta cleared.

		$order->status = 'completed';
		$again         = $this->earn( $order ); // E2 = 5 (50 left unrefunded).
		$this->assertSame( 'earn:606:2', $again['row']->idem_key );
		$this->ledger->consume(
			self::KEY,
			5.0,
			array(
				'idem_key' => 'spend:778',
				'type'     => Ledger::TYPE_SPEND,
				'order_id' => 778,
			)
		);

		$this->cancel( $order ); // E2 spent: nothing to take back.
		$this->assertNotSame( '', $order->get_meta( Earn_Handler::META_EARNED ), 'spent re-earn keeps its meta' );

		$order->status = 'completed';
		$this->assertNull( $this->earn( $order ), 'no third earn' );
		$this->assertEmpty( $this->rows_by_prefix( 'earn:606:3' ) );
	}

	public function test_ci32_partly_spent_earn_is_not_earned_again_on_reopen(): void {
		$order = $this->order( 604, 100.0 );
		$this->earn( $order );
		$this->ledger->consume(
			self::KEY,
			4.0,
			array(
				'idem_key' => 'spend:777',
				'type'     => Ledger::TYPE_SPEND,
				'order_id' => 777,
			)
		);

		$this->cancel( $order );

		$this->assertEquals( -6.0, (float) $this->ledger->find_by_idem( 'reverse_cancel:604:1' )->amount );
		$this->assertNotSame( '', $order->get_meta( Earn_Handler::META_EARNED ) );
		$this->assertStringContainsString( 'not earned again', end( $order->notes ) );
		$order->status = 'completed';
		$this->assertNull( $this->earn( $order ), 'customer kept 4 of the first earn: no second earn' );
		$this->assertEquals( 0.0, $this->ledger->balance( self::KEY ) );
	}

	// --- CI-9: earned, then the payment is lost ----------------------------

	private function lose_payment( Credit_Test_Order $order ): void {
		$order->status = 'failed';
		$this->refunds->on_cancelled( $order );
	}

	public function test_ci9_failed_after_earning_reverses_and_a_later_payment_earns_once(): void {
		$order = $this->order( 610, 100.0 );
		$this->earn( $order );

		$this->lose_payment( $order );
		$this->assertEquals( 0.0, $this->ledger->balance( self::KEY ) );
		$this->assertStringContainsString( 'because the order failed', end( $order->notes ) );

		$this->cancel( $order ); // Failed → cancelled: nothing more to take.
		$this->assertCount( 1, $this->rows_by_prefix( 'reverse_cancel:610:' ) );

		$order->status = 'completed';
		$this->assertSame( 'earn:610:2', $this->earn( $order )['row']->idem_key );
		$this->assertNull( $this->earn( $order ) );
		$this->assertEquals( 10.0, $this->ledger->balance( self::KEY ) );
	}

	public function test_ci9_declined_checkout_that_never_earned_is_untouched(): void {
		$order = $this->order( 611, 100.0 );

		$this->lose_payment( $order );

		$this->assertSame( array(), $this->ledger->rows );
		$this->assertSame( array(), $order->notes );
		$this->assertSame( '', $order->get_meta( Earn_Handler::META_EARN_CANCELS ) );
	}

	// --- CI-10: deleted refund ----------------------------------------------

	public function test_ci10_deleting_a_refund_that_changed_credit_adds_a_warning_and_no_ledger_change(): void {
		$order = $this->order( 620, 100.0 );
		$this->earn( $order );
		$this->refund( $order, 801, 50.0 );
		$rows                       = $this->ledger->rows;
		$GLOBALS['__test_wc_order'] = $order;

		$this->refunds->on_refund_deleted( 801, 620 ); // wp-admin.
		$this->assertStringContainsString( 'Refund #801 was deleted', end( $order->notes ) );

		$count = count( $order->notes );
		$this->refunds->on_rest_refund_deleted( // wc/v3: the object's id is already 0.
			new WC_Order_Refund( 0 ),
			null,
			array(
				'id'       => '801',
				'order_id' => '620',
			)
		);
		$this->assertCount( $count + 1, $order->notes );
		$this->assertEquals( $rows, $this->ledger->rows );
	}

	public function test_ci10_a_reversal_only_recorded_as_owed_is_warned_about_too(): void {
		$order = $this->order( 621, 100.0 );
		$this->earn( $order );
		$this->ledger->consume(
			self::KEY,
			10.0,
			array(
				'idem_key' => 'spend:779',
				'order_id' => 779,
			)
		);
		$this->refund( $order, 802, 50.0 );
		$this->assertNull( $this->ledger->find_by_idem( 'reverse:802' ) );

		$this->refunds->on_refund_deleted( 802, $order );

		$this->assertStringContainsString( 'Refund #802 was deleted', end( $order->notes ) );
	}

	public function test_ci10_a_refund_without_credit_effect_gets_no_note(): void {
		$order = $this->order( 622, 100.0 );
		$this->refund( $order, 803, 50.0 ); // Never earned, no credit spent.

		$this->refunds->on_refund_deleted( 803, $order );
		$this->refunds->on_refund_deleted( 803, new WC_Order_Refund( 5 ) );

		$this->assertSame( array(), $order->notes );
	}

	public function test_ci32_order_that_never_earned_is_untouched(): void {
		$order = $this->order( 605, 100.0 );

		$this->cancel( $order );

		$this->assertSame( array(), $this->ledger->rows );
		$this->assertSame( '', $order->get_meta( Earn_Handler::META_EARN_CANCELS ) );
	}
}
