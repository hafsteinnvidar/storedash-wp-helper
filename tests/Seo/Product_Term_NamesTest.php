<?php
/**
 * Brand and category names of a product, as the `<title>` variables
 * `{brand}` / `{category}` (Head_Renderer) and the JSON-LD `brand` /
 * `category` (Schema_Output) read them.
 *
 * Both must pick the same term by the same rule: the first term of the first
 * registered taxonomy that has one (`product_brand`, then `pwb-brand`, for
 * the brand; `product_cat` for the category), with HTML entities decoded.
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
 * @covers \StoreDash\Seo\Engine\Head_Renderer
 * @covers \StoreDash\Seo\Engine\Schema_Output::collect_context
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class Product_Term_NamesTest extends TestCase {

	const ID = 60;

	protected function setUp(): void {
		require_once __DIR__ . '/fixtures/product-term-stubs.php';
		require_once __DIR__ . '/fixtures/head-renderer-main-query-stubs.php';
		$GLOBALS['__seo_is_404']     = false;
		$GLOBALS['__seo_query_vars'] = array();
		$GLOBALS['__seo_options']    = array();
		$GLOBALS['__test_products']  = array();

		$post             = new \WP_Post();
		$post->ID         = self::ID;
		$post->post_type  = 'product';
		$post->post_title = 'Trail Shoe';

		$product       = new \Head_Renderer_Test_Product();
		$product->id   = self::ID;
		$product->name = 'Trail Shoe';

		$GLOBALS['__hr']['posts'][ self::ID ]   = $post;
		$GLOBALS['__hr']['is_product']          = true;
		$GLOBALS['__hr']['queried']             = $post;
		$GLOBALS['__test_products'][ self::ID ] = $product;

		$GLOBALS['__terms']['taxonomies'] = array( 'product_cat', 'product_brand', 'pwb-brand' );
	}

	private function terms( string $taxonomy, array $names ): void {
		$terms = array();
		foreach ( $names as $slug => $name ) {
			$terms[] = seo_test_term( (string) $slug, $name );
		}
		$GLOBALS['__terms']['object_terms'][ self::ID ][ $taxonomy ] = $terms;
	}

	private function renderer(): Head_Renderer {
		return new Head_Renderer(
			new Meta_Reader(
				static function ( $id ) {
					return array();
				}
			),
			Settings::normalize( array( 'title_template_product' => '{product} {sep} {brand} {sep} {category}' ) )
		);
	}

	/**
	 * [ document title, JSON-LD brand, JSON-LD category ].
	 */
	private function names(): array {
		$renderer = $this->renderer();
		$ctx      = ( new Schema_Output( $renderer, array() ) )->collect_context();
		return array( $renderer->filter_document_title( '' ), $ctx['product']['brand'], $ctx['product']['category'] );
	}

	public function test_first_brand_and_first_category_are_used_in_both_places(): void {
		$this->terms( 'product_brand', array( 'acme' => 'Acme', 'other' => 'Other Brand' ) );
		$this->terms( 'product_cat', array( 'shoes' => 'Shoes', 'sale' => 'Sale' ) );

		$this->assertSame( array( 'Trail Shoe | Acme | Shoes', 'Acme', 'Shoes' ), $this->names() );
	}

	public function test_second_brand_taxonomy_is_the_fallback(): void {
		$this->terms( 'pwb-brand', array( 'peak' => 'Peak' ) );
		$this->terms( 'product_cat', array( 'shoes' => 'Shoes' ) );

		$this->assertSame( array( 'Trail Shoe | Peak | Shoes', 'Peak', 'Shoes' ), $this->names() );
	}

	public function test_first_brand_taxonomy_wins_when_both_have_a_term(): void {
		$this->terms( 'product_brand', array( 'acme' => 'Acme' ) );
		$this->terms( 'pwb-brand', array( 'peak' => 'Peak' ) );

		$this->assertSame( 'Acme', $this->names()[1] );
	}

	public function test_unregistered_taxonomy_is_skipped_even_when_terms_are_cached(): void {
		$GLOBALS['__terms']['taxonomies'] = array( 'product_cat', 'pwb-brand' );
		$this->terms( 'product_brand', array( 'acme' => 'Acme' ) );
		$this->terms( 'pwb-brand', array( 'peak' => 'Peak' ) );

		$this->assertSame( 'Peak', $this->names()[1] );
	}

	public function test_html_entities_in_term_names_are_decoded(): void {
		$this->terms( 'product_brand', array( 'tom-co' => 'Tom &amp; Co' ) );
		$this->terms( 'product_cat', array( 'kids' => 'Kids&#039; shoes' ) );

		list( $title, $brand, $category ) = $this->names();

		$this->assertSame( 'Tom & Co', $brand );
		$this->assertSame( "Kids' shoes", $category );
		// The title filter escapes for HTML output.
		$this->assertSame( 'Trail Shoe | Tom &amp; Co | Kids&#039; shoes', $title );
	}

	public function test_product_without_brand_or_category(): void {
		list( $title, $brand, $category ) = $this->names();

		$this->assertSame( '', $brand );
		$this->assertSame( '', $category );
		$this->assertSame( 'Trail Shoe', $title, 'empty variables and their separators drop out' );
	}

	public function test_an_empty_term_list_counts_as_no_term(): void {
		$GLOBALS['__terms']['object_terms'][ self::ID ]['product_brand'] = array();
		$this->terms( 'pwb-brand', array( 'peak' => 'Peak' ) );

		$this->assertSame( 'Peak', $this->names()[1] );
	}
}
