<?php
/**
 * Unit tests for the waitlist stock monitor: which WooCommerce stock hook
 * sequences send a `waitlist.stock_available` webhook, and how many times.
 *
 * Each test replays the order WooCommerce fires its hooks in for one kind of
 * save (see wc_update_product_stock() and
 * WC_Product_Data_Store_CPT::handle_updated_props()).
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Services\Waitlist\Stock_Monitor;

require_once __DIR__ . '/waitlist-stubs.php';

// Post meta, same store as the gift card stubs: `__test_post_meta[id][key]`.
if ( ! isset( $GLOBALS['__test_post_meta'] ) ) {
	$GLOBALS['__test_post_meta'] = array();
}
if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( $post_id, $key = '', $single = false ) {
		return $GLOBALS['__test_post_meta'][ $post_id ][ $key ] ?? '';
	}
}
if ( ! function_exists( 'get_permalink' ) ) {
	function get_permalink( $id ) {
		return 'https://shop.test/p/' . $id;
	}
}
if ( ! function_exists( 'wp_get_attachment_url' ) ) {
	function wp_get_attachment_url( $id ) {
		return false;
	}
}
if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	function wp_remote_retrieve_response_code( $response ) {
		return 200;
	}
}

if ( ! class_exists( 'Stock_Monitor_Test_Product' ) ) {
	/**
	 * Product double with a settable stock status.
	 */
	class Stock_Monitor_Test_Product extends Waitlist_Test_Product {
		/** @var string */
		public $stock_status = 'outofstock';

		public function get_stock_status() {
			return $this->stock_status;
		}
		public function get_image_id() {
			return 0;
		}
		public function get_stock_quantity() {
			return 5;
		}
	}
}

if ( ! class_exists( 'Stock_Monitor_Test_WPDB' ) ) {
	/**
	 * $wpdb double for the plugin's local waitlist table.
	 */
	class Stock_Monitor_Test_WPDB {
		/** @var string */
		public $prefix = 'wp_';
		/** @var int Pending rows in the local table for the product. */
		public $pending_count = 0;
		/** @var int Rows notified in the last 90 days. */
		public $recently_notified = 0;
		/** @var array<int, array> Pending rows returned to the monitor. */
		public $entries = array();
		/** @var string[] Write queries (mark-as-notified). */
		public $writes = array();

		public function prepare( $query, ...$args ) {
			return $query;
		}

		public function get_var( $query ) {
			return false !== strpos( $query, "status = 'notified'" ) ? $this->recently_notified : $this->pending_count;
		}

		public function get_results( $query, $output = null ) {
			return $this->entries;
		}

		public function query( $query ) {
			$this->writes[] = $query;
			return 1;
		}
	}
}

require_once __DIR__ . '/../../inc/services/waitlist/class-stock-monitor.php';

/**
 * @covers \StoreDash\Services\Waitlist\Stock_Monitor
 */
class Stock_Monitor_RestockTest extends TestCase {

	const PRODUCT_ID = 42;

	/** @var Stock_Monitor_Test_WPDB */
	private $db;

	/** @var mixed */
	private $previous_wpdb;

	/** @var Stock_Monitor */
	private $monitor;

	protected function setUp(): void {
		Optin_Test_WP::reset();
		$GLOBALS['__seo_options']['woodash_store_id']       = 77;
		$GLOBALS['__seo_options']['woodash_webhook_secret'] = 'secret';
		$GLOBALS['__test_post_meta'][ self::PRODUCT_ID ]    = array( '_stock_status' => 'outofstock' );

		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
		$this->db            = new Stock_Monitor_Test_WPDB();
		$GLOBALS['wpdb']     = $this->db;

		// The monitor keeps per-request state in statics; start every test clean.
		foreach ( array( 'processing', 'old_status_cache' ) as $name ) {
			$property = new ReflectionProperty( Stock_Monitor::class, $name );
			if ( PHP_VERSION_ID < 80100 ) {
				$property->setAccessible( true );
			}
			$property->setValue( null, array() );
		}

		$this->monitor = new Stock_Monitor();
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->previous_wpdb;
		unset( $GLOBALS['__test_post_meta'][ self::PRODUCT_ID ] );
	}

	/** One shopper waiting in the plugin's local table. */
	private function seed_local_pending_row(): void {
		$this->db->pending_count = 1;
		$this->db->entries       = array(
			array(
				'id'             => 1,
				'product_id'     => self::PRODUCT_ID,
				'variation_id'   => 0,
				'customer_email' => 'shopper@example.com',
			),
		);
	}

