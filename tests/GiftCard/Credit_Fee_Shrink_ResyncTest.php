<?php
/**
 * Admin Recalculate shrinking the Rewards credit fee line must re-sync the
 * credit ledger to the new fee amount (store-credit ultra audit 2026-11-30
 * MF-4), through its own action — the gift card action stays quiet.
 *
 * @package StoreDash\Tests\GiftCard
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Credit\Payment_Fee_Pass;
use StoreDash\Credit\Settings;
use StoreDash\Credit\Engine\Spend_Handler;

require_once __DIR__ . '/../Credit/Spend_HandlerTest.php'; // Memory_Ledger, Spend_Test_Order, stubs.

/**
 * Pass whose payment-fee actions go straight to listeners.
 */
class Credit_Shrink_Test_Pass extends Payment_Fee_Pass {
	public $card_fired   = 0;
	public $credit_fired = 0;
	public $listeners    = array();

	protected function fees_adjusted( $order ): void {
		++$this->card_fired;
	}

	protected function credit_fee_adjusted( $order ): void {
		++$this->credit_fired;
		foreach ( $this->listeners as $listener ) {
			call_user_func( $listener, $order );
		}
	}
}

/**
 * @covers \StoreDash\Credit\Payment_Fee_Pass::order_after_totals
 * @covers \StoreDash\Credit\Engine\Spend_Handler::on_fees_adjusted
 */
class Credit_Fee_Shrink_ResyncTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['__test_price_decimals'] = 0;
		$GLOBALS['sd_test_user_lookup']   = static function ( $field, $user_id ) {
			$user             = new stdClass();
			$user->ID         = (int) $user_id;
			$user->user_email = 'a@b.is';
			return $user;
		};
		$GLOBALS['__seo_options'][ Settings::OPTION ] = array( 'enabled' => true );

		// Credit_Request::clear() reads WC()->session; the bootstrap WC() has none.
		$previous = null;
		$previous = set_error_handler(
			static function ( $errno, $errstr, ...$rest ) use ( &$previous ) {
				if ( false !== strpos( $errstr, '$session' ) ) {
					return true;
				}
				return $previous ? call_user_func( $previous, $errno, $errstr, ...$rest ) : false;
			}
		);
	}

	protected function tearDown(): void {
		restore_error_handler();
		$GLOBALS['__test_price_decimals'] = 2;
		unset( $GLOBALS['sd_test_user_lookup'], $GLOBALS['__seo_options'][ Settings::OPTION ] );
	}

	public function test_credit_fee_shrink_on_recalc_resyncs_the_credit_ledger(): void {
		$ledger = new Memory_Ledger();
		$ledger->add_credit( array( 'customer_key' => 'a@b.is', 'user_id' => 5, 'amount' => 8000, 'idem_key' => 'earn:1', 'order_id' => 100 ) );
		$spend = $ledger->consume_for_user( 5, 'a@b.is', 8000, array( 'idem_key' => 'spend:501', 'type' => 'spend', 'order_id' => 501 ) );

		$handler           = new Spend_Handler( $ledger, new stdClass() );
		$pass              = new Credit_Shrink_Test_Pass();
		$pass->listeners[] = array( $handler, 'on_fees_adjusted' );

		// On-hold (BACS) order: 10.000 goods, 8.000 paid with credit and held.
		$order              = new Spend_Test_Order();
		$order->id          = 501;
		$order->customer_id = 5;
		$order->status      = 'on-hold';
		$order->lines       = array( 1 => new GC_Test_Item( 5000 ), 2 => new GC_Test_Item( 5000 ) );
		$order->fees        = array( 20 => new GC_Test_Item( -8000, 1, array( Spend_Handler::FEE_ITEM_META => '1' ) ) );
		$order->meta        = array(
			Spend_Handler::META_APPLIED  => '8000',
			Spend_Handler::META_SPEND_ID => $spend['row']->id,
			Spend_Handler::META_RELEASED => '0',
		);
		$order->pass        = $pass;

		unset( $order->lines[2] ); // Merchant removes an item…
		$order->calculate_totals(); // …and recalculates.

		$this->assertSame( -5000.0, $order->fees[20]->get_total(), 'fee line shrank' );
		$this->assertSame( 0.0, $order->get_total() );
		$this->assertSame( 0, $pass->card_fired, 'credit-only shrink is not a gift card event' );
		$this->assertSame( 1, $pass->credit_fired );
		// inc/Credit/README.md invariant: fee total == the amount the ledger consumes.
		$this->assertSame( 5000.0, (float) $order->meta[ Spend_Handler::META_APPLIED ], 'META_APPLIED follows fee line' );
		$this->assertSame( 3000.0, $ledger->balance( 'a@b.is' ), 'shopper gets the 3.000 not paid by credit back' );
		$this->assertSame( -5000.0, (float) $ledger->find_by_idem( 'spend:501:2' )->amount );

		// Recalculating again: no shrink, no event, no new rows.
		$rows = count( $ledger->rows );
		$order->calculate_totals();
		$this->assertSame( 1, $pass->credit_fired );
		$this->assertCount( $rows, $ledger->rows );
	}
}
