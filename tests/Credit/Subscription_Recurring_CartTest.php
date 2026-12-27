<?php
/**
 * Rewards credit and gift cards on a WooCommerce Subscriptions cart
 * (store-credit ultra audit 2026-12-24 MF-1): they pay the first order only.
 *
 * Subscriptions clones the cart per schedule, sets `recurring_cart_key`, removes
 * the fees and recalculates; the clone's fee lines become the subscription's and
 * every renewal's. It then copies the first order's meta the same way.
 *
 * @package StoreDash\Tests\Credit
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Credit\Engine\Credit_Request;
use StoreDash\Credit\Engine\Spend_Handler;
use StoreDash\GiftCard\Engine\Redemption;
use StoreDash\GiftCard\Engine\Reservation;

require_once __DIR__ . '/Spend_HandlerTest.php'; // Memory_Ledger, GC doubles, stubs.

/** WC_Cart_Fees double. */
class Recurring_Test_Fees {
	public $fees = array();
	public function add_fee( $fee ) {
		$this->fees[] = (object) $fee;
	}
	public function get_fees() {
		return $this->fees;
	}
	public function remove_all_fees() {
		$this->fees = array();
	}
}

/** WC_Cart double: one 10.000 kr/month line. */
class Recurring_Test_Cart {
	public $recurring_cart_key = null;
	public $recurring_carts    = null;
	public $total              = 10000.0;
	public $api;

	public function __construct() {
		$this->api = new Recurring_Test_Fees();
	}
	public function __clone() {
		$this->api = clone $this->api; // Like WC_Cart::__clone().
	}
	public function fees_api() {
		return $this->api;
	}
	public function get_fees() {
		return $this->api->get_fees();
	}
	public function get_total( $context = 'view' ) {
		return $this->total;
	}
	public function get_cart_contents_total() {
		return 10000.0;
	}
	public function get_cart_contents_tax() {
		return 0.0;
	}
	public function get_shipping_total() {
		return 0.0;
	}
	public function get_shipping_tax() {
		return 0.0;
	}
	public function amounts(): array {
		return array_column( $this->api->fees, 'amount' );
	}
	/** WC_Subscriptions_Cart::calculate_subscription_totals(). */
	public function recurring_clone(): Recurring_Test_Cart {
		$clone                     = clone $this;
		$clone->recurring_cart_key = '2027_01_24_monthly';
		$clone->fees_api()->remove_all_fees();
		return $clone;
	}
}

/** Shopper with 5.000 credit applied. */
class Recurring_Test_Spend_Handler extends Spend_Handler {
	public function cart_state( $cart = null, $request = null ): array {
		return array( 'applied' => 5000.0 );
	}
}

/** Shopper with one applied 3.000 card. */
class Recurring_Test_Redemption extends Redemption {
	public function usable_cards( $cart = null ): array {
		return array(
			(object) array(
				'id'         => 7,
				'balance'    => '3000',
				'code_last4' => 'K9QZ',
			),
		);
	}
}

/**
 * @covers \StoreDash\Credit\Engine\Spend_Handler
 * @covers \StoreDash\GiftCard\Engine\Redemption::apply_fees
 */
class Subscription_Recurring_CartTest extends TestCase {

	/** @var Spend_Handler */
	private $handler;

	protected function setUp(): void {
		$GLOBALS['__test_price_decimals'] = 0;
		$GLOBALS['__test_wc_session']     = new class() {
			public function get( $key ) {
				return Credit_Request::SESSION_KEY === $key ? array( 'apply' => true ) : null;
			}
			public function set( $key, $value ) {}
		};
		$this->handler = new Recurring_Test_Spend_Handler( new Memory_Ledger(), new stdClass() );
	}

	protected function tearDown(): void {
		$GLOBALS['__test_price_decimals'] = 2;
		unset( $GLOBALS['__test_wc_session'] );
	}

	public function test_credit_fee_goes_on_the_first_order_but_not_on_the_recurring_cart(): void {
		$main = new Recurring_Test_Cart();
		$this->handler->apply_fee( $main );
		$this->assertSame( array( -5000.0 ), $main->amounts(), 'control: the first order takes the credit' );

		$recurring = $main->recurring_clone();
		$this->handler->apply_fee( $recurring );
		$this->assertSame( array(), $recurring->amounts(), 'renewals are never discounted by credit spent once' );
	}

	public function test_gift_card_fee_goes_on_the_first_order_but_not_on_the_recurring_cart(): void {
		$redemption = new Recurring_Test_Redemption();
		$main       = new Recurring_Test_Cart();
		$redemption->apply_fees( $main );
		$this->assertSame( array( -3000.0 ), $main->amounts(), 'control: the first order takes the card' );

		$recurring = $main->recurring_clone();
		$redemption->apply_fees( $recurring );
		$this->assertSame( array(), $recurring->amounts() );
	}

	public function test_subscription_copy_drops_the_spend_meta_and_keeps_the_rest(): void {
		$hook = null;
		foreach ( $this->handler->hooks() as $entry ) {
			if ( 'wc_subscriptions_object_data' === $entry[1] ) {
				$hook = $entry;
			}
		}
		$this->assertNotNull( $hook, 'copy filter is registered' );
		$this->assertSame( 'filter', $hook[0] );

		$data = array(
			Spend_Handler::META_APPLIED          => '5000',
			Spend_Handler::META_SPEND_ID         => 12,
			Spend_Handler::META_RELEASED         => '0',
			Spend_Handler::META_RELEASED_PARTIAL => '100',
			Reservation::META_APPLIED            => array( array( 'card_id' => 7 ) ),
			'_billing_email'                     => 'a@b.is',
			'_other_plugin'                      => 'x',
		);
		$args = array( $data, new WC_Order(), new WC_Order(), 'subscription' );
		$this->assertSame(
			array(
				'_billing_email' => 'a@b.is',
				'_other_plugin'  => 'x',
			),
			call_user_func_array( $hook[2], array_slice( $args, 0, $hook[4] ) )
		);
	}

	public function test_payment_method_is_still_collected_for_renewals_when_credit_pays_the_first_order(): void {
		$cart        = new Recurring_Test_Cart();
		$cart->total = 0.0;
		$cart->fees_api()->add_fee(
			array(
				'id'     => Spend_Handler::FEE_ID,
				'amount' => -10000.0,
			)
		);

		$this->assertFalse( $this->handler->cart_needs_payment( true, $cart ), 'no subscription: no gateway needed, as before' );

		$cart->recurring_carts = array( '2027_01_24_monthly' => $cart->recurring_clone() );
		$this->assertTrue( $this->handler->cart_needs_payment( true, $cart ), 'Subscriptions asked for a payment method' );
		$this->assertFalse( $this->handler->cart_needs_payment( false, $cart ), 'and its "not needed" is kept too' );
	}
}
