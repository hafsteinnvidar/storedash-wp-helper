<?php
/**
 * On a WordPress-rendered checkout the cart token was released only by the
 * payment-complete and thank-you hooks. A payment confirmed by the gateway's
 * server callback runs outside the shopper's session, and a shopper who never
 * lands on the classic thank-you page never fires the other one — so the
 * purchased cart's token stayed in the session (and in user meta), and every
 * later cart of that shopper was filed under the finished conversion record:
 * never saved locally, never abandoned, never recoverable.
 *
 * WooCommerce empties the cart once the order has gone through. That is the
 * moment the token is released — but only for a cart that was really bought.
 * The local row turns 'converted' when the order is created, before payment,
 * and a shopper whose payment failed must stay on the token.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/cart-stubs.php';

/**
 * @covers \StoreDash\Carts\Services\Cart_Tracking::maybe_unset_cart_token_for_storefront
 */
class Cart_Tracking_Purchased_Cart_Token_ReleaseTest extends TestCase {

	const TOKEN    = 'tok_ordered_cart';
	const ORDER_ID = 501;

	/** @var Cart_Test_Tracking */
	private $tracking;

	protected function setUp(): void {
		Cart_Test_State::reset();
		unset( $_SERVER['HTTP_X_STOREDASH_STOREFRONT'] );
		// No send throttling: these tests are about which token a cart syncs under.
		Cart_Test_State::$options['storedash_cart_sync_window'] = 0;
		$this->tracking = new Cart_Test_Tracking();
	}

	protected function tearDown(): void {
		unset( $_SERVER['HTTP_X_STOREDASH_STOREFRONT'] );
	}

	/** A cart row whose order exists in the given state. */
	private function ordered_cart( string $recovery_status, string $order_status, ?string $date_paid = null ) {
		global $wpdb;
		Cart_Test_State::$orders[ self::ORDER_ID ] = new Cart_Test_Order( self::ORDER_ID, $order_status, $date_paid );

		return $wpdb->seed(
			self::TOKEN,
			array(
				'recovery_status'    => $recovery_status,
				'converted_order_id' => self::ORDER_ID,
			)
		);
	}

	private function session_holds_token(): void {
		Cart_Test_State::$wc->session->set( 'woodash_cart_token', self::TOKEN );
		Cart_Test_State::$wc->session->set( 'woodash_pending_recovery', true );
	}

	/** WooCommerce emptied the cart: woocommerce_cart_emptied fires. */
	private function woocommerce_empties_the_cart(): void {
		Cart_Test_State::$wc->cart->empty_cart();
		$this->tracking->maybe_unset_cart_token_for_storefront();
	}

	/** @return array<string, array{string, string, string|null}> */
	public function purchased_orders(): array {
		return array(
			'paid, processing'                => array( 'converted', 'processing', '2026-01-01 12:00:00' ),
			'paid, completed'                 => array( 'converted', 'completed', '2026-01-01 12:00:00' ),
			'recovered cart, paid'            => array( 'recovered', 'processing', '2026-01-01 12:00:00' ),
			'cash on delivery (not paid yet)' => array( 'converted', 'processing', null ),
			'bank transfer on hold'           => array( 'converted', 'on-hold', null ),
		);
	}

	/**
	 * @dataProvider purchased_orders
	 */
	public function test_guest_token_of_a_purchased_cart_is_released_when_woocommerce_empties_the_cart( string $recovery_status, string $order_status, ?string $date_paid ): void {
		global $wpdb;
		$row = $this->ordered_cart( $recovery_status, $order_status, $date_paid );
		$this->session_holds_token();

		$this->woocommerce_empties_the_cart();

		$this->assertNull( Cart_Test_State::$wc->session->get( 'woodash_cart_token' ), 'A purchased cart\'s token must not be reused for the next cart.' );
		$this->assertNull( Cart_Test_State::$wc->session->get( 'woodash_pending_recovery' ) );
		$this->assertSame( array(), $wpdb->writes, 'The conversion record stays untouched.' );
		$this->assertSame( $recovery_status, $row->recovery_status );
		$this->assertSame( array(), $this->tracking->webhooks, 'Releasing a token sends nothing.' );
	}

	public function test_logged_in_shoppers_token_is_released_from_user_meta_too(): void {
		$this->ordered_cart( 'converted', 'processing', '2026-01-01 12:00:00' );

		// A logged-in shopper's token lives in user meta; this session has no copy.
		Cart_Test_State::$user_id      = 7;
		Cart_Test_State::$user_meta[7] = array(
			'_woodash_cart_token'       => self::TOKEN,
			'_woodash_pending_recovery' => true,
		);

		$this->woocommerce_empties_the_cart();

		$this->assertArrayNotHasKey( '_woodash_cart_token', Cart_Test_State::$user_meta[7] );
		$this->assertArrayNotHasKey( '_woodash_pending_recovery', Cart_Test_State::$user_meta[7] );
	}

