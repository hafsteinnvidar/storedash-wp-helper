<?php
/**
 * MF-7 (store-credit ultra audit 2026-12-02): on a fully credit-paid order
 * (total 0), WooCommerce marks any 0-amount refund as a full refund — also
 * one returning 1 of 3 items — and sets Refunded before
 * `woocommerce_order_refunded`. Only the returned items' share of the spent
 * credit may come back, per refund; the Refunded status alone (manual flip,
 * no item refunds) still returns what is held.
 *
 * Follows the WooCommerce core order: refund saved → update_status('refunded')
 * (fires on_status_changed via Spend_Test_Order) → woocommerce_order_refunded.
 *
 * @package StoreDash\Tests\Credit
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Credit\Engine\Earn_Handler;
use StoreDash\Credit\Engine\Refund_Handler;
use StoreDash\Credit\Engine\Spend_Handler;
use StoreDash\Credit\Settings;

require_once __DIR__ . '/Spend_HandlerTest.php'; // Memory_Ledger, Spend_Test_Order, GC doubles, stubs.

/**
 * @covers \StoreDash\Credit\Engine\Refund_Handler
 * @covers \StoreDash\Credit\Engine\Spend_Handler
 * @covers \StoreDash\Credit\Ledger::release_order
 */
class Zero_Total_Item_ReturnTest extends TestCase {

	const KEY = 'shopper@example.com';

	/** @var Memory_Ledger */
	private $ledger;
	/** @var Spend_Handler */
	private $handler;
	/** @var Refund_Handler */
	private $refunds;

	protected function setUp(): void {
		$GLOBALS['__test_price_decimals'] = 0;
		$GLOBALS['sd_test_user_lookup']   = static function ( $field, $user_id ) {
			$user             = new stdClass();
			$user->ID         = (int) $user_id;
			$user->user_email = self::KEY;
			return $user;
		};
		$GLOBALS['__seo_options'][ Settings::OPTION ] = array( 'enabled' => true );

		$this->ledger  = new Memory_Ledger();
		$this->handler = new Spend_Handler( $this->ledger, new stdClass() );
		$this->refunds = new Refund_Handler( $this->ledger, $this->handler );
	}

	protected function tearDown(): void {
		$GLOBALS['__test_price_decimals'] = 2;
		unset( $GLOBALS['sd_test_user_lookup'], $GLOBALS['__seo_options'][ Settings::OPTION ] );
	}

	/**
	 * Fully credit-paid order of the given lines (item id => [subtotal, qty]), spent.
	 */
	private function paid_order( int $id, array $lines, float $credit = 0.0 ): Spend_Test_Order {
		$goods = 0.0;
		$items = array();
		foreach ( $lines as $item_id => $line ) {
			$items[ $item_id ] = new GC_Test_Item( $line[0], $line[1] );
			$goods            += $line[0];
		}
		$this->ledger->add_credit(
			array(
				'customer_key' => self::KEY,
				'user_id'      => 5,
				'idem_key'     => 'earn:seed' . $id,
				'amount'       => $credit > 0 ? $credit : $goods,
			)
		);

		$order              = new Spend_Test_Order();
		$order->id          = $id;
		$order->customer_id = 5;
		$order->status      = 'processing';
		$order->lines       = $items;
		$order->fees        = array( 99 => new GC_Test_Item( -$goods, 1, array( Spend_Handler::FEE_ITEM_META => '1' ) ) );
		$order->total       = 0.0;
		$order->handler     = $this->handler;

		$this->handler->on_classic_order_processed( $id, array(), $order );
		return $order;
	}

