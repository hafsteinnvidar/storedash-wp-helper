<?php
/**
 * The four webhooks Cart_Tracking builds from a stored woodash_carts row
 * (trailing `cart.updated` flush, `cart.abandoned`, and `cart.converted` /
 * `cart.recovered` from both the order hook and the cron sweep) share one
 * 17-key mapping. storedash-sync decodes these payloads strictly — a
 * stringified customer_id once made it reject every abandoned/converted
 * webhook of logged-in shoppers — so each payload is pinned here key for key,
 * type for type and in order, for every kind of row.
 *
 * Rows are seeded the way $wpdb returns them: every column a string or NULL.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/cart-stubs.php';

if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

/**
 * The cart table double plus the three statements the cron paths issue and
 * the ARRAY_A row shape mark_cart_as_converted() asks for.
 */
class Cart_Payload_Test_Wpdb extends Cart_Test_Wpdb {

	public function get_row( $prepared, $output = null ) {
		$row = parent::get_row( $prepared );
		return ( $row && ARRAY_A === $output ) ? (array) $row : $row;
	}

	/** The abandon cron's `UPDATE ... SET abandoned_at, recovery_status = 'abandoned'`. */
	public function query( $prepared ) {
		$this->rows_affected = 0;
		foreach ( $this->rows as $row ) {
			if ( null === $row->abandoned_at && 'none' === $row->recovery_status && null === $row->converted_order_id && $row->total > 0 ) {
				$row->abandoned_at    = $prepared['args'][0];
				$row->recovery_status = 'abandoned';
				++$this->rows_affected;
			}
		}
		return $this->rows_affected;
	}

	/** The abandon cron's batch read and the converted sweep's read. */
	public function get_results( $prepared ) {
		$found = array();
		foreach ( $this->rows as $row ) {
			if ( false !== strpos( $prepared['sql'], 'abandoned_at = %s' ) ) {
				$match = $row->recovery_status === $prepared['args'][0] && $row->abandoned_at === $prepared['args'][1];
			} else {
				$match = $row->recovery_status === $prepared['args'][0] && null !== $row->converted_order_id && null === $row->converted_webhook_sent_at;
			}
			if ( $match ) {
				$found[] = clone $row;
			}
		}
		return $found;
	}
}

/**
 * @covers \StoreDash\Carts\Services\Cart_Tracking::flush_cart_webhook
 * @covers \StoreDash\Carts\Services\Cart_Tracking::mark_cart_as_converted
 * @covers \StoreDash\Carts\Services\Cart_Tracking::check_and_mark_abandoned_carts
 */
class Cart_Tracking_Row_Webhook_PayloadTest extends TestCase {

	const ORDER_ID = 501;

	const ITEMS_JSON   = '[{"product_id":42,"quantity":2,"variation_id":0,"variation":[],"key":"k1","line_subtotal":100,"line_total":90,"line_tax":21.6,"data":{"name":"Test product","image":"","permalink":"https:\/\/shop.test\/product\/test\/","sku":"SKU-1","price":"50"}}]';
	const SESSION_JSON = '{"applied_coupons":["SUMMER"],"chosen_shipping_methods":["flat_rate:1"]}';

	/** @var Cart_Test_Tracking */
	private $tracking;

	protected function setUp(): void {
		Cart_Test_State::reset();
		$GLOBALS['wpdb'] = new Cart_Payload_Test_Wpdb();
		$this->tracking  = new Cart_Test_Tracking();

		// mark_cart_as_converted() remembers the orders it handled in this
		// request; every test is a new request.
		Closure::bind(
			static function () {
				self::$converted_order_ids = array();
			},
			null,
			\StoreDash\Carts\Services\Cart_Tracking::class
		)();
	}

	/** The decoded cart items every non-empty row below carries. */
	private static function items(): array {
		return array(
			array(
				'product_id'    => 42,
				'quantity'      => 2,
				'variation_id'  => 0,
				'variation'     => array(),
				'key'           => 'k1',
				'line_subtotal' => 100,
				'line_total'    => 90,
				'line_tax'      => 21.6,
				'data'          => array(
					'name'      => 'Test product',
					'image'     => '',
					'permalink' => 'https://shop.test/product/test/',
					'sku'       => 'SKU-1',
					'price'     => '50',
				),
			),
		);
	}

