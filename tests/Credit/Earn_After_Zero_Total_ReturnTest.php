<?php
/**
 * CI-11 (store-credit ultra audit 2026-12-24): an order paid in full with a
 * gift card or credit has total 0, so its refunds are 0-amount. Items returned
 * BEFORE the earn must not earn, and items returned after it must take back
 * their whole part of what was earned.
 *
 * Real Earn_Handler / Refund_Handler / Ledger logic on the in-memory ledger.
 *
 * @package StoreDash\Tests\Credit
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Credit\Engine\Earn_Handler;
use StoreDash\Credit\Engine\Refund_Handler;
use StoreDash\Credit\Settings;

require_once __DIR__ . '/credit-engine-stubs.php';
require_once __DIR__ . '/../GiftCard/order-doubles.php'; // WC_Order_Refund, GC_Test_Item.

/** Product line that also knows its subtotal and quantity. */
class Zero_Total_Test_Line extends Credit_Test_Line {
	public function get_subtotal() {
		return $this->line_total;
	}
	public function get_quantity() {
		return 1;
	}
}

/** Order double with item lookup. */
class Zero_Total_Test_Order extends Credit_Test_Order {
	public function get_item( $item_id ) {
		return $this->lines[ $item_id ] ?? false;
	}
}

/**
 * @covers \StoreDash\Credit\Engine\Earn_Handler::calculate
 * @covers \StoreDash\Credit\Engine\Refund_Handler
 */
class Earn_After_Zero_Total_ReturnTest extends TestCase {

	const KEY = 'shopper@example.com';

	/** @var Memory_Ledger */
	private $ledger;
	/** @var Refund_Handler */
	private $refunds;

	protected function setUp(): void {
		$GLOBALS['__test_price_decimals']                        = 0;
		$GLOBALS['__seo_options'][ Settings::OPTION ]            = array(
			'enabled'        => true,
			'earn_on_status' => 'completed',
		);
		$GLOBALS['__seo_options'][ Settings::ENABLED_AT_OPTION ] = '2026-10-01 00:00:00';
		$GLOBALS['sd_test_user_lookup']                          = static function ( $field, $value ) {
			return (object) array(
				'ID'         => (int) $value,
				'user_email' => self::KEY,
				'roles'      => array( 'customer' ),
			);
		};
		$this->ledger  = new Memory_Ledger();
		$this->refunds = new Refund_Handler( $this->ledger );
	}

	protected function tearDown(): void {
		$GLOBALS['__test_price_decimals'] = 2;
		unset(
			$GLOBALS['__seo_options'][ Settings::OPTION ],
			$GLOBALS['__seo_options'][ Settings::ENABLED_AT_OPTION ],
			$GLOBALS['sd_test_user_lookup']
		);
	}

	/** Three lines of 1000, paid in full with a gift card. */
	private function order(): Zero_Total_Test_Order {
		$order              = new Zero_Total_Test_Order();
		$order->id          = 700;
		$order->customer_id = 9;
		$order->status      = 'completed';
		$order->total       = 0.0;
		foreach ( array( 1, 2, 3 ) as $id ) {
			$order->lines[ $id ] = new Zero_Total_Test_Line( 1000, 0.0, new WC_Product( 7 ) );
		}
		return $order;
	}

	private function return_item( Zero_Total_Test_Order $order, int $refund_id, int $item_id ): void {
		$refund               = new WC_Order_Refund( $refund_id, 0.0, array( 1 => new GC_Test_Item( 0, -1, array( '_refunded_item_id' => $item_id ) ) ) );
		$order->refund_list[] = $refund;
		$this->refunds->on_refund( $order, $refund );
	}

	private function earn( Zero_Total_Test_Order $order, string $kind = 'percent', float $value = 10 ) {
		$rules = new Credit_Test_Rules(
			array(
				array(
					'supabase_id' => 'r1',
					'name'        => 'Rule',
					'enabled'     => true,
					'priority'    => 0,
					'kind'        => $kind,
					'value'       => $value,
					'conditions'  => array(),
				),
			)
		);
		return ( new Earn_Handler( $this->ledger, $rules, new Credit_Test_Eligibility() ) )->maybe_earn( $order, Settings::get() );
	}

	/** @return array[] */
	public function rules(): array {
		return array(
			'percent' => array( 'percent', 10 ),
			'fixed'   => array( 'fixed', 300 ),
		);
	}

	/** @dataProvider rules */
	public function test_returned_items_do_not_earn_and_later_returns_take_back_the_rest( string $kind, float $value ): void {
		$order = $this->order();
		$this->return_item( $order, 801, 1 );

		$this->assertEquals( 200.0, (float) $this->earn( $order, $kind, $value )['row']->amount );
		$this->assertEqualsWithDelta( 1 / 3, (float) $order->get_meta( Earn_Handler::META_EARNED_RETURNED_SHARE ), 1e-7, 'kept as a fraction at 0 price decimals' );

		$this->return_item( $order, 802, 2 );
		$this->assertSame( 100.0, $this->ledger->balance_for_user( 9 ) );
		$this->return_item( $order, 803, 3 );
		$this->assertSame( 0.0, $this->ledger->balance_for_user( 9 ) );
	}

	/** @dataProvider rules */
	public function test_nothing_earned_when_everything_was_returned( string $kind, float $value ): void {
		$order = $this->order();
		foreach ( array( 1, 2, 3 ) as $item_id ) {
			$this->return_item( $order, 800 + $item_id, $item_id );
		}

		$this->assertNull( $this->earn( $order, $kind, $value ) );
	}

	public function test_no_return_earns_in_full_and_stores_no_share(): void {
		$order = $this->order();

		$this->assertEquals( 300.0, (float) $this->earn( $order )['row']->amount );
		$this->assertSame( '', $order->get_meta( Earn_Handler::META_EARNED_RETURNED_SHARE ) );
	}

	public function test_cancel_and_reopen_earns_only_for_the_items_kept(): void {
		$order = $this->order();
		$this->earn( $order );
		$this->return_item( $order, 801, 1 );
		$order->status = 'cancelled';
		$this->refunds->on_cancelled( $order );
		$this->assertSame( 0.0, $this->ledger->balance_for_user( 9 ) );

		$order->status = 'completed';
		$this->assertEquals( 200.0, (float) $this->earn( $order )['row']->amount );

		$order->status = 'cancelled';
		$this->refunds->on_cancelled( $order );
		$this->assertSame( '', $order->get_meta( Earn_Handler::META_EARNED_RETURNED_SHARE ), 'cleared with the other earn meta' );
	}
}