	/** wc_create_refund( amount 0, line_items ): returned item id => qty. */
	private function return_items( Spend_Test_Order $order, int $refund_id, array $returned ): WC_Order_Refund {
		$items = array();
		foreach ( $returned as $item_id => $qty ) {
			$items[ 1000 + $item_id ] = new GC_Test_Item( 0, -$qty, array( '_refunded_item_id' => $item_id ) );
		}
		$refund = new WC_Order_Refund( $refund_id, 0.0, $items );
		array_unshift( $order->refunds, $refund );
		$transition = 'refunded' !== $order->get_status();
		$order->update_status( 'refunded' ); // No-op once already refunded (no transition).
		if ( $transition ) {
			$this->refunds->on_status_refunded( $order ); // woocommerce_order_status_refunded.
		}
		$this->refunds->on_refund( $order, $refund );
		return $refund;
	}

	/** Credit earned on the order (earn_on_credit_paid_part on): earn row + order meta. */
	private function earned( Spend_Test_Order $order, float $amount ): object {
		$this->ledger->add_credit(
			array(
				'customer_key' => self::KEY,
				'user_id'      => 5,
				'order_id'     => $order->get_id(),
				'idem_key'     => 'earn:' . $order->get_id(),
				'type'         => 'earn',
				'amount'       => $amount,
			)
		);
		$row = $this->ledger->find_by_idem( 'earn:' . $order->get_id() );
		$order->update_meta_data( Earn_Handler::META_EARNED, (string) $amount );
		$order->update_meta_data( Earn_Handler::META_EARNED_ID, (string) $row->id );
		return $row;
	}

	private function three_items(): Spend_Test_Order {
		return $this->paid_order(
			90,
			array(
				1 => array( 1000, 1 ),
				2 => array( 1000, 1 ),
				3 => array( 1000, 1 ),
			)
		);
	}

	public function test_partial_item_return_on_zero_total_order_releases_only_that_share(): void {
		$order = $this->three_items();
		$this->assertSame( 0.0, $order->get_total() );
		$this->assertSame( 0.0, $this->ledger->balance_for_user( 5 ), 'credit spent' );

		$this->return_items( $order, 900, array( 1 => 1 ) );

		// Customer kept 2 of 3 items: only one item's share comes back.
		$this->assertSame( 1000.0, $this->ledger->balance_for_user( 5 ) );
		$this->assertSame( '0', $order->get_meta( Spend_Handler::META_RELEASED ), 'spend still partly held' );
		$this->assertSame( '1000', $order->get_meta( Spend_Handler::META_RELEASED_PARTIAL ) );
		$this->assertNotNull( $this->ledger->find_by_idem( 'release_refund:900' ) );
	}

	public function test_second_and_third_returns_release_the_rest_once(): void {
		$order = $this->three_items();

		$this->return_items( $order, 900, array( 1 => 1 ) );
		$this->return_items( $order, 901, array( 2 => 1 ) ); // Status already refunded: no transition.
		$this->assertSame( 2000.0, $this->ledger->balance_for_user( 5 ) );

		$this->return_items( $order, 902, array( 3 => 1 ) );
		$this->assertSame( 3000.0, $this->ledger->balance_for_user( 5 ) );
		$this->assertSame( '1', $order->get_meta( Spend_Handler::META_RELEASED ), 'all back → spend released' );

		$order->update_status( 'cancelled' );
		$this->assertSame( 3000.0, $this->ledger->balance_for_user( 5 ), 'nothing returned twice' );
	}

	public function test_replayed_refund_hook_releases_once(): void {
		$order  = $this->three_items();
		$refund = $this->return_items( $order, 900, array( 1 => 1 ) );

		$this->refunds->on_refund( $order, $refund );
		$this->refunds->on_refund( $order, $refund );

		$this->assertSame( 1000.0, $this->ledger->balance_for_user( 5 ) );
		$this->assertCount( 1, array_filter( $order->notes, static function ( $n ) {
			return false !== strpos( (string) $n, 'returned items' );
		} ) );
	}

	public function test_cancel_after_a_partial_return_releases_only_what_is_still_held(): void {
		$order = $this->three_items();
		$this->return_items( $order, 900, array( 1 => 1 ) );

		$order->update_status( 'cancelled' );

		$this->assertSame( 3000.0, $this->ledger->balance_for_user( 5 ), '1000 via the return + 2000 via the cancel' );
		$release = $this->ledger->find_by_idem( 'release:90' );
		$this->assertEquals( 2000.0, (float) $release->amount );
	}

