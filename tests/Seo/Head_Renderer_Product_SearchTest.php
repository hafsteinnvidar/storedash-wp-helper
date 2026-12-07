<?php
/**
 * Head_Renderer on WooCommerce product search results.
 *
 * The product search form sends `?s=…&post_type=product`. WordPress flags
 * that request as the product archive, so WooCommerce's is_shop() is true
 * for it as well. It is a search-results page, not the Shop page: it must
 * not get the Shop page's title, description, canonical or social tags.
 * WordPress keeps its own "Search Results for …" title, prints no canonical,
 * and the page stays noindex.
 *
 * The plain Shop page and its paginated pages are pinned byte for byte so
 * the search rule cannot change them.
 *
 * Every test runs in its own PHP process: the fixtures define global
 * WordPress conditionals (is_shop(), is_search(), …) that must not leak
 * into the other suites.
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
class Head_Renderer_Product_SearchTest extends TestCase {

	const SHOP_ID = 123;

	protected function setUp(): void {
		// Order matters: the is_search() switch must win over the shared fixture's stub.
		require_once __DIR__ . '/fixtures/head-renderer-search-stubs.php';
		require_once __DIR__ . '/fixtures/head-renderer-main-query-stubs.php';
		$GLOBALS['__seo_is_search']  = false;
		$GLOBALS['__seo_is_404']     = false;
		$GLOBALS['__seo_query_vars'] = array();
		$GLOBALS['__seo_options']    = array();
		$GLOBALS['__test_products']  = array();
		$_GET                        = array();

		$shop                                      = new \WP_Post();
		$shop->ID                                  = self::SHOP_ID;
		$shop->post_title                          = 'Shop';
		$shop->post_content                        = '<p>Everything we sell.</p>';
		$GLOBALS['__hr']['posts'][ self::SHOP_ID ] = $shop;
		$GLOBALS['__hr']['is_shop']                = true;
		$GLOBALS['__hr']['shop_page_id']           = self::SHOP_ID;
	}

	private function renderer(): Head_Renderer {
		return new Head_Renderer(
			new Meta_Reader(
				static function ( $id ) {
					return array();
				}
			),
			Settings::normalize( array() )
		);
	}

	private function printed_head( Head_Renderer $renderer ): string {
		ob_start();
		$renderer->print_head();
		return (string) ob_get_clean();
	}

	/* ------------------------------------------------------------------ */
	/* Product search results                                               */
	/* ------------------------------------------------------------------ */

	public function test_product_search_results_are_not_the_shop_page(): void {
		$GLOBALS['__seo_is_search'] = true;

		$this->assertNull( $this->renderer()->context() );
	}

	public function test_product_search_keeps_the_wordpress_search_title(): void {
		$GLOBALS['__seo_is_search'] = true;

		// '' = "no opinion": wp_get_document_title() builds "Search Results for …".
		$this->assertSame( '', $this->renderer()->filter_document_title( '' ) );
	}

	public function test_product_search_prints_no_shop_canonical_or_social_tags(): void {
		$GLOBALS['__seo_is_search'] = true;

		$this->assertSame( '', $this->printed_head( $this->renderer() ) );
	}

	public function test_paged_product_search_prints_no_shop_tags_either(): void {
		$GLOBALS['__seo_is_search']           = true;
		$GLOBALS['__seo_query_vars']['paged'] = 2;
		$renderer                             = $this->renderer();

		$this->assertSame( '', $renderer->filter_document_title( '' ) );
		$this->assertSame( '', $this->printed_head( $renderer ) );
	}

	public function test_product_search_stays_noindex_follow(): void {
		$GLOBALS['__seo_is_search'] = true;

		$this->assertSame(
			array(
				'max-image-preview' => 'large',
				'noindex'           => true,
				'follow'            => true,
			),
			$this->renderer()->filter_wp_robots( array( 'max-image-preview' => 'large' ) )
		);
	}

	public function test_product_search_gets_no_shop_json_ld(): void {
		$GLOBALS['__seo_is_search'] = true;
		$settings                   = Settings::normalize( array() );

		$this->assertSame( array(), ( new Schema_Output( $this->renderer(), $settings ) )->collect_context() );
	}

	public function test_product_search_with_a_deleted_shop_page_still_has_no_context(): void {
		$GLOBALS['__seo_is_search'] = true;
		$GLOBALS['__hr']['posts']   = array();

		$this->assertNull( $this->renderer()->context() );
	}

	/* ------------------------------------------------------------------ */
	/* Shop page: unchanged                                                 */
	/* ------------------------------------------------------------------ */

	public function test_shop_page_tags_are_unchanged(): void {
		$renderer = $this->renderer();

		$this->assertSame( 'Shop | 6.8', $renderer->filter_document_title( '' ) );
		$this->assertSame( array( 'max-image-preview' => 'large' ), $renderer->filter_wp_robots( array( 'max-image-preview' => 'large' ) ) );
		$this->assertSame( self::SHOP_HEAD, $this->printed_head( $renderer ) );
	}

	public function test_paged_shop_page_tags_are_unchanged(): void {
		$GLOBALS['__seo_options']['permalink_structure'] = '/%postname%/';
		$GLOBALS['__seo_query_vars']['paged']            = 3;
		$renderer                                        = $this->renderer();

		$this->assertSame( 'Shop | 6.8', $renderer->filter_document_title( '' ) );
		// `noindex_paginated` is off by default.
		$this->assertSame( array( 'max-image-preview' => 'large' ), $renderer->filter_wp_robots( array( 'max-image-preview' => 'large' ) ) );
		$this->assertSame( self::PAGED_SHOP_HEAD, $this->printed_head( $renderer ) );
	}

	public function test_shop_page_still_feeds_the_json_ld_context(): void {
		$ctx = ( new Schema_Output( $this->renderer(), Settings::normalize( array() ) ) )->collect_context();

		$this->assertSame( 'shop', $ctx['type'] );
		$this->assertSame( 'https://shop.test/shop/', $ctx['url'] );
	}

	/**
	 * Head HTML of the Shop page with default settings, exactly as printed
	 * before the product-search rule existed.
	 */
	const SHOP_HEAD = "<!-- Storedash SEO -->\n"
		. '<meta name="description" content="Everything we sell." />' . "\n"
		. '<link rel="canonical" href="https://shop.test/shop/" />' . "\n"
		. '<meta property="og:type" content="website" />' . "\n"
		. '<meta property="og:title" content="Shop | 6.8" />' . "\n"
		. '<meta property="og:description" content="Everything we sell." />' . "\n"
		. '<meta property="og:url" content="https://shop.test/shop/" />' . "\n"
		. '<meta property="og:site_name" content="6.8" />' . "\n"
		. '<meta property="og:locale" content="en_US" />' . "\n"
		. '<meta name="twitter:card" content="summary_large_image" />' . "\n"
		. '<meta name="twitter:title" content="Shop | 6.8" />' . "\n"
		. '<meta name="twitter:description" content="Everything we sell." />' . "\n"
		. "<!-- /Storedash SEO -->\n";

	/**
	 * Same for /shop/page/3/ (pretty permalinks).
	 */
	const PAGED_SHOP_HEAD = "<!-- Storedash SEO -->\n"
		. '<meta name="description" content="Everything we sell." />' . "\n"
		. '<link rel="canonical" href="https://shop.test/shop/page/3/" />' . "\n"
		. '<meta property="og:type" content="website" />' . "\n"
		. '<meta property="og:title" content="Shop | 6.8" />' . "\n"
		. '<meta property="og:description" content="Everything we sell." />' . "\n"
		. '<meta property="og:url" content="https://shop.test/shop/page/3/" />' . "\n"
		. '<meta property="og:site_name" content="6.8" />' . "\n"
		. '<meta property="og:locale" content="en_US" />' . "\n"
		. '<meta name="twitter:card" content="summary_large_image" />' . "\n"
		. '<meta name="twitter:title" content="Shop | 6.8" />' . "\n"
		. '<meta name="twitter:description" content="Everything we sell." />' . "\n"
		. "<!-- /Storedash SEO -->\n";
}
