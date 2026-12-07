<?php
/**
 * FBT_Data — the single reader of a product's bundle meta.
 *
 * Three things here decide money or access:
 *   - discount():              the percent the cart turns into a price.
 *   - allowed_companion_ids(): which product ids may be added at that
 *                              discount (AJAX and Store API paths).
 *   - the private decode_ids() (through has_bundle_meta()): which stored
 *     shapes count as a bundle at all.
 *
 * bundle() is the shape the product-page widget renders from.
 *
 * @package StoreDash\Tests\FBT
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Services\FBT\FBT_Data;

require_once __DIR__ . '/fbt-stubs.php';

class FBT_DataTest extends TestCase {

	const MAIN_ID = 10;

	protected function setUp(): void {
		$GLOBALS['__fbt_meta']      = array();
		$GLOBALS['__fbt_meta_rows'] = array();
		$GLOBALS['__fbt_products']  = array();
		FBT_Data::flush_cache();
	}

	protected function tearDown(): void {
		$GLOBALS['__fbt_meta']      = array();
		$GLOBALS['__fbt_meta_rows'] = array();
		$GLOBALS['__fbt_products']  = array();
		FBT_Data::flush_cache();
	}

	/**
	 * Store one meta value on the main product.
	 *
	 * @param string $key   Full meta key.
	 * @param mixed  $value Value.
	 */
	private function set_meta( string $key, $value ): void {
		$GLOBALS['__fbt_meta'][ self::MAIN_ID ][ $key ] = $value;
	}

	/**
	 * Register a purchasable simple product.
	 *
	 * @param int $id Product id.
	 * @return FBT_Test_Product
	 */
	private function product( int $id ): FBT_Test_Product {
		$product                          = new FBT_Test_Product( $id );
		$product->fbt_name                = 'Product ' . $id;
		$GLOBALS['__fbt_products'][ $id ] = $product;

		return $product;
	}

	// --- meta() --------------------------------------------------------------.

	public function test_meta_prefers_the_storedash_key_over_the_wp_clever_key(): void {
		$this->set_meta( 'storedash_fbt_before_text', 'Ours' );
		$this->set_meta( 'woobt_before_text', 'Theirs' );

		$this->assertSame( 'Ours', FBT_Data::meta( self::MAIN_ID, 'before_text' ) );
	}

	public function test_meta_falls_back_to_the_wp_clever_key(): void {
		$this->set_meta( 'woobt_before_text', 'Theirs' );

		$this->assertSame( 'Theirs', FBT_Data::meta( self::MAIN_ID, 'before_text' ) );
	}

	public function test_meta_is_an_empty_string_when_neither_key_exists(): void {
		$this->assertSame( '', FBT_Data::meta( self::MAIN_ID, 'before_text' ) );
	}

	public function test_meta_returns_the_most_recent_of_duplicate_rows(): void {
		$GLOBALS['__fbt_meta_rows'][ self::MAIN_ID ]['storedash_fbt_discount'] = array( '5', '20' );

		$this->assertSame( '20', FBT_Data::meta( self::MAIN_ID, 'discount' ) );
		$this->assertSame( 20.0, FBT_Data::discount( self::MAIN_ID ) );
	}

	// --- discount() ----------------------------------------------------------.

	/**
	 * @dataProvider discounts
	 *
	 * @param mixed $stored   Stored `storedash_fbt_discount` (null = no meta).
	 * @param float $expected Discount percent the cart will use.
	 */
	public function test_discount_is_clamped( $stored, float $expected ): void {
		if ( null !== $stored ) {
			$this->set_meta( 'storedash_fbt_discount', $stored );
		}

		$this->assertSame( $expected, FBT_Data::discount( self::MAIN_ID ) );
	}

	public function discounts(): array {
		return array(
			'no meta'             => array( null, 0.0 ),
			'empty string'        => array( '', 0.0 ),
			'zero'                => array( '0', 0.0 ),
			'negative'            => array( '-5', 0.0 ),
			'above 100'           => array( '150', 0.0 ),
			'just above 100'      => array( '100.01', 0.0 ),
			'not a number'        => array( 'abc', 0.0 ),
			'whole percent'       => array( '10', 10.0 ),
			'fractional percent'  => array( '12.5', 12.5 ),
			'stored as a number'  => array( 15, 15.0 ),
			'smallest fraction'   => array( '0.5', 0.5 ),
			'just below 100'      => array( '99.99', 99.99 ),
			// Accepted by the clamp today, though the cart never charges 0:
			// "0% left to pay" is not a price it acts on (see the cart suites).
			// Whether 100 should mean "free" or be refused is an open product
			// decision; this pins the current clamp until it is made.
			'exactly 100'         => array( '100', 100.0 ),
			'number with % sign'  => array( '10%', 10.0 ),
		);
	}

	public function test_discount_falls_back_to_the_wp_clever_key(): void {
		$this->set_meta( 'woobt_discount', '7' );

		$this->assertSame( 7.0, FBT_Data::discount( self::MAIN_ID ) );
	}

	public function test_storedash_discount_wins_over_the_wp_clever_one(): void {
		$this->set_meta( 'storedash_fbt_discount', '10' );
		$this->set_meta( 'woobt_discount', '50' );

		$this->assertSame( 10.0, FBT_Data::discount( self::MAIN_ID ) );
	}

	public function test_storedash_discount_of_zero_switches_off_a_wp_clever_discount(): void {
		// A stored "0" is a real row: it is used, not skipped in favour of woobt_.
		$this->set_meta( 'storedash_fbt_discount', '0' );
		$this->set_meta( 'woobt_discount', '50' );

		$this->assertSame( 0.0, FBT_Data::discount( self::MAIN_ID ) );
	}

	// --- has_bundle_meta() (the private decode_ids()) -------------------------.

	/**
	 * @dataProvider id_shapes
	 *
	 * @param mixed $stored   Stored `storedash_fbt_ids`.
	 * @param bool  $expected Whether it counts as a bundle.
	 */
	public function test_which_stored_id_shapes_count_as_a_bundle( $stored, bool $expected ): void {
		$this->set_meta( 'storedash_fbt_ids', $stored );

		$this->assertSame( $expected, FBT_Data::has_bundle_meta( self::MAIN_ID ) );
	}

	public function id_shapes(): array {
		$object    = new stdClass();
		$object->a = array( 'id' => '5' );

		return array(
			'empty string'            => array( '', false ),
			'empty JSON list'         => array( '[]', false ),
			'empty JSON object'       => array( '{}', false ),
			'empty array'             => array( array(), false ),
			'WP Clever CSV'           => array( '12/100%/1', false ),
			'JSON scalar'             => array( '5', false ),
			'plain text'              => array( 'not json', false ),
			'JSON list string'        => array( '[{"id":5}]', true ),
			'JSON keyed-object string' => array( '{"a":{"id":"5","variation_id":"7"}}', true ),
			'array of entries'        => array( array( array( 'id' => 5 ) ), true ),
			'WP Clever keyed array'   => array( array( 'abc1' => array( 'id' => '5' ) ), true ),
			'object'                  => array( $object, true ),
		);
	}

	public function test_product_without_ids_meta_has_no_bundle(): void {
		$this->assertFalse( FBT_Data::has_bundle_meta( self::MAIN_ID ) );
	}

	public function test_bundle_ids_fall_back_to_the_wp_clever_key(): void {
		$this->set_meta( 'woobt_ids', '{"a":{"id":"5","variation_id":"7"}}' );

		$this->assertTrue( FBT_Data::has_bundle_meta( self::MAIN_ID ) );
		$this->assertSame( array( 5, 7 ), FBT_Data::allowed_companion_ids( self::MAIN_ID ) );
	}

	// --- allowed_companion_ids() ---------------------------------------------.

	public function test_allowed_ids_are_integers_even_when_stored_as_strings(): void {
		$this->set_meta(
			'storedash_fbt_ids',
			array(
				array( 'id' => '5' ),
				array( 'id' => '8' ),
			)
		);

		$this->assertSame( array( 5, 8 ), FBT_Data::allowed_companion_ids( self::MAIN_ID ) );
	}

	public function test_allowed_ids_include_both_the_product_and_its_variation(): void {
		$this->set_meta(
			'storedash_fbt_ids',
			array(
				array(
					'id'           => 5,
					'variation_id' => 7,
				),
				array( 'id' => 8 ),
			)
		);

		$this->assertSame( array( 5, 7, 8 ), FBT_Data::allowed_companion_ids( self::MAIN_ID ) );
	}

	public function test_allowed_ids_are_deduplicated_and_reindexed(): void {
		$this->set_meta(
			'storedash_fbt_ids',
			array(
				array(
					'id'           => 5,
					'variation_id' => 7,
				),
				array(
					'id'           => 5,
					'variation_id' => 9,
				),
				array( 'id' => 7 ),
			)
		);

		$this->assertSame( array( 5, 7, 9 ), FBT_Data::allowed_companion_ids( self::MAIN_ID ) );
	}

	public function test_entries_without_a_usable_id_allow_nothing(): void {
		$this->set_meta(
			'storedash_fbt_ids',
			array(
				array( 'qty' => 2 ),
				array( 'id' => 0 ),
				array( 'id' => 'abc' ),
				array( 'id' => -4 ),
				12,
				'34',
			)
		);

		$this->assertSame( array(), FBT_Data::allowed_companion_ids( self::MAIN_ID ) );
	}

	public function test_object_entries_are_read_like_arrays(): void {
		$entry               = new stdClass();
		$entry->id           = '5';
		$entry->variation_id = '7';

		$this->set_meta( 'storedash_fbt_ids', array( $entry ) );

		$this->assertSame( array( 5, 7 ), FBT_Data::allowed_companion_ids( self::MAIN_ID ) );
	}

	public function test_undecodable_csv_allows_nothing(): void {
		$this->set_meta( 'storedash_fbt_ids', '12/100%/1,15/100%/1' );

		$this->assertSame( array(), FBT_Data::allowed_companion_ids( self::MAIN_ID ) );
	}

	public function test_product_without_bundle_meta_allows_nothing(): void {
		$this->assertSame( array(), FBT_Data::allowed_companion_ids( self::MAIN_ID ) );
	}

	public function test_another_products_bundle_is_never_read(): void {
		$GLOBALS['__fbt_meta'][99]['storedash_fbt_ids']      = array( array( 'id' => 5 ) );
		$GLOBALS['__fbt_meta'][99]['storedash_fbt_discount'] = '50';

		$this->assertSame( array(), FBT_Data::allowed_companion_ids( self::MAIN_ID ) );
		$this->assertSame( 0.0, FBT_Data::discount( self::MAIN_ID ) );
	}

	// --- bundle() --------------------------------------------------------------.

	public function test_bundle_shape(): void {
		$first  = $this->product( 5 );
		$second = $this->product( 8 );

		$this->set_meta(
			'storedash_fbt_ids',
			array(
				array( 'id' => '5' ),
				array(
					'id'  => 8,
					'qty' => '3',
				),
			)
		);
		$this->set_meta( 'storedash_fbt_discount', '12.5' );
		$this->set_meta( 'storedash_fbt_before_text', 'Goes well with' );

		$bundle = FBT_Data::bundle( self::MAIN_ID );

		$this->assertSame(
			array(
				'items'       => array(
					array(
						'product'      => $first,
						'product_id'   => 5,
						'variation_id' => 0,
						'qty'          => 1,
						'checked'      => true,
					),
					array(
						'product'      => $second,
						'product_id'   => 8,
						'variation_id' => 0,
						'qty'          => 3,
						'checked'      => true,
					),
				),
				'before_text' => 'Goes well with',
				'checked_all' => true,
				'discount'    => 12.5,
			),
			$bundle
		);
	}

	public function test_bundle_is_null_without_ids_meta(): void {
		$this->assertNull( FBT_Data::bundle( self::MAIN_ID ) );
	}

	public function test_bundle_without_a_discount_has_discount_zero(): void {
		$this->product( 5 );
		$this->set_meta( 'storedash_fbt_ids', array( array( 'id' => 5 ) ) );

		$bundle = FBT_Data::bundle( self::MAIN_ID );

		$this->assertSame( 0.0, $bundle['discount'] );
		$this->assertSame( '', $bundle['before_text'] );
	}

	public function test_checked_all_off_leaves_companions_unticked(): void {
		$this->product( 5 );
		$this->set_meta( 'storedash_fbt_ids', array( array( 'id' => 5 ) ) );
		$this->set_meta( 'storedash_fbt_checked_all', 'off' );

		$bundle = FBT_Data::bundle( self::MAIN_ID );

		$this->assertFalse( $bundle['checked_all'] );
		$this->assertFalse( $bundle['items'][0]['checked'] );
	}

	public function test_stored_variation_is_the_product_the_bundle_shows(): void {
		$parent                         = $this->product( 5 );
		$parent->type                   = 'variable';
		$variation                      = new FBT_Test_Variation( 7, 5 );
		$GLOBALS['__fbt_products'][7] = $variation;

		$this->set_meta(
			'storedash_fbt_ids',
			array(
				array(
					'id'           => 5,
					'variation_id' => 7,
				),
			)
		);

		$bundle = FBT_Data::bundle( self::MAIN_ID );

		$this->assertSame( $variation, $bundle['items'][0]['product'] );
		$this->assertSame( 5, $bundle['items'][0]['product_id'] );
		$this->assertSame( 7, $bundle['items'][0]['variation_id'] );
	}

	public function test_quantity_defaults_to_one(): void {
		$this->product( 5 );
		$this->product( 6 );
		$this->product( 7 );
		$this->set_meta(
			'storedash_fbt_ids',
			array(
				array(
					'id'  => 5,
					'qty' => 0,
				),
				array(
					'id'  => 6,
					'qty' => -2,
				),
				array(
					'id'  => 7,
					'qty' => 'abc',
				),
			)
		);

		$bundle = FBT_Data::bundle( self::MAIN_ID );

		$this->assertSame( array( 1, 1, 1 ), array_column( $bundle['items'], 'qty' ) );
	}

	public function test_companions_that_cannot_be_shown_are_left_out(): void {
		$this->product( 5 );
		$this->product( 6 )->fbt_purchasable = false;
		$this->product( self::MAIN_ID );

		$this->set_meta(
			'storedash_fbt_ids',
			array(
				array( 'id' => self::MAIN_ID ), // The main product itself.
				array( 'id' => 6 ),             // Not purchasable.
				array( 'id' => 404 ),           // Deleted product.
				array( 'qty' => 2 ),            // No id.
				'12',                           // Not an entry.
				array( 'id' => 5 ),
			)
		);

		$bundle = FBT_Data::bundle( self::MAIN_ID );

		$this->assertSame( array( 5 ), array_column( $bundle['items'], 'product_id' ) );
	}

	public function test_out_of_stock_companion_stays_in_the_bundle(): void {
		// Stock is the renderer's concern (shown, disabled) — not filtered here.
		$this->product( 5 )->fbt_in_stock = false;
		$this->set_meta( 'storedash_fbt_ids', array( array( 'id' => 5 ) ) );

		$this->assertCount( 1, FBT_Data::bundle( self::MAIN_ID )['items'] );
	}

	public function test_bundle_is_null_when_no_companion_can_be_shown(): void {
		$this->product( 6 )->fbt_purchasable = false;
		$this->set_meta( 'storedash_fbt_ids', array( array( 'id' => 6 ), array( 'id' => 404 ) ) );

		$this->assertNull( FBT_Data::bundle( self::MAIN_ID ) );
	}

	public function test_bundle_is_read_once_per_request_until_the_cache_is_flushed(): void {
		$this->product( 5 );
		$this->set_meta( 'storedash_fbt_ids', array( array( 'id' => 5 ) ) );
		$this->set_meta( 'storedash_fbt_discount', '10' );

		$first = FBT_Data::bundle( self::MAIN_ID );

		$this->set_meta( 'storedash_fbt_discount', '20' );
		$this->assertSame( $first, FBT_Data::bundle( self::MAIN_ID ), 'Second read in the same request comes from the cache.' );

		FBT_Data::flush_cache();
		$this->assertSame( 20.0, FBT_Data::bundle( self::MAIN_ID )['discount'] );
	}

	public function test_discount_and_allowed_ids_are_never_cached(): void {
		// The cart handler reads these on submit: they must see the stored value.
		$this->product( 5 );
		$this->set_meta( 'storedash_fbt_ids', array( array( 'id' => 5 ) ) );
		$this->set_meta( 'storedash_fbt_discount', '10' );
		FBT_Data::bundle( self::MAIN_ID );

		$this->set_meta( 'storedash_fbt_discount', '20' );
		$this->set_meta( 'storedash_fbt_ids', array( array( 'id' => 8 ) ) );

		$this->assertSame( 20.0, FBT_Data::discount( self::MAIN_ID ) );
		$this->assertSame( array( 8 ), FBT_Data::allowed_companion_ids( self::MAIN_ID ) );
	}
}
