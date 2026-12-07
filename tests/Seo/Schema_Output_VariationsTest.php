<?php
/**
 * Schema_Output: attribute names of a variable product's variations in the
 * JSON-LD (`hasVariant[]` name / color / size).
 *
 * A variation stores a taxonomy attribute as the term slug; the JSON-LD
 * shows the term name. The names of the terms assigned to the parent product
 * are already in WordPress's object-term cache on a product page, so they
 * are read from there — one get_term_by() lookup per value is only the
 * fallback for a slug the parent does not carry. The output is the same
 * either way; these tests pin it for taxonomy attributes, custom attributes,
 * unknown terms and unregistered taxonomies.
 *
 * Every test runs in its own PHP process: the fixtures define WordPress
 * conditionals and term functions that must not leak into the other suites.
 *
 * @package StoreDash\Tests\Seo
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Seo\Engine\Head_Renderer;
use StoreDash\Seo\Engine\Meta_Reader;
use StoreDash\Seo\Engine\Schema_Output;
use StoreDash\Seo\Settings;

require_once __DIR__ . '/seo-stubs.php';

/**
 * @covers \StoreDash\Seo\Engine\Schema_Output
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class Schema_Output_VariationsTest extends TestCase {

	const PARENT = 70;

	protected function setUp(): void {
		require_once __DIR__ . '/fixtures/product-term-stubs.php';
		require_once __DIR__ . '/fixtures/head-renderer-main-query-stubs.php';
		$GLOBALS['__seo_is_404']     = false;
		$GLOBALS['__seo_query_vars'] = array();
		$GLOBALS['__seo_options']    = array();
		$GLOBALS['__test_products']  = array();

		$post             = new \WP_Post();
		$post->ID         = self::PARENT;
		$post->post_type  = 'product';
		$post->post_title = 'Shirt';

		$GLOBALS['__hr']['posts'][ self::PARENT ] = $post;
		$GLOBALS['__hr']['is_product']            = true;
		$GLOBALS['__hr']['queried']               = $post;

		// Registered attribute taxonomies. `pa_material` is NOT registered.
		$GLOBALS['__terms']['taxonomies'] = array( 'pa_color', 'pa_size' );
		// Every term that exists in the store.
		$GLOBALS['__terms']['by_slug'] = array(
			'pa_color' => array(
				'red'   => seo_test_term( 'red', 'Red' ),
				'blue'  => seo_test_term( 'blue', 'Blue &amp; White' ),
				'green' => seo_test_term( 'green', 'Green' ),
			),
			'pa_size'  => array(
				's' => seo_test_term( 's', 'Small' ),
				'l' => seo_test_term( 'l', 'Large' ),
			),
		);
		// The terms assigned to the parent product (what the main query primed).
		$GLOBALS['__terms']['object_terms'][ self::PARENT ] = array(
			'pa_color' => array( $GLOBALS['__terms']['by_slug']['pa_color']['red'], $GLOBALS['__terms']['by_slug']['pa_color']['blue'] ),
			'pa_size'  => array( $GLOBALS['__terms']['by_slug']['pa_size']['s'], $GLOBALS['__terms']['by_slug']['pa_size']['l'] ),
		);
	}

	/**
	 * Register the parent with these variations (ID => attributes | Seo_Test_Variation).
	 */
	private function product( array $variations ): void {
		$parent           = new \Seo_Test_Variable_Product();
		$parent->id       = self::PARENT;
		$parent->children = array_keys( $variations );

		$GLOBALS['__test_products'][ self::PARENT ] = $parent;
		foreach ( $variations as $id => $variation ) {
			$GLOBALS['__test_products'][ $id ] = $variation instanceof \Seo_Test_Variation ? $variation : new \Seo_Test_Variation( $id, $variation );
		}
	}

	private function output(): Schema_Output {
		$renderer = new Head_Renderer(
			new Meta_Reader(
				static function ( $id ) {
					return array();
				}
			),
			Settings::normalize( array() )
		);
		return new Schema_Output( $renderer, array() );
	}

	/**
	 * Variation ID => attributes, as handed to the JSON-LD builder.
	 */
	private function attributes(): array {
		$ctx = $this->output()->collect_context();
		$out = array();
		foreach ( $ctx['product']['variations'] as $variation ) {
			$out[ $variation['id'] ] = $variation['attributes'];
		}
		return $out;
	}

	/**
	 * The printed `hasVariant[]`: [ name, color, size ] per variation.
	 */
	private function printed_variants(): array {
		$out = array();
		foreach ( $this->output()->pieces() as $piece ) {
			if ( 'ProductGroup' !== $piece['@type'] ) {
				continue;
			}
			foreach ( $piece['hasVariant'] as $variant ) {
				$out[] = array( $variant['name'], isset( $variant['color'] ) ? $variant['color'] : null, isset( $variant['size'] ) ? $variant['size'] : null );
			}
		}
		return $out;
	}

	private function lookups(): array {
		return $GLOBALS['__terms']['term_by_calls'];
	}

	public function test_taxonomy_attributes_show_the_term_names(): void {
		$this->product(
			array(
				71 => array( 'pa_color' => 'red', 'pa_size' => 's' ),
				72 => array( 'pa_color' => 'blue', 'pa_size' => 'l' ),
				73 => array( 'pa_color' => 'red', 'pa_size' => 'l' ),
			)
		);

		$this->assertSame(
			array(
				71 => array( 'pa_color' => 'Red', 'pa_size' => 'Small' ),
				72 => array( 'pa_color' => 'Blue & White', 'pa_size' => 'Large' ),
				73 => array( 'pa_color' => 'Red', 'pa_size' => 'Large' ),
			),
			$this->attributes()
		);
		$this->assertSame(
			array(
				array( 'Shirt - Red, Small', 'Red', 'Small' ),
				array( 'Shirt - Blue & White, Large', 'Blue & White', 'Large' ),
				array( 'Shirt - Red, Large', 'Red', 'Large' ),
			),
			$this->printed_variants()
		);
	}

	public function test_names_of_the_parents_own_terms_need_no_term_lookup(): void {
		$this->product(
			array(
				71 => array( 'pa_color' => 'red', 'pa_size' => 's' ),
				72 => array( 'pa_color' => 'blue', 'pa_size' => 'l' ),
			)
		);

		$this->attributes();

		$this->assertSame( array(), $this->lookups(), 'no get_term_by() query per attribute value' );
	}

	public function test_slug_the_parent_does_not_carry_falls_back_to_one_lookup(): void {
		$this->product(
			array(
				71 => array( 'pa_color' => 'green' ),
				72 => array( 'pa_color' => 'green' ),
				73 => array( 'pa_color' => 'red' ),
			)
		);

		$this->assertSame(
			array(
				71 => array( 'pa_color' => 'Green' ),
				72 => array( 'pa_color' => 'Green' ),
				73 => array( 'pa_color' => 'Red' ),
			),
			$this->attributes()
		);
		$this->assertSame( array( array( 'slug', 'green', 'pa_color' ) ), $this->lookups(), 'looked up once, not once per variation' );
	}

	public function test_unknown_term_keeps_the_raw_slug(): void {
		$this->product(
			array(
				71 => array( 'pa_size' => 'xl' ),
				72 => array( 'pa_size' => 'xl' ),
			)
		);

		$this->assertSame(
			array(
				71 => array( 'pa_size' => 'xl' ),
				72 => array( 'pa_size' => 'xl' ),
			),
			$this->attributes()
		);
		$this->assertSame( array( array( 'slug', 'xl', 'pa_size' ) ), $this->lookups() );
	}

	public function test_custom_attributes_and_unregistered_taxonomies_keep_their_value(): void {
		$this->product(
			array(
				71 => array(
					'fit'         => 'Slim Fit',
					'pa_material' => 'wool',
					'pa_color'    => 'red',
				),
			)
		);

		$this->assertSame(
			array(
				71 => array(
					'fit'         => 'Slim Fit',
					'pa_material' => 'wool',
					'pa_color'    => 'Red',
				),
			),
			$this->attributes()
		);
		$this->assertSame( array(), $this->lookups() );
	}

	public function test_any_value_and_priceless_variations_are_left_out(): void {
		$this->product(
			array(
				71 => array( 'pa_color' => '', 'pa_size' => 's' ),
				72 => new \Seo_Test_Variation( 72, array( 'pa_color' => 'red' ), '' ),
			)
		);

		$this->assertSame( array( 71 => array( 'pa_size' => 'Small' ) ), $this->attributes() );
	}

	public function test_parent_without_cached_terms_still_resolves_every_name(): void {
		$GLOBALS['__terms']['object_terms'] = array();
		$this->product(
			array(
				71 => array( 'pa_color' => 'red', 'pa_size' => 's' ),
				72 => array( 'pa_color' => 'blue', 'pa_size' => 's' ),
			)
		);

		$this->assertSame(
			array(
				71 => array( 'pa_color' => 'Red', 'pa_size' => 'Small' ),
				72 => array( 'pa_color' => 'Blue & White', 'pa_size' => 'Small' ),
			),
			$this->attributes()
		);
		$this->assertSame(
			array(
				array( 'slug', 'red', 'pa_color' ),
				array( 'slug', 's', 'pa_size' ),
				array( 'slug', 'blue', 'pa_color' ),
			),
			$this->lookups()
		);
	}

	public function test_full_variation_context_is_unchanged(): void {
		$this->product( array( 71 => array( 'pa_color' => 'blue', 'fit' => 'Slim Fit' ) ) );

		$this->assertSame(
			array(
				array(
					'id'           => 71,
					'sku'          => 'SHIRT-71',
					'gtin'         => '',
					'name'         => '',
					'price'        => '10.00',
					'stock_status' => 'instock',
					'sale_to'      => '',
					'url'          => 'https://shop.test/product/shirt/?variation=71',
					'image'        => '',
					'attributes'   => array(
						'pa_color' => 'Blue & White',
						'fit'      => 'Slim Fit',
					),
				),
			),
			$this->output()->collect_context()['product']['variations']
		);
	}
}