	public function test_manual_refunded_flip_without_item_refunds_releases_everything(): void {
		$order = $this->three_items();

		$order->update_status( 'refunded' );

		$this->assertSame( 3000.0, $this->ledger->balance_for_user( 5 ) );
		$this->assertSame( '1', $order->get_meta( Spend_Handler::META_RELEASED ) );
	}

	public function test_return_of_all_items_in_one_refund_releases_everything(): void {
		$order = $this->three_items();

		$this->return_items( $order, 900, array( 1 => 1, 2 => 1, 3 => 1 ) );

		$this->assertSame( 3000.0, $this->ledger->balance_for_user( 5 ) );
		$this->assertSame( '1', $order->get_meta( Spend_Handler::META_RELEASED ) );
	}

	public function test_setting_off_returns_nothing(): void {
		$GLOBALS['__seo_options'][ Settings::OPTION ]['refund_credit_as_credit'] = false;
		$order = $this->three_items();

		$this->return_items( $order, 900, array( 1 => 1 ) );

		$this->assertSame( 0.0, $this->ledger->balance_for_user( 5 ) );
	}

	public function test_share_is_weighted_by_line_subtotal_and_quantity(): void {
		$order = $this->paid_order(
			91,
			array(
				1 => array( 1000, 1 ),
				2 => array( 4000, 2 ), // 2000 each.
			)
		);

		$this->return_items( $order, 910, array( 2 => 1 ) );

		$this->assertSame( 2000.0, $this->ledger->balance_for_user( 5 ), '2000 of 5000 returned' );
		$this->assertEqualsWithDelta( 0.4, Refund_Handler::item_share( $order, $order->refunds[0] ), 0.0001 );
	}

	public function test_ci5_manual_refunded_flip_reverses_the_earned_credit(): void {
		$order = $this->three_items();
		$earn  = $this->earned( $order, 300 );

		$order->update_status( 'refunded' );
		$this->refunds->on_status_refunded( $order );

		$this->assertEquals( -300.0, (float) $this->ledger->find_by_idem( 'reverse_refunded:90' )->amount );
		$this->assertEquals( 0.0, (float) $this->ledger->find_by_idem( $earn->idem_key )->remaining );
		$this->assertSame( 3000.0, $this->ledger->balance_for_user( 5 ), 'spent credit back, earned credit gone' );

		$this->refunds->on_status_refunded( $order );
		$this->assertSame( 3000.0, $this->ledger->balance_for_user( 5 ), 'replay: once' );
	}

	public function test_ci5_item_return_reverses_only_the_returned_share_of_the_earn(): void {
		$order = $this->three_items();
		$this->earned( $order, 300 );

		$this->return_items( $order, 900, array( 1 => 1 ) );

		$this->assertNull( $this->ledger->find_by_idem( 'reverse_refunded:90' ), 'status flip with item refunds: no full reversal' );
		$this->assertEquals( -100.0, (float) $this->ledger->find_by_idem( 'reverse:900' )->amount );
		$this->assertSame( 1200.0, $this->ledger->balance_for_user( 5 ), '1000 spend back + 200 earn kept' );
	}

	public function test_ci5_earn_reversal_runs_with_refund_credit_as_credit_off(): void {
		$GLOBALS['__seo_options'][ Settings::OPTION ]['refund_credit_as_credit'] = false;
		$order = $this->three_items();
		$this->earned( $order, 300 );

		$this->return_items( $order, 900, array( 1 => 1 ) );

		$this->assertEquals( -100.0, (float) $this->ledger->find_by_idem( 'reverse:900' )->amount );
		$this->assertSame( 200.0, $this->ledger->balance_for_user( 5 ) );
	}

