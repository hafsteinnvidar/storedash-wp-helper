<?php
/**
 * A cart whose order was placed is a conversion record: the cart sync that
 * runs after WooCommerce empties that cart must not report it as an empty
 * cart. storedash-sync applies every `cart.updated` payload field by field, so
 * the empty payload erased the converted cart's total, items and e-mail.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/cart-stubs.php';

/**
 * @covers \StoreDash\Carts\Services\Cart_Tracking::sync_cart
 */
class Cart_Tracking_Converted_Cart_SyncTest extends TestCase {

	const TOKEN = 'tok_ordered_cart';

	/** @var Cart_Test_Tracking */
	private $tracking;

	protected function setUp(): void {
		Cart_Test_State::reset();
		$this->tracking = new Cart_Test_Tracking();
	}

	/** The shopper's session still holds the token of the cart it tracked. */
	private function session_holds_token(): void {
		Cart_Test_State::$wc->session->set( 'woodash_cart_token', self::TOKEN );
		Cart_Test_State::$wc->session->set( 'woodash_last_cart_hash', 'hash-of-the-cart-before-it-was-emptied' );
	}

	/** @return array<string, array{string}> */
	public function purchased_statuses(): array {
		return array(
			'converted' => array( 'converted' ),
			'recovered' => array( 'recovered' ),
		);
	}

	/**
	 * @dataProvider purchased_statuses
	 */
	public function test_emptied_cart_of_an_ordered_token_is_not_reported_as_an_empty_cart( string $status ): void {
		global $wpdb;
		$row = $wpdb->seed(
			self::TOKEN,
			array(
				'recovery_status'    => $status,
				'converted_order_id' => 501,
			)
		);
		$this->session_holds_token();

		// WooCommerce emptied the cart after the order; the queued sync runs now.
		$this->tracking->sync_cart();

		$this->assertSame( array(), $this->tracking->webhooks, 'An empty cart.updated for an ordered cart erases its total, items and e-mail in Storedash.' );
		$this->assertSame( array(), $wpdb->writes, 'The local conversion record must stay untouched.' );
		$this->assertSame( $status, $row->recovery_status );
		$this->assertNull( Cart_Test_State::$wc->session->get( 'woodash_cart_token' ), 'The finished token must be released so the next cart gets its own.' );
	}

	public function test_next_cart_after_the_ordered_one_is_tracked_under_a_new_token(): void {
		global $wpdb;
		$wpdb->seed(
			self::TOKEN,
			array(
				'recovery_status'    => 'converted',
				'converted_order_id' => 501,
			)
		);
		$this->session_holds_token();
		// No send throttling: this test is about which token the next cart gets.
		Cart_Test_State::$options['storedash_cart_sync_window'] = 0;
		$this->tracking->sync_cart();
		$this->tracking->webhooks = array();

		// Same shopper, same session: a new cart reaches checkout.
		Cart_Test_State::$wc->cart->cart_contents = array( 'k1' => Cart_Test_State::cart_line( 77, 1 ) );
		$this->tracking->sync_cart();

		$this->assertCount( 1, $this->tracking->webhooks );
		$this->assertSame( 'updated', $this->tracking->webhooks[0]['action'] );

		$new_token = $this->tracking->webhooks[0]['cart']['cart_token'];
		$this->assertNotSame( self::TOKEN, $new_token );
		$this->assertSame( 77, $this->tracking->webhooks[0]['cart']['cart'][0]['product_id'] );
		$this->assertSame( 'none', $wpdb->rows[ $new_token ]->recovery_status );
		$this->assertSame( 'converted', $wpdb->rows[ self::TOKEN ]->recovery_status );
	}

	/**
	 * The local row turns 'converted' when the order is created, before
	 * payment. A shopper whose payment failed and who edits the cart to retry
	 * still holds the token and must keep streaming to Storedash.
	 */
	public function test_cart_with_items_on_an_ordered_token_still_syncs(): void {
		global $wpdb;
		$wpdb->seed(
			self::TOKEN,
			array(
				'recovery_status'    => 'converted',
				'converted_order_id' => 501,
			)
		);
		$this->session_holds_token();
		Cart_Test_State::$wc->cart->cart_contents = array( 'k1' => Cart_Test_State::cart_line( 42, 3 ) );

		$this->tracking->sync_cart();

		$this->assertCount( 1, $this->tracking->webhooks );
		$this->assertSame( 'updated', $this->tracking->webhooks[0]['action'] );
		$this->assertSame( self::TOKEN, $this->tracking->webhooks[0]['cart']['cart_token'] );
		$this->assertSame( 3, $this->tracking->webhooks[0]['cart']['cart'][0]['quantity'] );
		$this->assertSame( self::TOKEN, Cart_Test_State::$wc->session->get( 'woodash_cart_token' ), 'The token stays with a cart that still has items.' );
	}

	/**
	 * A cart that was never ordered and is now empty is still reported, so
	 * Storedash stops treating it as a cart worth recovering.
	 */
	public function test_emptied_cart_that_was_never_ordered_is_still_reported(): void {
		global $wpdb;
		$row = $wpdb->seed( self::TOKEN, array( 'recovery_status' => 'none' ) );
		$this->session_holds_token();

		$this->tracking->sync_cart();

		$this->assertCount( 1, $this->tracking->webhooks );
		$this->assertSame( 'updated', $this->tracking->webhooks[0]['action'] );
		$this->assertSame( self::TOKEN, $this->tracking->webhooks[0]['cart']['cart_token'] );
		$this->assertFalse( $this->tracking->webhooks[0]['cart']['cart'] );
		$this->assertSame( 0, $row->total );
		$this->assertNull( Cart_Test_State::$wc->session->get( 'woodash_cart_token' ) );
	}

	/**
	 * A shopper returning to an abandoned cart is un-abandoned by the sync;
	 * that reset lives next to the guard for ordered carts.
	 */
	public function test_returning_shopper_still_reactivates_an_abandoned_cart(): void {
		global $wpdb;
		$row = $wpdb->seed( self::TOKEN, array( 'recovery_status' => 'abandoned' ) );
		$this->session_holds_token();
		Cart_Test_State::$wc->cart->cart_contents = array( 'k1' => Cart_Test_State::cart_line() );

		$this->tracking->sync_cart();

		$this->assertSame( 'none', $row->recovery_status );
		$this->assertCount( 1, $this->tracking->webhooks );
		$this->assertSame( 'updated', $this->tracking->webhooks[0]['action'] );
	}
}
