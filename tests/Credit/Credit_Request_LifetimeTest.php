<?php
/**
 * MF-1 (store-credit ultra audit 2026-12-02): the shopper's "use my credit"
 * choice must survive until the cart is emptied, not be wiped when the order
 * is placed. The order-processed hooks fire BEFORE payment, so clearing there
 * made the retry after a declined card skip the credit (and charge more than
 * the page showed) while the first order kept holding it.
 *
 * Real Spend_Handler / Ledger logic; WC()->session is the bootstrap seam.
 *
 * @package StoreDash\Tests\Credit
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Credit\Engine\Credit_Request;
use StoreDash\Credit\Engine\Spend_Handler;
use StoreDash\Credit\Settings;

require_once __DIR__ . '/Spend_HandlerTest.php'; // Memory_Ledger, Spend_Test_Order, GC doubles, stubs.

/** WC_Session double. */
class Credit_Test_Session {
	public $data = array();
	public function get( $key ) {
		return $this->data[ $key ] ?? null;
	}
	public function set( $key, $value ) {
		$this->data[ $key ] = $value;
	}
}

/**
 * @covers \StoreDash\Credit\Engine\Spend_Handler
 * @covers \StoreDash\Credit\Engine\Credit_Request
 */
class Credit_Request_LifetimeTest extends TestCase {

	const KEY = 'shopper@example.com';

	/** @var Memory_Ledger */
	private $ledger;
	/** @var Spend_Handler */
	private $handler;

	protected function setUp(): void {
		$GLOBALS['__test_price_decimals'] = 0;
		$GLOBALS['__test_wc_session']     = new Credit_Test_Session();
		$GLOBALS['sd_test_user_lookup']   = static function ( $field, $user_id ) {
			$user             = new stdClass();
			$user->ID         = (int) $user_id;
			$user->user_email = self::KEY;
			return $user;
		};
		$GLOBALS['__seo_options'][ Settings::OPTION ] = array( 'enabled' => true );

		$this->ledger  = new Memory_Ledger();
		$this->handler = new Spend_Handler( $this->ledger, new stdClass() );
		$this->ledger->add_credit(
			array(
				'customer_key' => self::KEY,
				'user_id'      => 5,
				'idem_key'     => 'earn:1',
				'amount'       => 1000,
			)
		);
	}

	protected function tearDown(): void {
		$GLOBALS['__test_price_decimals'] = 2;
		unset( $GLOBALS['__test_wc_session'], $GLOBALS['sd_test_user_lookup'], $GLOBALS['__seo_options'][ Settings::OPTION ] );
	}

	private function order( int $id ): Spend_Test_Order {
		$order              = new Spend_Test_Order();
		$order->id          = $id;
		$order->customer_id = 5;
		$order->status      = 'pending';
		$order->lines       = array( 1 => new GC_Test_Item( 10000 ) );
		$order->fees        = array( 20 => new GC_Test_Item( -1000, 1, array( Spend_Handler::FEE_ITEM_META => '1' ) ) );
		$order->total       = 9000;
		$order->handler     = $this->handler;
		return $order;
	}

	public function test_declined_payment_keeps_shopper_credit_choice_in_session(): void {
		Credit_Request::set( true, null ); // Shopper ticked "use my credit".
		$this->assertTrue( Credit_Request::get()['apply'], 'session seam works' );

		// WC_Checkout: woocommerce_checkout_order_processed fires BEFORE process_order_payment.
		$order = $this->order( 77 );
		$this->handler->on_classic_order_processed( 77, array(), $order );
		$this->assertSame( 0.0, $this->ledger->balance_for_user( 5 ), 'credit reserved' );

		// Gateway declines the card → failed → credit released.
		$order->update_status( 'failed' );
		$this->assertSame( 1000.0, $this->ledger->balance_for_user( 5 ), 'credit released' );

		// The page still shows the credit applied; the retry must still apply it.
		$this->assertTrue( Credit_Request::get()['apply'], 'credit choice must survive a declined payment (no payment taken yet)' );

		// Retry (WC does not resume: new order with the fee again) spends it once.
		$this->handler->on_classic_order_processed( 78, array(), $this->order( 78 ) );
		$this->assertSame( 0.0, $this->ledger->balance_for_user( 5 ) );
	}

	public function test_store_api_reserve_leaves_the_session_request_alone(): void {
		Credit_Request::set( true, '500' );

		$this->handler->on_store_api_order_processed( $this->order( 79 ) );

		$this->assertSame(
			array(
				'apply'  => true,
				'amount' => '500',
			),
			Credit_Request::get()
		);
	}

	public function test_cart_emptied_clears_the_request(): void {
		$hook = null;
		foreach ( $this->handler->hooks() as $entry ) {
			if ( 'woocommerce_cart_emptied' === $entry[1] ) {
				$hook = $entry;
			}
		}
		$this->assertNotNull( $hook, 'woocommerce_cart_emptied is hooked' );
		$this->assertSame( 'action', $hook[0] );
		$this->assertSame( 0, $hook[4], 'WC passes $clear_persistent_cart; clear() takes nothing' );

		Credit_Request::set( true, null );
		call_user_func( $hook[2] );

		$this->assertFalse( Credit_Request::get()['apply'] );
		$this->assertNull( $GLOBALS['__test_wc_session']->get( Credit_Request::SESSION_KEY ) );
	}

	public function test_order_processed_hooks_no_longer_clear(): void {
		foreach ( $this->handler->hooks() as $entry ) {
			if ( in_array( $entry[1], array( 'woocommerce_checkout_order_processed', 'woocommerce_store_api_checkout_order_processed', 'woocommerce_payment_complete' ), true ) ) {
				$this->assertNotSame( array( Credit_Request::class, 'clear' ), $entry[2] );
			}
		}
		$this->assertSame( 11, count( $this->handler->hooks() ), 'every earlier hook is still registered' );
	}
}