	public function test_ci12_reopen_after_an_item_return_spends_only_the_kept_items(): void {
		$order = $this->three_items();
		$this->return_items( $order, 900, array( 1 => 1 ) );
		$order->update_status( 'cancelled' );
		$this->assertSame( 3000.0, $this->ledger->balance_for_user( 5 ) );

		$order->update_status( 'processing' );
		$this->assertSame( 1000.0, $this->ledger->balance_for_user( 5 ), 'kept 2 items: 2000 taken, not 3000' );

		$order->update_status( 'cancelled' );
		$this->assertSame( 3000.0, $this->ledger->balance_for_user( 5 ) );
	}

	public function test_fee_shrink_resync_skips_after_an_item_return(): void {
		$order = $this->three_items();
		$this->return_items( $order, 900, array( 1 => 1 ) );
		$order->fees[99]->set_total( -2000 );
		$before = count( $this->ledger->rows );

		$this->handler->on_fees_adjusted( $order );

		$this->assertCount( $before, $this->ledger->rows, 'no release + re-spend against the old spend' );
	}

	// --- CI-23: rounding remainder -----------------------------------------

	public function test_ci23_items_returned_one_by_one_give_back_exactly_what_was_spent(): void {
		foreach ( array( 'three lines' => array(), 'plus a free line the customer keeps' => array( 4 => array( 0, 1 ) ) ) as $why => $extra ) {
			$this->setUp();
			$order = $this->coupon_order( 92, $extra );

			$this->return_items( $order, 920, array( 1 => 1 ) );
			$this->return_items( $order, 921, array( 2 => 1 ) );
			$this->assertSame( '0', $order->get_meta( Spend_Handler::META_RELEASED ), $why );
			$this->return_items( $order, 922, array( 3 => 1 ) );

			$this->assertSame( 2500.0, $this->ledger->balance_for_user( 5 ), $why );
			$this->assertSame( '1', $order->get_meta( Spend_Handler::META_RELEASED ), $why );
			$caps = array();
			foreach ( array( 920, 921, 922 ) as $id ) {
				$caps[] = json_decode( $this->ledger->find_by_idem( 'release_refund:' . $id )->meta, true )['cap'];
			}
			$this->assertEquals( array( 833, 834, 833 ), $caps, $why );
		}
	}

	public function test_ci23_returns_made_while_the_setting_was_off_stay_withheld(): void {
		$order = $this->three_items();
		$GLOBALS['__seo_options'][ Settings::OPTION ]['refund_credit_as_credit'] = false;
		$this->return_items( $order, 900, array( 1 => 1 ) );
		$this->return_items( $order, 901, array( 2 => 1 ) );
		$GLOBALS['__seo_options'][ Settings::OPTION ]['refund_credit_as_credit'] = true;

		$this->return_items( $order, 902, array( 3 => 1 ) );

		$this->assertSame( 1000.0, $this->ledger->balance_for_user( 5 ) );
	}

	/** Three lines of 1000, 2,500 after a coupon, all paid with credit. */
	private function coupon_order( int $id, array $extra ): Spend_Test_Order {
		$this->ledger->add_credit(
			array(
				'customer_key' => self::KEY,
				'user_id'      => 5,
				'idem_key'     => 'earn:seed' . $id,
				'amount'       => 2500,
			)
		);
		$order              = new Spend_Test_Order();
		$order->id          = $id;
		$order->customer_id = 5;
		$order->status      = 'processing';
		$order->total       = 0.0;
		$order->handler     = $this->handler;
		$order->fees        = array( 99 => new GC_Test_Item( -2500, 1, array( Spend_Handler::FEE_ITEM_META => '1' ) ) );
		foreach ( array( 1 => array( 1000, 1 ), 2 => array( 1000, 1 ), 3 => array( 1000, 1 ) ) + $extra as $item_id => $line ) {
			$order->lines[ $item_id ] = new GC_Test_Item( $line[0], $line[1] );
		}
		$this->handler->on_classic_order_processed( $id, array(), $order );
		return $order;
	}
}
