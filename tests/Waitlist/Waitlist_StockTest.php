<?php
/**
 * Unit tests for Waitlist_Stock: which variations of a variable product get a
 * "notify me" option. Only variations a shopper could actually buy once they
 * are back — enabled (published) ones — count; disabled (private) variations
 * are never offered and never make the form appear.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Services\Waitlist\Waitlist_Stock;

require_once __DIR__ . '/waitlist-stubs.php';
require_once __DIR__ . '/../../inc/services/waitlist/class-waitlist-stock.php';

if ( ! class_exists( 'Waitlist_Stock_Test_Variable' ) ) {
	/**
	 * Variable product double. get_children() returns enabled AND disabled
	 * variations, like WC_Product_Variable::get_children().
	 */
	class Waitlist_Stock_Test_Variable extends WC_Product {
		/** @var string */
		public $type = 'variable';
		/** @var int[] */
		public $children = array();

		public function get_children() {
			return $this->children;
		}
		public function is_in_stock() {
			return true;
		}
	}

	/**
	 * Variation double for the per-variation fallback (no lookup row).
	 */
	class Waitlist_Stock_Test_Variation extends WC_Product {
		/** @var string */
		public $type = 'variation';
		/** @var string */
		public $status = 'publish';
		/** @var bool */
		public $in_stock = false;

		public function get_status() {
			return $this->status;
		}
		public function is_in_stock() {
			return $this->in_stock;
		}
		public function get_name() {
			return 'Variation ' . $this->id;
		}
	}

	/**
	 * Simple product double with a settable stock flag.
	 */
	class Waitlist_Stock_Test_Simple extends WC_Product {
		/** @var bool */
		public $in_stock = true;

		public function is_in_stock() {
			return $this->in_stock;
		}
	}

	/**
	 * $wpdb double modelling the three tables Waitlist_Stock reads.
	 */
	class Waitlist_Stock_Test_WPDB {
		/** @var string */
		public $prefix = 'wp_';
		/** @var string */
		public $posts = 'wp_posts';
		/** @var string */
		public $postmeta = 'wp_postmeta';

		/** @var array<int, string> Variation ID => post status. */
		public $post_statuses = array();
		/** @var array<int, string> Variation ID => stock status in wc_product_meta_lookup. */
		public $lookup = array();
		/** @var array<int, string> Variation ID => value of its `attribute_size` meta. */
		public $sizes = array();

		/** @var int[] IDs bound by the last prepare(). */
		private $ids = array();

		public function prepare( $query, ...$args ) {
			$this->ids = isset( $args[0] ) && is_array( $args[0] ) ? $args[0] : $args;
			return $query;
		}

		public function get_results( $query, $output = null ) {
			$rows = array();

			if ( false !== strpos( $query, $this->postmeta ) ) {
				foreach ( $this->ids as $id ) {
					if ( isset( $this->sizes[ $id ] ) ) {
						$rows[] = (object) array(
							'post_id'    => $id,
							'meta_key'   => 'attribute_size',
							'meta_value' => $this->sizes[ $id ],
						);
					}
				}
				return $rows;
			}

			// Reading the posts table: one row per existing variation, with the
			// lookup stock status when the lookup table has one.
			if ( false !== strpos( $query, $this->posts ) ) {
				foreach ( $this->ids as $id ) {
					if ( isset( $this->post_statuses[ $id ] ) ) {
						$rows[] = (object) array(
							'product_id'   => $id,
							'post_status'  => $this->post_statuses[ $id ],
							'stock_status' => $this->lookup[ $id ] ?? null,
						);
					}
				}
				return $rows;
			}

			// Reading the lookup table alone.
			foreach ( $this->ids as $id ) {
				if ( isset( $this->lookup[ $id ] ) ) {
					$rows[] = (object) array(
						'product_id'   => $id,
						'stock_status' => $this->lookup[ $id ],
					);
				}
			}
			return $rows;
		}
	}
}

/**
 * @covers \StoreDash\Services\Waitlist\Waitlist_Stock
 */
class Waitlist_StockTest extends TestCase {

	const PARENT_ID = 100;

	/** @var Waitlist_Stock_Test_WPDB */
	private $db;

	/** @var mixed */
	private $previous_wpdb;

	/** @var int[] Product IDs registered for wc_get_product() by a test. */
	private $registered = array();

	protected function setUp(): void {
		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
		$this->db            = new Waitlist_Stock_Test_WPDB();
		$GLOBALS['wpdb']     = $this->db;
		Waitlist_Stock::flush();
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->previous_wpdb;
		foreach ( $this->registered as $id ) {
			unset( $GLOBALS['__test_products'][ $id ] );
		}
		Waitlist_Stock::flush();
	}

	/**
	 * Build a variable product from `id => [ post status, lookup stock status|null ]`.
	 * A null stock status means the variation has no lookup-table row.
	 */
	private function variable_product( array $variations ): Waitlist_Stock_Test_Variable {
		$product = new Waitlist_Stock_Test_Variable( self::PARENT_ID );
		foreach ( $variations as $id => $variation ) {
			$product->children[]            = $id;
			$this->db->post_statuses[ $id ] = $variation[0];
			$this->db->sizes[ $id ]         = 'size-' . $id;
			if ( null !== $variation[1] ) {
				$this->db->lookup[ $id ] = $variation[1];
			}
		}
		return $product;
	}