	public function test_next_cart_after_the_purchase_is_tracked_under_its_own_token(): void {
		global $wpdb;
		$this->ordered_cart( 'converted', 'processing', '2026-01-01 12:00:00' );
		$this->session_holds_token();
		$this->woocommerce_empties_the_cart();

		// Same shopper, same session: a new cart reaches checkout.
		Cart_Test_State::$wc->cart->cart_contents = array( 'k1' => Cart_Test_State::cart_line( 77, 1 ) );
		$this->tracking->sync_cart();

		$this->assertCount( 1, $this->tracking->webhooks );
		$new_token = $this->tracking->webhooks[0]['cart']['cart_token'];
		$this->assertNotSame( self::TOKEN, $new_token );
		$this->assertSame( 'none', $wpdb->rows[ $new_token ]->recovery_status, 'The new cart has its own row, so it can be abandoned and recovered.' );
		$this->assertSame( 'converted', $wpdb->rows[ self::TOKEN ]->recovery_status );
	}

	/** @return array<string, array{string}> */
	public function unpaid_order_statuses(): array {
		return array(
			'pending'        => array( 'pending' ),
			'failed'         => array( 'failed' ),
			'cancelled'      => array( 'cancelled' ),
			'checkout-draft' => array( 'checkout-draft' ),
		);
	}

	/**
	 * The order was placed but never paid: the shopper may retry, and the
	 * retry must keep streaming to Storedash under the same token.
	 *
	 * @dataProvider unpaid_order_statuses
	 */
	public function test_token_of_an_unpaid_order_is_kept_and_the_retry_still_syncs( string $order_status ): void {
		$this->ordered_cart( 'converted', $order_status );
		$this->session_holds_token();

		$this->woocommerce_empties_the_cart();

		$this->assertSame( self::TOKEN, Cart_Test_State::$wc->session->get( 'woodash_cart_token' ) );
		$this->assertTrue( Cart_Test_State::$wc->session->get( 'woodash_pending_recovery' ) );

		Cart_Test_State::$wc->cart->cart_contents = array( 'k1' => Cart_Test_State::cart_line( 42, 3 ) );
		$this->tracking->sync_cart();

		$this->assertCount( 1, $this->tracking->webhooks );
		$this->assertSame( 'updated', $this->tracking->webhooks[0]['action'] );
		$this->assertSame( self::TOKEN, $this->tracking->webhooks[0]['cart']['cart_token'] );
		$this->assertSame( 3, $this->tracking->webhooks[0]['cart']['cart'][0]['quantity'] );
	}

	public function test_token_is_kept_when_the_order_no_longer_exists(): void {
		global $wpdb;
		$wpdb->seed(
			self::TOKEN,
			array(
				'recovery_status'    => 'converted',
				'converted_order_id' => self::ORDER_ID,
			)
		);
		$this->session_holds_token();

		$this->woocommerce_empties_the_cart();

		$this->assertSame( self::TOKEN, Cart_Test_State::$wc->session->get( 'woodash_cart_token' ) );
	}

	/** @return array<string, array{string}> */
	public function open_cart_statuses(): array {
		return array(
			'active'                 => array( 'none' ),
			'abandoned'              => array( 'abandoned' ),
			'recovery link clicked'  => array( 'pending' ),
		);
	}

	/**
	 * Emptying a cart that was never ordered is not a purchase: the token
	 * stays so the queued sync can report the cart as empty.
	 *
	 * @dataProvider open_cart_statuses
	 */
	public function test_token_of_a_cart_that_was_never_ordered_is_kept( string $recovery_status ): void {
		global $wpdb;
		$wpdb->seed( self::TOKEN, array( 'recovery_status' => $recovery_status ) );
		$this->session_holds_token();

		$this->woocommerce_empties_the_cart();

		$this->assertSame( self::TOKEN, Cart_Test_State::$wc->session->get( 'woodash_cart_token' ) );
		$this->assertTrue( Cart_Test_State::$wc->session->get( 'woodash_pending_recovery' ) );
	}

	public function test_shopper_without_a_token_is_left_alone(): void {
		global $wpdb;

		$this->woocommerce_empties_the_cart();

		$this->assertNull( Cart_Test_State::$wc->session->get( 'woodash_cart_token' ) );
		$this->assertSame( array(), $wpdb->writes );
	}

	/**
	 * Headless storefronts are unchanged: emptying the cart is their only
	 * end-of-order signal, so it always releases the token.
	 */
	public function test_storefront_request_still_releases_the_token_of_any_cart(): void {
		global $wpdb;
		$wpdb->seed( self::TOKEN, array( 'recovery_status' => 'none' ) );
		$this->session_holds_token();
		$_SERVER['HTTP_X_STOREDASH_STOREFRONT'] = '1';

		$this->woocommerce_empties_the_cart();

		$this->assertNull( Cart_Test_State::$wc->session->get( 'woodash_cart_token' ) );
	}
}
