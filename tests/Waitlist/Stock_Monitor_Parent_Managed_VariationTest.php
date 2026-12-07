<?php
/**
 * Unit tests for the waitlist stock monitor on variable products whose
 * variations follow the parent's stock ("Manage stock" on at product level).
 *
 * WooCommerce fires its stock hooks for the PARENT only on such a restock and
 * copies the new status to the children with a plain meta update (no hook),
 * so the monitor has to look up the waiting variations itself.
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

if ( ! class_exists( 'Stock_Monitor_Stock_Mode_Product' ) ) {
	/**
	 * Product double with a settable type, stock status and stock mode.
	 */
	class Stock_Monitor_Stock_Mode_Product extends Waitlist_Test_Product {
		/** @var string */
		public $stock_status = 'outofstock';
		/** @var bool|string true, false or 'parent' (as WC_Product_Variation returns it). */
		public $manage_stock = false;

		public function get_stock_status() {
			return $this->stock_status;
		}
		public function get_manage_stock( $context = 'view' ) {
			return $this->manage_stock;
		}
		public function get_image_id() {
			return 0;
		}
		public function get_stock_quantity() {
			return 5;
		}
	}
}

if ( ! class_exists( 'Stock_Monitor_Rows_WPDB' ) ) {
	/**
	 * $wpdb double holding real rows of the plugin's local waitlist table, so
	 * each query is answered for the product / variation it asks about.
	 */
	class Stock_Monitor_Rows_WPDB {
		/** @var string */
		public $prefix = 'wp_';
		/** @var array<int, array> Rows keyed by id. */
		public $rows = array();

		public function add_row( int $id, int $product_id, int $variation_id, string $status = 'pending' ): void {
			$this->rows[ $id ] = array(
				'id'             => $id,
				'product_id'     => $product_id,
				'variation_id'   => $variation_id,
				'customer_email' => 'shopper' . $id . '@example.com',
				'status'         => $status,
			);
		}

		/** Fills %d / %s placeholders in order, like $wpdb->prepare(). */
		public function prepare( $query, ...$args ) {
			if ( 1 === count( $args ) && is_array( $args[0] ) ) {
				$args = $args[0];
			}
			return preg_replace_callback(
				'/%[ds]/',
				static function ( $match ) use ( &$args ) {
					$value = array_shift( $args );
					return '%d' === $match[0] ? (string) (int) $value : "'" . $value . "'";
				},
				$query
			);
		}

		/** Rows matching the product / variation / status named in the query. */
		private function matching( string $query ): array {
			$product_id   = preg_match( '/product_id = (\d+)/', $query, $m ) ? (int) $m[1] : null;
			$variation_id = preg_match( '/variation_id = (\d+)/', $query, $m ) ? (int) $m[1] : null;
			$statuses     = array();
			foreach ( array( 'pending', 'notified' ) as $status ) {
				if ( false !== strpos( $query, "'" . $status . "'" ) ) {
					$statuses[] = $status;
				}
			}

			$found = array();
			foreach ( $this->rows as $row ) {
				if ( null !== $product_id && $row['product_id'] !== $product_id ) {
					continue;
				}
				if ( null !== $variation_id && $row['variation_id'] !== $variation_id ) {
					continue;
				}
				if ( false !== strpos( $query, 'variation_id <> 0' ) && 0 === $row['variation_id'] ) {
					continue;
				}
				if ( ! in_array( $row['status'], $statuses, true ) ) {
					continue;
				}
				$found[] = $row;
			}
			return $found;
		}

		public function get_var( $query ) {
			return count( $this->matching( $query ) );
		}

		public function get_results( $query, $output = null ) {
			return $this->matching( $query );
		}

		public function get_col( $query ) {
			$ids = array();
			foreach ( $this->matching( $query ) as $row ) {
				$ids[ $row['variation_id'] ] = (string) $row['variation_id'];
			}
			return array_values( $ids );
		}

		/** Applies the mark-as-notified UPDATE; the DELETE of old rows is a no-op here. */
		public function query( $query ) {
			if ( 0 === strpos( ltrim( $query ), 'UPDATE' ) && preg_match( '/id IN \(([^)]*)\)/', $query, $m ) ) {
				foreach ( array_map( 'intval', explode( ',', $m[1] ) ) as $id ) {
					if ( isset( $this->rows[ $id ] ) ) {
						$this->rows[ $id ]['status'] = 'notified';
					}
				}
			}
			return 1;
		}
	}
}

require_once __DIR__ . '/../../inc/services/waitlist/class-stock-monitor.php';

/**
 * @covers \StoreDash\Services\Waitlist\Stock_Monitor
 */
class Stock_Monitor_Parent_Managed_VariationTest extends TestCase {