	/** Register a variation object for the wc_get_product() fallback. */
	private function register_variation( int $id, string $status, bool $in_stock ): void {
		$variation                      = new Waitlist_Stock_Test_Variation( $id );
		$variation->status              = $status;
		$variation->in_stock            = $in_stock;
		$GLOBALS['__test_products'][ $id ] = $variation;
		$this->registered[]             = $id;
	}

	private function offered_ids( array $result ): array {
		return array_column( $result['variations'], 'variation_id' );
	}

	public function test_enabled_variations_resolve_as_before(): void {
		$product = $this->variable_product(
			array(
				101 => array( 'publish', 'instock' ),
				102 => array( 'publish', 'outofstock' ),
				103 => array( 'publish', 'onbackorder' ),
				104 => array( 'publish', 'outofstock' ),
			)
		);

		$this->assertSame(
			array(
				'eligible'     => true,
				'is_variable'  => true,
				'all_oos'      => false,
				'variations'   => array(
					array(
						'variation_id' => 102,
						'label'        => 'Size-102',
					),
					array(
						'variation_id' => 104,
						'label'        => 'Size-104',
					),
				),
				'product_id'   => self::PARENT_ID,
				'variation_id' => 0,
			),
			Waitlist_Stock::resolve( $product )
		);
	}

	public function test_all_enabled_variations_out_of_stock_sets_all_oos(): void {
		$product = $this->variable_product(
			array(
				101 => array( 'publish', 'outofstock' ),
				102 => array( 'publish', 'outofstock' ),
			)
		);

		$result = Waitlist_Stock::resolve( $product );

		$this->assertTrue( $result['eligible'] );
		$this->assertTrue( $result['all_oos'] );
		$this->assertSame( array( 101, 102 ), $this->offered_ids( $result ) );
	}

	public function test_fully_in_stock_product_with_a_disabled_out_of_stock_variation_shows_no_form(): void {
		$product = $this->variable_product(
			array(
				101 => array( 'publish', 'instock' ),
				102 => array( 'publish', 'instock' ),
				103 => array( 'private', 'outofstock' ),
			)
		);

		$result = Waitlist_Stock::resolve( $product );

		$this->assertNotContains( 103, $this->offered_ids( $result ), 'a disabled variation must not be offered' );
		$this->assertFalse( $result['eligible'], 'every enabled variation is in stock, so no form' );
		$this->assertSame( array(), $result['variations'] );
	}

	public function test_disabled_variation_is_not_listed_next_to_real_out_of_stock_ones(): void {
		$product = $this->variable_product(
			array(
				101 => array( 'publish', 'outofstock' ),
				102 => array( 'private', 'outofstock' ),
				103 => array( 'publish', 'instock' ),
			)
		);

		$result = Waitlist_Stock::resolve( $product );

		$this->assertTrue( $result['eligible'] );
		$this->assertSame( array( 101 ), $this->offered_ids( $result ) );
		$this->assertFalse( $result['all_oos'] );
	}

	public function test_all_oos_ignores_disabled_variations(): void {
		$product = $this->variable_product(
			array(
				101 => array( 'publish', 'outofstock' ),
				102 => array( 'private', 'instock' ),
			)
		);

		$result = Waitlist_Stock::resolve( $product );

		$this->assertSame( array( 101 ), $this->offered_ids( $result ) );
		$this->assertTrue( $result['all_oos'], 'the only enabled variation is out of stock' );
	}

	public function test_product_with_only_disabled_variations_shows_no_form(): void {
		$product = $this->variable_product(
			array(
				101 => array( 'private', 'outofstock' ),
				102 => array( 'private', 'outofstock' ),
			)
		);

		$result = Waitlist_Stock::resolve( $product );

		$this->assertFalse( $result['eligible'] );
		$this->assertTrue( $result['is_variable'] );
		$this->assertFalse( $result['all_oos'] );
	}

	/** A partially regenerated lookup table must not hide an eligible variation. */
	public function test_enabled_variation_without_a_lookup_row_is_resolved_individually(): void {
		$product = $this->variable_product(
			array(
				101 => array( 'publish', 'instock' ),
				102 => array( 'publish', null ),
				103 => array( 'publish', null ),
			)
		);
		$this->register_variation( 102, 'publish', false );
		$this->register_variation( 103, 'publish', true );

		$result = Waitlist_Stock::resolve( $product );

		$this->assertTrue( $result['eligible'] );
		$this->assertSame( array( 102 ), $this->offered_ids( $result ) );
		$this->assertFalse( $result['all_oos'] );
	}

	public function test_disabled_variation_without_a_lookup_row_is_not_offered(): void {
		$product = $this->variable_product(
			array(
				101 => array( 'publish', 'instock' ),
				102 => array( 'private', null ),
			)
		);
		$this->register_variation( 102, 'private', false );

		$result = Waitlist_Stock::resolve( $product );

		$this->assertFalse( $result['eligible'] );
		$this->assertSame( array(), $result['variations'] );
	}

	public function test_simple_product_follows_its_own_stock(): void {
		$in_stock = new Waitlist_Stock_Test_Simple( 7 );
		$sold_out = new Waitlist_Stock_Test_Simple( 8 );

		$sold_out->in_stock = false;

		$this->assertFalse( Waitlist_Stock::resolve( $in_stock )['eligible'] );
		$this->assertSame(
			array(
				'eligible'     => true,
				'is_variable'  => false,
				'all_oos'      => true,
				'variations'   => array(),
				'product_id'   => 8,
				'variation_id' => 0,
			),
			Waitlist_Stock::resolve( $sold_out )
		);
	}
}
