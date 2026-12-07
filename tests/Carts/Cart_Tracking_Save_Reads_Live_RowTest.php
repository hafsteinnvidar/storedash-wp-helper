<?php
/**
 * save_cart_data() decides what to do with a cart from the row's
 * recovery_status, so it must read the row itself. It used to keep the row in
 * the object cache for three minutes. For a cart that can still change the
 * entry never outlived the save that set it, so it saved no query; the only
 * entry that survived was a 'converted' one — and a recovery-link click, which
 * re-opens an unpaid cart with a direct write, left that entry stale. On a
 * site with a persistent object cache the re-opened cart was then treated as
 * finished and not saved.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/cart-stubs.php';

/**
 * @covers \StoreDash\Carts\Services\Cart_Tracking::save_cart_data
 * @covers \StoreDash\Carts\Services\Cart_Tracking::cart_needs_reactivation
 */
class Cart_Tracking_Save_Reads_Live_RowTest extends TestCase {

	const TOKEN = 'tok_tracked_cart';

	/** @var Cart_Test_Tracking */
	private $tracking;

	protected function setUp(): void {
		Cart_Test_State::reset();
		// No send throttling: these tests are about what is saved, not when it is sent.
		Cart_Test_State::$options['storedash_cart_sync_window'] = 0;
		Cart_Test_State::$wc->session->set( 'woodash_cart_token', self::TOKEN );
		$this->tracking = new Cart_Test_Tracking();
	}

	/** How many times the save looked the row up in the table. */
	private function row_lookups(): int {
		global $wpdb;
		return count(
			array_filter(
				$wpdb->reads,
				function ( $sql ) {
					return false !== strpos( $sql, 'SELECT id, recovery_status, converted_order_id' );
				}
			)
		);
	}

	public function test_cart_reopened_by_a_recovery_link_is_saved_on_a_site_with_a_persistent_object_cache(): void {
		global $wpdb;
		Cart_Test_State::$cache       = array();
		Cart_Test_State::$orders[501] = new Cart_Test_Order( 501, 'pending' );
		$row                          = $wpdb->seed(
			self::TOKEN,
			array(
				'recovery_status'    => 'converted',
				'converted_order_id' => 501,
			)
		);

		// The order was placed but not paid; the shopper is still on the cart.
		Cart_Test_State::$wc->cart->cart_contents = array( 'k1' => Cart_Test_State::cart_line( 42, 2 ) );
		$this->tracking->sync_cart();
		$this->assertSame( array(), $wpdb->writes, 'A conversion record is left alone.' );

		// The shopper clicks the recovery link: Cart_Recovery::restore_cart()
		// re-opens the unpaid cart with this direct write.
		$wpdb->update( 'wp_woodash_carts', array( 'recovery_status' => 'pending' ), array( 'cart_token' => self::TOKEN ) );
		$wpdb->writes = array();

		Cart_Test_State::$wc->cart->cart_contents = array( 'k1' => Cart_Test_State::cart_line( 42, 3 ) );
		$this->tracking->sync_cart();

		$this->assertCount( 1, $wpdb->writes, 'The re-opened cart must be saved.' );
		$this->assertSame( 'update', $wpdb->writes[0]['op'] );
		$this->assertSame( 'none', $row->recovery_status, 'A cart the shopper came back to re-enters the abandon pipeline.' );
		$this->assertSame( 3, json_decode( $row->cart_contents, true )[0]['quantity'] );
	}

	/** @return array<string, array{bool}> */
	public function object_cache_modes(): array {
		return array(
			'no persistent object cache' => array( false ),
			'persistent object cache'    => array( true ),
		);
	}

	/**
	 * The hot path: one indexed lookup per save of a cart that can still
	 * change, with or without a persistent object cache.
	 *
	 * @dataProvider object_cache_modes
	 */
	public function test_each_save_of_an_open_cart_looks_the_row_up_once( bool $persistent_cache ): void {
		global $wpdb;
		Cart_Test_State::$cache = $persistent_cache ? array() : null;
		$row                    = $wpdb->seed( self::TOKEN, array( 'recovery_status' => 'none' ) );

		foreach ( array( 1, 2, 3 ) as $quantity ) {
			$wpdb->reads                              = array();
			Cart_Test_State::$wc->cart->cart_contents = array( 'k1' => Cart_Test_State::cart_line( 42, $quantity ) );

			$this->tracking->sync_cart();

			$this->assertSame( 1, $this->row_lookups() );
			$this->assertSame( $quantity, json_decode( $row->cart_contents, true )[0]['quantity'] );
		}

		$this->assertSame( array( 'update', 'update', 'update' ), array_column( $wpdb->writes, 'op' ) );
		$this->assertCount( 3, $this->tracking->webhooks );
	}

	/**
	 * @dataProvider object_cache_modes
	 */
	public function test_first_save_of_a_new_cart_inserts_it( bool $persistent_cache ): void {
		global $wpdb;
		Cart_Test_State::$cache                   = $persistent_cache ? array() : null;
		Cart_Test_State::$wc->cart->cart_contents = array( 'k1' => Cart_Test_State::cart_line( 42, 1 ) );

		$this->tracking->sync_cart();

		$this->assertSame( 1, $this->row_lookups() );
		$this->assertSame( array( 'insert' ), array_column( $wpdb->writes, 'op' ) );
		$this->assertSame( 'none', $wpdb->rows[ self::TOKEN ]->recovery_status );
	}

	/**
	 * A returning shopper whose basket is unchanged is still un-abandoned
	 * (the abandon cron flips the row with direct SQL).
	 *
	 * @dataProvider object_cache_modes
	 */
	public function test_returning_shopper_with_an_unchanged_cart_is_reactivated( bool $persistent_cache ): void {
		global $wpdb;
		Cart_Test_State::$cache                   = $persistent_cache ? array() : null;
		$row                                      = $wpdb->seed( self::TOKEN, array( 'recovery_status' => 'none' ) );
		Cart_Test_State::$wc->cart->cart_contents = array( 'k1' => Cart_Test_State::cart_line( 42, 2 ) );
		$this->tracking->sync_cart();

		// The abandon cron marks the row; the shopper then comes back.
		$row->recovery_status     = 'abandoned';
		$row->abandoned_at        = '2026-01-01 13:00:00';
		$this->tracking->webhooks = array();
		$this->tracking->sync_cart();

		$this->assertSame( 'none', $row->recovery_status );
		$this->assertNull( $row->abandoned_at );
		$this->assertCount( 1, $this->tracking->webhooks );
		$this->assertSame( 'updated', $this->tracking->webhooks[0]['action'] );
	}

	/**
	 * A conversion record is never rewritten, however often the token syncs.
	 *
	 * @dataProvider object_cache_modes
	 */
	public function test_converted_cart_is_never_rewritten( bool $persistent_cache ): void {
		global $wpdb;
		Cart_Test_State::$cache = $persistent_cache ? array() : null;
		$row                    = $wpdb->seed(
			self::TOKEN,
			array(
				'recovery_status'    => 'converted',
				'converted_order_id' => 501,
			)
		);

		foreach ( array( 1, 2 ) as $quantity ) {
			Cart_Test_State::$wc->cart->cart_contents = array( 'k1' => Cart_Test_State::cart_line( 42, $quantity ) );
			$this->tracking->sync_cart();
		}

		$this->assertSame( array(), $wpdb->writes );
		$this->assertSame( 'converted', $row->recovery_status );
		$this->assertCount( 2, $this->tracking->webhooks, 'The payment-retry stream keeps going.' );
	}
}