	/**
	 * Each kind of row: the stored columns, and the 17 keys every webhook
	 * built from that row starts with.
	 *
	 * @return array<string, array{row: array<string, mixed>, payload: array<string, mixed>}>
	 */
	private static function shapes(): array {
		$session = array(
			'applied_coupons'         => array( 'SUMMER' ),
			'chosen_shipping_methods' => array( 'flat_rate:1' ),
		);

		return array(
			'guest'     => array(
				'row'     => array(
					'customer_id'     => null,
					'email'           => 'guest@example.com',
					'name'            => 'Guest',
					'phone'           => null,
					'total'           => '129.90',
					'subtotal'        => '104.76',
					'total_tax'       => '25.14',
					'total_discount'  => '10.00',
					'total_shipping'  => '15.00',
					'total_fee'       => '0.00',
					'currency'        => 'ISK',
					'locale'          => 'is_IS',
					'email_opt_out'   => '0',
					'marketing_optin' => '0',
					'cart_contents'   => self::ITEMS_JSON,
					'client_session'  => self::SESSION_JSON,
					'cart_hash'       => 'f00dfacef00dfacef00dfacef00dface',
				),
				'payload' => array(
					'cart_token'      => 'tok_guest',
					'customer_id'     => null,
					'email'           => 'guest@example.com',
					'name'            => 'Guest',
					'phone'           => null,
					'total'           => '129.90',
					'subtotal'        => '104.76',
					'total_tax'       => '25.14',
					'total_discount'  => '10.00',
					'total_shipping'  => '15.00',
					'total_fee'       => '0.00',
					'currency'        => 'ISK',
					'locale'          => 'is_IS',
					'email_opt_out'   => false,
					'marketing_optin' => 0,
					'cart'            => self::items(),
					'client_session'  => $session,
				),
			),
			'logged-in' => array(
				'row'     => array(
					'customer_id'     => '422',
					'email'           => 'member@example.com',
					'name'            => 'Member Shopper',
					'phone'           => '+354 555 1234',
					'total'           => '129.90',
					'subtotal'        => '104.76',
					'total_tax'       => '25.14',
					'total_discount'  => '10.00',
					'total_shipping'  => '15.00',
					'total_fee'       => '4.50',
					'currency'        => 'EUR',
					'locale'          => 'en_US',
					'email_opt_out'   => '1',
					'marketing_optin' => '1',
					'cart_contents'   => self::ITEMS_JSON,
					'client_session'  => self::SESSION_JSON,
					'cart_hash'       => 'beefcafebeefcafebeefcafebeefcafe',
				),
				'payload' => array(
					'cart_token'      => 'tok_logged-in',
					'customer_id'     => 422,
					'email'           => 'member@example.com',
					'name'            => 'Member Shopper',
					'phone'           => '+354 555 1234',
					'total'           => '129.90',
					'subtotal'        => '104.76',
					'total_tax'       => '25.14',
					'total_discount'  => '10.00',
					'total_shipping'  => '15.00',
					'total_fee'       => '4.50',
					'currency'        => 'EUR',
					'locale'          => 'en_US',
					'email_opt_out'   => true,
					'marketing_optin' => 1,
					'cart'            => self::items(),
					'client_session'  => $session,
				),
			),
			// What save_cart_data() stores for an emptied cart.
			'empty'     => array(
				'row'     => array(
					'customer_id'     => '0',
					'email'           => null,
					'name'            => 'Guest',
					'phone'           => null,
					'total'           => '0.00',
					'subtotal'        => '0.00',
					'total_tax'       => '0.00',
					'total_discount'  => '0.00',
					'total_shipping'  => '0.00',
					'total_fee'       => '0.00',
					'currency'        => 'ISK',
					'locale'          => 'is_IS',
					'email_opt_out'   => '0',
					'marketing_optin' => '0',
					'cart_contents'   => 'false',
					'client_session'  => '[]',
					'cart_hash'       => '0123456789abcdef0123456789abcdef',
				),
				'payload' => array(
					'cart_token'      => 'tok_empty',
					'customer_id'     => null,
					'email'           => null,
					'name'            => 'Guest',
					'phone'           => null,
					'total'           => '0.00',
					'subtotal'        => '0.00',
					'total_tax'       => '0.00',
					'total_discount'  => '0.00',
					'total_shipping'  => '0.00',
					'total_fee'       => '0.00',
					'currency'        => 'ISK',
					'locale'          => 'is_IS',
					'email_opt_out'   => false,
					'marketing_optin' => 0,
					'cart'            => false,
					'client_session'  => array(),
				),
			),
			// A row from before the client_session / cart_hash columns were filled.
			'legacy'    => array(
				'row'     => array(
					'customer_id'     => null,
					'email'           => 'guest@example.com',
					'name'            => 'Guest',
					'phone'           => '',
					'total'           => '50.00',
					'subtotal'        => '50.00',
					'total_tax'       => '0.00',
					'total_discount'  => '0.00',
					'total_shipping'  => '0.00',
					'total_fee'       => '0.00',
					'currency'        => 'ISK',
					'locale'          => '',
					'email_opt_out'   => '0',
					'marketing_optin' => '0',
					'cart_contents'   => self::ITEMS_JSON,
					'client_session'  => '',
					'cart_hash'       => '',
				),
				'payload' => array(
					'cart_token'      => 'tok_legacy',
					'customer_id'     => null,
					'email'           => 'guest@example.com',
					'name'            => 'Guest',
					'phone'           => '',
					'total'           => '50.00',
					'subtotal'        => '50.00',
					'total_tax'       => '0.00',
					'total_discount'  => '0.00',
					'total_shipping'  => '0.00',
					'total_fee'       => '0.00',
					'currency'        => 'ISK',
					'locale'          => '',
					'email_opt_out'   => false,
					'marketing_optin' => 0,
					'cart'            => self::items(),
					'client_session'  => null,
				),
			),
		);
	}

