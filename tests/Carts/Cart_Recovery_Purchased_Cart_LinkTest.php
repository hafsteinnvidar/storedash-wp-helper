<?php
/**
 * The recovery e-mail is sent before the shopper buys, so its link is still
 * live after the purchase. Opening it then must not put the purchased items
 * back in the cart, and must not turn the local conversion record back into a
 * cart that is waiting to be recovered.
 *
 * A cart whose order was placed but never paid is a different case: that is
 * the cart the recovery e-mail exists for, and its link must keep working.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Carts\Services\Cart_Recovery;
use StoreDash\Carts\Services\Cart_Test_Redirect;

require_once __DIR__ . '/cart-stubs.php';

if ( ! class_exists( 'Cart_Test_Recovery_Request' ) ) {
	/** WP_REST_Request double for the recovery link. */
	class Cart_Test_Recovery_Request {
		/** @var array<string, string> */
		private $params;

		public function __construct( array $params ) {
			$this->params = $params;
		}
		public function get_param( $key ) {
			return $this->params[ $key ] ?? null;
		}
		public function get_params() {
			return $this->params;
		}
	}
}

/**
 * @covers \StoreDash\Carts\Services\Cart_Recovery::recover_cart_callback
 */
class Cart_Recovery_Purchased_Cart_LinkTest extends TestCase {

	const TOKEN = 'tok_emailed_cart';

	protected function setUp(): void {
		Cart_Test_State::reset();
	}

	/**
	 * Open the recovery link; returns the URL the shopper is redirected to.
	 *
	 * @param array $extra_params Extra query params on the link.
	 */
	private function open_recovery_link( array $extra_params = array() ): string {
		$request = new Cart_Test_Recovery_Request(
			array_merge(
				array(
					'token'      => self::TOKEN,
					'utm_source' => 'storedash',
				),
				$extra_params
			)
		);

		try {
			Cart_Recovery::instance()->recover_cart_callback( $request );
		} catch ( Cart_Test_Redirect $redirect ) {
			return $redirect->getMessage();
		}

		$this->fail( 'The recovery link must always end in a redirect.' );
	}

	/** @return array<string, array{string, Cart_Test_Order}> */
	public function purchased_carts(): array {
		return array(
			'converted, order processing'           => array( 'converted', new Cart_Test_Order( 501, 'processing', '2026-01-01 10:00:00' ) ),
			'converted, order completed'            => array( 'converted', new Cart_Test_Order( 501, 'completed', '2026-01-01 10:00:00' ) ),
			'converted, order refunded'             => array( 'converted', new Cart_Test_Order( 501, 'refunded', '2026-01-01 10:00:00' ) ),
			'converted, order on hold'              => array( 'converted', new Cart_Test_Order( 501, 'on-hold' ) ),
			'converted, order in a custom status'   => array( 'converted', new Cart_Test_Order( 501, 'ready-for-pickup' ) ),
			'converted, paid order later cancelled' => array( 'converted', new Cart_Test_Order( 501, 'cancelled', '2026-01-01 10:00:00' ) ),
			'recovered, order processing'           => array( 'recovered', new Cart_Test_Order( 501, 'processing', '2026-01-01 10:00:00' ) ),
		);
	}