	/** Decoded bodies of every `waitlist.stock_available` POST sent so far. */
	private function stock_available_posts(): array {
		$found = array();
		foreach ( Optin_Test_WP::$posts as $post ) {
			$decoded = json_decode( (string) $post['args']['body'], true );
			if ( is_array( $decoded ) && 'waitlist.stock_available' === ( $decoded['event'] ?? null ) ) {
				$found[] = array(
					'body' => $decoded,
					'args' => $post['args'],
				);
			}
		}
		return $found;
	}

	/**
	 * wp-admin Products bulk edit: wc_update_product_stock( ..., true ) fires
	 * set_stock BEFORE the product is saved (nothing cached yet, status still
	 * the old one), then save() flips the status and fires set_stock_status.
	 */
	public function test_bulk_edit_restock_notifies_once(): void {
		$this->seed_local_pending_row();
		$product = new Stock_Monitor_Test_Product( self::PRODUCT_ID );

		$this->monitor->handle_stock_change( $product );

		$product->stock_status = 'instock';
		$this->monitor->track_stock_status_before_save( $product, null );
		$this->monitor->handle_stock_status_change( self::PRODUCT_ID, 'instock', $product );

		$this->assertCount( 1, $this->stock_available_posts(), 'a bulk-edit restock must notify the waitlist exactly once' );
	}

	/** Bulk edit fires set_stock for every managed-stock product, changed or not. */
	public function test_bulk_edit_without_a_restock_sends_nothing(): void {
		$this->seed_local_pending_row();
		$product = new Stock_Monitor_Test_Product( self::PRODUCT_ID );

		$this->monitor->handle_stock_change( $product );
		// Still out of stock after save(): no set_stock_status hook fires.
		$this->monitor->track_stock_status_before_save( $product, null );

		$this->assertCount( 0, $this->stock_available_posts() );
	}

	/**
	 * Product edit / REST update: inside save() WooCommerce fires set_stock
	 * and then set_stock_status for the same change.
	 */
	public function test_save_firing_both_hooks_notifies_once(): void {
		$this->seed_local_pending_row();
		$product               = new Stock_Monitor_Test_Product( self::PRODUCT_ID );
		$product->stock_status = 'instock';

		$this->monitor->track_stock_status_before_save( $product, null );
		$this->monitor->handle_stock_change( $product );
		$this->monitor->handle_stock_status_change( self::PRODUCT_ID, 'instock', $product );

		$this->assertCount( 1, $this->stock_available_posts() );
	}

	/**
	 * Order cancel / refund restock: wc_update_product_stock() saves first
	 * (set_stock_status fires inside save), then fires set_stock.
	 */
	public function test_order_restock_firing_status_then_stock_notifies_once(): void {
		$this->seed_local_pending_row();
		$product               = new Stock_Monitor_Test_Product( self::PRODUCT_ID );
		$product->stock_status = 'instock';

		$this->monitor->track_stock_status_before_save( $product, null );
		$this->monitor->handle_stock_status_change( self::PRODUCT_ID, 'instock', $product );
		$this->monitor->handle_stock_change( $product );

		$this->assertCount( 1, $this->stock_available_posts() );
	}

	/** A second restock event for the same product in one request stays quiet. */
	public function test_repeated_restock_events_in_one_request_notify_once(): void {
		$this->seed_local_pending_row();
		$product               = new Stock_Monitor_Test_Product( self::PRODUCT_ID );
		$product->stock_status = 'instock';

		$this->monitor->track_stock_status_before_save( $product, null );
		$this->monitor->handle_stock_change( $product );
		$this->monitor->handle_stock_status_change( self::PRODUCT_ID, 'instock', $product );

		// The product is saved again later in the same request.
		$this->monitor->track_stock_status_before_save( $product, null );
		$this->monitor->handle_stock_change( $product );
		$this->monitor->handle_stock_status_change( self::PRODUCT_ID, 'instock', $product );

		$this->assertCount( 1, $this->stock_available_posts() );
	}

	public function test_going_out_of_stock_sends_nothing(): void {
		$this->seed_local_pending_row();
		$GLOBALS['__test_post_meta'][ self::PRODUCT_ID ]['_stock_status'] = 'instock';
		$product = new Stock_Monitor_Test_Product( self::PRODUCT_ID );

		$this->monitor->track_stock_status_before_save( $product, null );
		$this->monitor->handle_stock_change( $product );
		$this->monitor->handle_stock_status_change( self::PRODUCT_ID, 'outofstock', $product );

		$this->assertCount( 0, $this->stock_available_posts() );
	}
}