	/** Store one of the shapes as a row, in the given recovery state. */
	private function seed( string $shape, array $state = array() ) {
		global $wpdb;
		return $wpdb->seed(
			'tok_' . $shape,
			array_merge(
				self::shapes()[ $shape ]['row'],
				array(
					'recovery_status'           => 'none',
					'converted_order_id'        => null,
					'converted_webhook_sent_at' => null,
					'abandoned_at'              => null,
					'recovered_at'              => null,
					'updated_at'                => '2026-01-01 10:00:00',
				),
				$state
			)
		);
	}

	/** The row as checkout_order_processed() leaves it when the order is created. */
	private function seed_ordered( string $shape ) {
		return $this->seed(
			$shape,
			array(
				'recovery_status'    => 'converted',
				'converted_order_id' => (string) self::ORDER_ID,
				'recovered_at'       => '2026-01-01 11:30:00',
			)
		);
	}

	/** The order placed from the cart of the given shape. */
	private function order_for( string $shape, bool $recovered = false ): Cart_Test_Order {
		$order = new Cart_Test_Order( self::ORDER_ID, 'processing' );
		$order->update_meta_data( '_woodash_cart_token', 'tok_' . $shape );
		if ( $recovered ) {
			$order->update_meta_data( '_woodash_cart_recovered', true );
		}
		Cart_Test_State::$orders[ self::ORDER_ID ] = $order;
		return $order;
	}

	/** Exactly one webhook went out, with exactly this action and payload. */
	private function assert_sent( string $action, array $payload ): void {
		$expected = array(
			array(
				'action' => $action,
				'cart'   => $payload,
			),
		);

		// assertSame on arrays checks keys, order, values and types; the JSON
		// comparison is the bytes storedash-sync receives.
		$this->assertSame( $expected, $this->tracking->webhooks );
		$this->assertSame( json_encode( $expected ), json_encode( $this->tracking->webhooks ) );
	}

	/** @return array<string, array{string}> */
	public function all_shapes(): array {
		return array(
			'guest'      => array( 'guest' ),
			'logged-in'  => array( 'logged-in' ),
			'empty cart' => array( 'empty' ),
			'legacy row' => array( 'legacy' ),
		);
	}

	/** @return array<string, array{string}> */
	public function shapes_with_items(): array {
		return array(
			'guest'      => array( 'guest' ),
			'logged-in'  => array( 'logged-in' ),
			'legacy row' => array( 'legacy' ),
		);
	}

	// --- Trailing cart.updated flush -------------------------------------.

	/**
	 * @dataProvider all_shapes
	 */
	public function test_trailing_flush_payload( string $shape ): void {
		$row = $this->seed( $shape );

		$this->tracking->flush_cart_webhook( 'tok_' . $shape );

		$base = self::shapes()[ $shape ]['payload'];
		$this->assert_sent(
			'updated',
			$base + array(
				'cart_contents' => $base['cart'],
				'cart_hash'     => $row->cart_hash,
			)
		);
	}