	/**
	 * @dataProvider purchased_carts
	 */
	public function test_link_to_a_purchased_cart_does_not_refill_it_or_reopen_its_record( string $status, Cart_Test_Order $order ): void {
		global $wpdb;
		$row = $wpdb->seed(
			self::TOKEN,
			array(
				'recovery_status'    => $status,
				'converted_order_id' => 501,
			)
		);
		Cart_Test_State::$orders[501] = $order;

		$redirect = $this->open_recovery_link();

		$cart = Cart_Test_State::$wc->cart;
		$this->assertSame(
			array(
				'items_readded'   => 0,
				'cart_emptied'    => 0,
				'recovery_status' => $status,
			),
			array(
				'items_readded'   => count( $cart->added ),
				'cart_emptied'    => $cart->emptied,
				'recovery_status' => $row->recovery_status,
			)
		);
		$this->assertNull( Cart_Test_State::$wc->session->get( 'woodash_cart_token' ), 'The session must not adopt a finished token.' );
		$this->assertNull( Cart_Test_State::$wc->session->get( 'woodash_pending_recovery' ) );
		$this->assertSame( array(), Cart_Test_State::$notices, 'Nothing failed, so no error notice.' );
		$this->assertSame( 'https://shop.test/cart/?utm_source=storedash', $redirect, 'The link still lands on the store, with its tracking params.' );
	}

	/** @return array<string, array{Cart_Test_Order|null}> */
	public function orders_that_were_never_paid(): array {
		return array(
			'cancelled'                  => array( new Cart_Test_Order( 501, 'cancelled' ) ),
			'failed'                     => array( new Cart_Test_Order( 501, 'failed' ) ),
			'pending payment'            => array( new Cart_Test_Order( 501, 'pending' ) ),
			'checkout draft'             => array( new Cart_Test_Order( 501, 'checkout-draft' ) ),
			'trashed without being paid' => array( new Cart_Test_Order( 501, 'trash' ) ),
			'deleted since'              => array( null ),
		);
	}

	/**
	 * The local row is marked 'converted' when the order is created, before
	 * payment. If that order was never paid the shopper has not bought the
	 * cart, Storedash has it as abandoned, and this link is how it is recovered.
	 *
	 * @dataProvider orders_that_were_never_paid
	 */
	public function test_link_to_a_cart_whose_order_was_never_paid_still_restores_it( ?Cart_Test_Order $order ): void {
		global $wpdb;
		$row = $wpdb->seed(
			self::TOKEN,
			array(
				'recovery_status'    => 'converted',
				'converted_order_id' => 501,
			)
		);
		if ( $order ) {
			Cart_Test_State::$orders[501] = $order;
		}

		$redirect = $this->open_recovery_link();

		$cart = Cart_Test_State::$wc->cart;
		$this->assertCount( 1, $cart->added );
		$this->assertSame( 42, $cart->added[0]['product_id'] );
		$this->assertSame( 'pending', $row->recovery_status );
		$this->assertSame( self::TOKEN, Cart_Test_State::$wc->session->get( 'woodash_cart_token' ) );
		$this->assertTrue( Cart_Test_State::$wc->session->get( 'woodash_pending_recovery' ) );
		$this->assertSame( 'https://shop.test/cart/?utm_source=storedash', $redirect );
	}

	public function test_link_to_an_abandoned_cart_still_restores_it(): void {
		global $wpdb;
		$row = $wpdb->seed( self::TOKEN, array( 'recovery_status' => 'abandoned' ) );

		$redirect = $this->open_recovery_link( array( 'coupon' => 'COMEBACK10' ) );

		$cart = Cart_Test_State::$wc->cart;
		$this->assertCount( 1, $cart->added );
		$this->assertSame( 'pending', $row->recovery_status );
		$this->assertTrue( Cart_Test_State::$wc->session->get( 'woodash_pending_recovery' ) );
		$this->assertSame( array(), Cart_Test_State::$notices );
		$this->assertSame( 'https://shop.test/cart/?utm_source=storedash&coupon=COMEBACK10', $redirect );
	}

	public function test_link_with_an_unknown_token_shows_the_could_not_restore_notice(): void {
		$redirect = $this->open_recovery_link();

		$this->assertCount( 1, Cart_Test_State::$notices );
		$this->assertSame( 'error', Cart_Test_State::$notices[0]['type'] );
		$this->assertSame( array(), Cart_Test_State::$wc->cart->added );
		$this->assertSame( 'https://shop.test/cart/?utm_source=storedash', $redirect );
	}
}