	const PARENT_ID          = 50;
	const INHERITING_ID      = 51;
	const OTHER_INHERITING   = 52;
	const OWN_STOCK_ID       = 53;
	const NOT_WAITLISTED_ID  = 54;
	const FOREIGN_VARIATION  = 61;
	const FOREIGN_PARENT_ID  = 60;

	/** @var Stock_Monitor_Rows_WPDB */
	private $db;

	/** @var mixed */
	private $previous_wpdb;

	/** @var array */
	private $previous_products;

	/** @var Stock_Monitor */
	private $monitor;

	/** @var Stock_Monitor_Stock_Mode_Product */
	private $parent;

	protected function setUp(): void {
		Optin_Test_WP::reset();
		$GLOBALS['__seo_options']['woodash_store_id']       = 77;
		$GLOBALS['__seo_options']['woodash_webhook_secret'] = 'secret';
		$GLOBALS['__test_post_meta'][ self::PARENT_ID ]     = array( '_stock_status' => 'outofstock' );

		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
		$this->db            = new Stock_Monitor_Rows_WPDB();
		$GLOBALS['wpdb']     = $this->db;

		$this->previous_products = $GLOBALS['__test_products'] ?? array();

		// Variable product with "Manage stock" on at product level.
		$this->parent               = new Stock_Monitor_Stock_Mode_Product( self::PARENT_ID );
		$this->parent->type         = 'variable';
		$this->parent->manage_stock = true;

		$GLOBALS['__test_products'] = array(
			self::PARENT_ID         => $this->parent,
			self::INHERITING_ID     => $this->variation( self::INHERITING_ID, self::PARENT_ID, 'parent' ),
			self::OTHER_INHERITING  => $this->variation( self::OTHER_INHERITING, self::PARENT_ID, 'parent' ),
			self::OWN_STOCK_ID      => $this->variation( self::OWN_STOCK_ID, self::PARENT_ID, true ),
			self::NOT_WAITLISTED_ID => $this->variation( self::NOT_WAITLISTED_ID, self::PARENT_ID, 'parent' ),
			self::FOREIGN_VARIATION => $this->variation( self::FOREIGN_VARIATION, self::FOREIGN_PARENT_ID, 'parent' ),
		);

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
		$GLOBALS['wpdb']            = $this->previous_wpdb;
		$GLOBALS['__test_products'] = $this->previous_products;
		unset( $GLOBALS['__test_post_meta'][ self::PARENT_ID ] );
	}

	/**
	 * @param int         $id           Variation id.
	 * @param int         $parent_id    Parent product id.
	 * @param bool|string $manage_stock 'parent' when the variation follows the parent's stock.
	 */
	private function variation( int $id, int $parent_id, $manage_stock ): Stock_Monitor_Stock_Mode_Product {
		$variation               = new Stock_Monitor_Stock_Mode_Product( $id );
		$variation->type         = 'variation';
		$variation->parent_id    = $parent_id;
		$variation->manage_stock = $manage_stock;
		return $variation;
	}

	/** Product edit / REST update of the parent: set_stock then set_stock_status inside save(). */
	private function restock_parent(): void {
		$this->parent->stock_status = 'instock';
		$this->monitor->track_stock_status_before_save( $this->parent, null );
		$this->monitor->handle_stock_change( $this->parent );
		$this->monitor->handle_stock_status_change( self::PARENT_ID, 'instock', $this->parent );
	}

	/** Product / variation id pairs of every `waitlist.stock_available` POST, in send order. */
	private function notified_targets(): array {
		$found = array();
		foreach ( Optin_Test_WP::$posts as $post ) {
			$decoded = json_decode( (string) $post['args']['body'], true );
			if ( is_array( $decoded ) && 'waitlist.stock_available' === ( $decoded['event'] ?? null ) ) {
				$found[] = array( $decoded['data']['product_id'], $decoded['data']['variation_id'] );
			}
		}
		return $found;
	}

	public function test_parent_restock_notifies_the_waiting_variation(): void {
		$this->db->add_row( 1, self::PARENT_ID, self::INHERITING_ID );

		$this->restock_parent();

		$this->assertSame(
			array( array( self::PARENT_ID, self::INHERITING_ID ) ),
			$this->notified_targets(),
			'a shopper waiting for a variation that follows the parent stock must be notified when the parent is restocked'
		);
		$this->assertSame( 'notified', $this->db->rows[1]['status'] );
	}

	public function test_each_waiting_variation_is_notified_once_with_its_own_rows(): void {
		$this->db->add_row( 1, self::PARENT_ID, self::INHERITING_ID );
		$this->db->add_row( 2, self::PARENT_ID, self::INHERITING_ID );
		$this->db->add_row( 3, self::PARENT_ID, self::OTHER_INHERITING );

		$this->restock_parent();

		$this->assertSame(
			array(
				array( self::PARENT_ID, self::INHERITING_ID ),
				array( self::PARENT_ID, self::OTHER_INHERITING ),
			),
			$this->notified_targets()
		);

		$first = json_decode( (string) Optin_Test_WP::$posts[0]['args']['body'], true );
		$this->assertSame( 2, $first['data']['entry_count'] );
		$this->assertSame( array( 1, 2 ), array_column( $first['data']['waitlist_entries'], 'id' ) );
	}