	public function test_trailing_flush_sends_nothing_for_a_converted_cart(): void {
		$this->seed_ordered( 'logged-in' );

		$this->tracking->flush_cart_webhook( 'tok_logged-in' );

		$this->assertSame( array(), $this->tracking->webhooks );
	}

	// --- cart.abandoned --------------------------------------------------.

	/**
	 * @dataProvider shapes_with_items
	 */
	public function test_abandoned_payload( string $shape ): void {
		$row = $this->seed( $shape );

		$this->tracking->check_and_mark_abandoned_carts();

		$this->assertSame( 'abandoned', $row->recovery_status );
		$this->assertSame( '2026-01-01 12:00:00', $row->abandoned_at, 'Stored in site-local time.' );
		$this->assert_sent(
			'abandoned',
			self::shapes()[ $shape ]['payload'] + array(
				'cart_hash'    => $row->cart_hash,
				'abandoned_at' => '2026-01-01 11:00:00', // Sent in GMT.
			)
		);
	}

	public function test_empty_and_converted_carts_are_not_abandoned(): void {
		$this->seed( 'empty' );
		$this->seed_ordered( 'logged-in' );
		// The sweep that shares the cron run skips an order that is not paid yet.
		Cart_Test_State::$orders[ self::ORDER_ID ] = new Cart_Test_Order( self::ORDER_ID, 'pending' );

		$this->tracking->check_and_mark_abandoned_carts();

		$this->assertSame( array(), $this->tracking->webhooks );
	}

	// --- cart.converted / cart.recovered from the order hook ------------.

	/**
	 * @dataProvider all_shapes
	 */
	public function test_converted_payload_from_the_order_hook( string $shape ): void {
		$row = $this->seed_ordered( $shape );
		$this->order_for( $shape );

		$this->tracking->mark_cart_as_converted( self::ORDER_ID );

		$this->assert_sent( 'converted', self::shapes()[ $shape ]['payload'] + array( 'order_id' => 501 ) );
		$this->assertSame( 'converted', $row->recovery_status );
	}

	/**
	 * @dataProvider all_shapes
	 */
	public function test_recovered_payload_from_the_order_hook( string $shape ): void {
		$this->seed_ordered( $shape );
		$this->order_for( $shape, true );

		$this->tracking->mark_cart_as_converted( self::ORDER_ID );

		$this->assert_sent(
			'recovered',
			self::shapes()[ $shape ]['payload'] + array(
				'order_id'        => 501,
				'recovery_status' => 'recovered',
			)
		);
	}

	/**
	 * A cart found only through the order (never marked at checkout) is
	 * marked converted by the hook and reported the same way.
	 */
	public function test_converted_payload_for_a_cart_the_checkout_never_marked(): void {
		$row = $this->seed( 'guest' );
		$this->order_for( 'guest' );

		$this->tracking->mark_cart_as_converted( self::ORDER_ID );

		$this->assert_sent( 'converted', self::shapes()['guest']['payload'] + array( 'order_id' => 501 ) );
		$this->assertSame( 'converted', $row->recovery_status );
		$this->assertSame( self::ORDER_ID, $row->converted_order_id );
	}

	public function test_order_hook_sends_nothing_once_the_conversion_was_delivered(): void {
		$this->seed_ordered( 'logged-in' )->converted_webhook_sent_at = '2026-01-01 11:45:00';
		$this->order_for( 'logged-in' );

		$this->tracking->mark_cart_as_converted( self::ORDER_ID );

		$this->assertSame( array(), $this->tracking->webhooks );
	}

	// --- cart.converted / cart.recovered from the cron sweep ------------.

	/**
	 * @dataProvider all_shapes
	 */
	public function test_converted_payload_from_the_cron_sweep( string $shape ): void {
		$this->seed_ordered( $shape );
		$this->order_for( $shape );

		$this->tracking->check_and_mark_abandoned_carts();

		// The sweep reads the order id from the row, so it goes out as stored.
		$this->assert_sent( 'converted', self::shapes()[ $shape ]['payload'] + array( 'order_id' => '501' ) );
	}

	/**
	 * @dataProvider all_shapes
	 */
	public function test_recovered_payload_from_the_cron_sweep( string $shape ): void {
		$this->seed_ordered( $shape );
		$this->order_for( $shape, true );

		$this->tracking->check_and_mark_abandoned_carts();

		$this->assert_sent(
			'recovered',
			self::shapes()[ $shape ]['payload'] + array(
				'order_id'        => '501',
				'recovery_status' => 'recovered',
			)
		);
	}
}
