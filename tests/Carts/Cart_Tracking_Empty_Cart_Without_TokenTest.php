<?php
/**
 * An empty cart that has no cart token is not a cart: the sync must not mint a
 * token for it. Doing so saved a total-0 "Guest" row locally and sent a
 * `cart.updated` that storedash-sync stored as a new active cart, which the
 * abandoned-cart fallback later counted as abandoned.
 *
 * The usual way in: the order-received page queues a sync while the cart still
 * has items, WooCommerce then empties the cart, the thank-you hook releases
 * the token, and the queued sync runs last.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/cart-stubs.php';

/**
 * @covers \StoreDash\Carts\Services\Cart_Tracking::sync_cart
 */
class Cart_Tracking_Empty_Cart_Without_TokenTest extends TestCase {

	const ORDERED_TOKEN = 'tok_ordered_cart';

	/** @var Cart_Test_Tracking */
	private $tracking;

	protected function setUp(): void {
		Cart_Test_State::reset();
		// No send throttling: these tests are about what is sent, not when.
		Cart_Test_State::$options['storedash_cart_sync_window'] = 0;
		$this->tracking = new Cart_Test_Tracking();
	}

	public function test_empty_cart_without_a_token_is_not_tracked(): void {
		global $wpdb;

		$this->tracking->sync_cart();

		$this->assertSame( array(), $this->tracking->webhooks, 'No cart.updated may be sent for an empty cart that was never tracked.' );
		$this->assertSame( array(), $wpdb->writes, 'No local cart row may be created for it.' );
		$this->assertSame( array(), $wpdb->rows );
		$this->assertNull( Cart_Test_State::$wc->session->get( 'woodash_cart_token' ), 'No token may be minted for an empty cart.' );
	}

	/**
	 * Order-received page: the thank-you hook released the ordered cart's
	 * token before the queued sync ran.
	 */
	public function test_sync_after_the_thank_you_page_released_the_token_creates_no_cart(): void {
		global $wpdb;
		$row = $wpdb->seed(
			self::ORDERED_TOKEN,
			array(
				'recovery_status'    => 'converted',
				'converted_order_id' => 501,
			)
		);
		Cart_Test_State::$wc->session->set( 'woodash_cart_token', self::ORDERED_TOKEN );
		Cart_Test_State::$wc->session->set( 'woodash_last_cart_hash', 'hash-of-the-cart-before-it-was-emptied' );

		$this->tracking->unset_cart_token();
		$this->tracking->sync_cart();

		$this->assertSame( array(), $this->tracking->webhooks );
		$this->assertSame( array(), $wpdb->writes );
		$this->assertSame( array( self::ORDERED_TOKEN ), array_keys( $wpdb->rows ), 'Only the conversion record may exist.' );
		$this->assertSame( 'converted', $row->recovery_status );
		$this->assertNull( Cart_Test_State::$wc->session->get( 'woodash_cart_token' ) );
	}

	/**
	 * The first real item after an untracked empty cart is tracked exactly
	 * like the first item of a brand-new session.
	 */
	public function test_first_item_after_an_untracked_empty_cart_is_tracked_like_a_new_cart(): void {
		// Reference: a brand-new session whose first sync already has an item.
		Cart_Test_State::$wc->cart->cart_contents = array( 'k1' => Cart_Test_State::cart_line( 77, 1 ) );
		$this->tracking->sync_cart();
		$reference = $this->first_sync_result();

		// Same shopper flow, but an empty-cart sync ran first.
		Cart_Test_State::reset();
		Cart_Test_State::$options['storedash_cart_sync_window'] = 0;
		$this->tracking = new Cart_Test_Tracking();
		$this->tracking->sync_cart();
		Cart_Test_State::$wc->cart->cart_contents = array( 'k1' => Cart_Test_State::cart_line( 77, 1 ) );
		$this->tracking->sync_cart();
		$actual = $this->first_sync_result();

		$this->assertSame( $reference, $actual );
		$this->assertSame( 'updated', $actual['action'] );
		$this->assertSame( 77, $actual['cart']['cart'][0]['product_id'] );
		$this->assertSame( 'none', $actual['row']['recovery_status'] );
		$this->assertSame( array( 'insert' ), $actual['write_ops'] );
	}

	/**
	 * An emptied cart that IS tracked keeps being reported, wherever its
	 * token is held: a logged-in shopper's token lives in user meta, and a
	 * fresh session has no copy of it.
	 */
	public function test_emptied_tracked_cart_of_a_logged_in_shopper_is_still_reported(): void {
		global $wpdb;
		$row = $wpdb->seed( 'tok_member_cart', array( 'recovery_status' => 'none' ) );

		Cart_Test_State::$user_id                                = 7;
		Cart_Test_State::$user_meta[7]['_woodash_cart_token'] = 'tok_member_cart';

		$this->tracking->sync_cart();

		$this->assertCount( 1, $this->tracking->webhooks );
		$this->assertSame( 'updated', $this->tracking->webhooks[0]['action'] );
		$this->assertSame( 'tok_member_cart', $this->tracking->webhooks[0]['cart']['cart_token'] );
		$this->assertFalse( $this->tracking->webhooks[0]['cart']['cart'] );
		$this->assertSame( 0, $row->total );
	}

	/**
	 * What the first tracked sync of a session produced, with the random
	 * token (and the hash derived from it) checked for shape and then masked
	 * so two runs can be compared.
	 *
	 * @return array<string, mixed>
	 */
	private function first_sync_result(): array {
		global $wpdb;

		$this->assertCount( 1, $this->tracking->webhooks );
		$webhook = $this->tracking->webhooks[0];
		$token   = $webhook['cart']['cart_token'];

		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $token );
		$this->assertSame( $token, Cart_Test_State::$wc->session->get( 'woodash_cart_token' ) );
		$this->assertArrayHasKey( $token, $wpdb->rows );
		$this->assertSame( $webhook['cart']['cart_hash'], Cart_Test_State::$wc->session->get( 'woodash_last_cart_hash' ), 'The sent hash is remembered.' );
		$this->assertSame( $webhook['cart']['cart_hash'], $wpdb->rows[ $token ]->cart_hash );

		$cart = $webhook['cart'];
		$row  = (array) $wpdb->rows[ $token ];
		unset( $cart['cart_token'], $cart['cart_hash'], $row['cart_token'], $row['cart_hash'] );

		return array(
			'action'    => $webhook['action'],
			'cart'      => $cart,
			'row'       => $row,
			'write_ops' => array_column( $wpdb->writes, 'op' ),
			'dirty'     => Cart_Test_State::$wc->session->get( 'storedash_cart_sync_dirty' ),
			'sent_at'   => Cart_Test_State::$wc->session->get( 'storedash_last_cart_sync_at' ) > 0,
		);
	}
}