	/** Rows on the parent itself keep going out, before the variations. */
	public function test_parent_level_rows_are_still_notified(): void {
		$this->db->add_row( 1, self::PARENT_ID, 0 );
		$this->db->add_row( 2, self::PARENT_ID, self::INHERITING_ID );

		$this->restock_parent();

		$this->assertSame(
			array(
				array( self::PARENT_ID, null ),
				array( self::PARENT_ID, self::INHERITING_ID ),
			),
			$this->notified_targets()
		);
	}

	/** A variation with its own stock is restocked by its own hooks, not the parent's. */
	public function test_variation_with_its_own_stock_is_left_alone(): void {
		$this->db->add_row( 1, self::PARENT_ID, self::OWN_STOCK_ID );

		$this->restock_parent();

		$this->assertSame( array(), $this->notified_targets() );
		$this->assertSame( 'pending', $this->db->rows[1]['status'] );
	}

	public function test_variation_nobody_waits_for_sends_nothing(): void {
		$this->restock_parent();

		$this->assertSame( array(), $this->notified_targets() );
	}

	/** A row whose variation belongs to another product is never sent under this one. */
	public function test_row_pointing_at_another_products_variation_is_skipped(): void {
		$this->db->add_row( 1, self::PARENT_ID, self::FOREIGN_VARIATION );

		$this->restock_parent();

		$this->assertSame( array(), $this->notified_targets() );
	}

	public function test_deleted_variation_is_skipped(): void {
		$this->db->add_row( 1, self::PARENT_ID, 999 );

		$this->restock_parent();

		$this->assertSame( array(), $this->notified_targets() );
	}

	/** Variable product without product-level stock: its variations fire their own hooks. */
	public function test_parent_that_does_not_manage_stock_does_not_fan_out(): void {
		$this->parent->manage_stock = false;
		$this->db->add_row( 1, self::PARENT_ID, self::INHERITING_ID );

		$this->restock_parent();

		$this->assertSame( array(), $this->notified_targets() );
	}

	public function test_parent_going_out_of_stock_sends_nothing(): void {
		$GLOBALS['__test_post_meta'][ self::PARENT_ID ]['_stock_status'] = 'instock';
		$this->db->add_row( 1, self::PARENT_ID, self::INHERITING_ID );

		$this->parent->stock_status = 'outofstock';
		$this->monitor->track_stock_status_before_save( $this->parent, null );
		$this->monitor->handle_stock_change( $this->parent );
		$this->monitor->handle_stock_status_change( self::PARENT_ID, 'outofstock', $this->parent );

		$this->assertSame( array(), $this->notified_targets() );
	}

	/** The parent is saved twice in one request: the variations are not sent again. */
	public function test_second_parent_restock_event_in_one_request_stays_quiet(): void {
		$this->db->add_row( 1, self::PARENT_ID, self::INHERITING_ID );

		$this->restock_parent();
		$this->restock_parent();

		$this->assertCount( 1, $this->notified_targets() );
	}

	/**
	 * The variation is saved later in the same request and fires its own
	 * restock hooks: it was already sent with the parent, so nothing more goes out.
	 */
	public function test_variation_own_event_after_the_parent_restock_stays_quiet(): void {
		$this->db->add_row( 1, self::PARENT_ID, self::INHERITING_ID );
		$GLOBALS['__test_post_meta'][ self::INHERITING_ID ] = array( '_stock_status' => 'outofstock' );
		$variation = $GLOBALS['__test_products'][ self::INHERITING_ID ];

		$this->restock_parent();

		$variation->stock_status = 'instock';
		$this->monitor->track_stock_status_before_save( $variation, null );
		$this->monitor->handle_stock_change( $variation );
		$this->monitor->handle_stock_status_change( self::INHERITING_ID, 'instock', $variation );
		unset( $GLOBALS['__test_post_meta'][ self::INHERITING_ID ] );

		$this->assertCount( 1, $this->notified_targets() );
	}

	/** Status-only path (bulk edit: set_stock before save(), then set_stock_status). */
	public function test_status_only_parent_restock_notifies_the_waiting_variation(): void {
		$this->db->add_row( 1, self::PARENT_ID, self::INHERITING_ID );

		$this->monitor->handle_stock_change( $this->parent );
		$this->parent->stock_status = 'instock';
		$this->monitor->track_stock_status_before_save( $this->parent, null );
		$this->monitor->handle_stock_status_change( self::PARENT_ID, 'instock', $this->parent );

		$this->assertSame(
			array( array( self::PARENT_ID, self::INHERITING_ID ) ),
			$this->notified_targets()
		);
	}
}
