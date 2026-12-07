<?php
/**
 * Head_Renderer / Schema_Output against the main query: the WP-facing half
 * (`resolve_context()` and the per-object context builders) that
 * Head_RendererTest skips by injecting ready-made contexts.
 *
 * Pins two things:
 * - A shop page that was permanently deleted (WooCommerce keeps the stale
 *   page ID and still serves the product archive) yields NO context, instead
 *   of a half-built one that fatals in the document-title filter.
 * - Password-protected pages, posts and products never feed their hidden
 *   content into the fallback description (meta / og / twitter / JSON-LD).
 *   A description the merchant wrote in the SEO fields is still used.
 *
 * Every test runs in its own PHP process: the fixture defines global
 * WordPress conditionals (is_shop(), get_post(), …) that must not leak into
 * the other suites.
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
class Head_Renderer_ContextTest extends TestCase {

	const SECRET = 'SECRET wholesale price list: Widget A 4.20, Widget B 3.10';

	/**
	 * Raw post meta by post ID, as get_post_meta( $id ) returns it.
	 *
	 * @var array
	 */
	private $post_meta = array();

	protected function setUp(): void {
		require_once __DIR__ . '/fixtures/head-renderer-main-query-stubs.php';
		$GLOBALS['__seo_is_404']     = false;
		$GLOBALS['__seo_query_vars'] = array();
		$GLOBALS['__seo_options']    = array();
		$GLOBALS['__test_products']  = array();
		$this->post_meta             = array();
	}

	private function renderer(): Head_Renderer {
		$meta = $this->post_meta;
		return new Head_Renderer(
			new Meta_Reader(
				static function ( $id ) use ( $meta ) {
					return isset( $meta[ $id ] ) ? $meta[ $id ] : array();
				}
			),
			Settings::normalize( array() )
		);
	}

	/**
	 * Head HTML for the current main query ('' when there is no context).
	 */
	private function head_html(): string {
		$renderer = $this->renderer();
		$ctx      = $renderer->context();
		return $ctx ? Head_Renderer::render_tags( $renderer->build_tags( $ctx ) ) : '';
	}

	/**
	 * Register a post and make it the queried singular object.
	 */
	private function visit_post( array $fields ): \WP_Post {
		$post = new \WP_Post();
		foreach ( $fields as $key => $value ) {
			$post->$key = $value;
		}
		$GLOBALS['__hr']['posts'][ $post->ID ] = $post;
		$GLOBALS['__hr']['is_singular']        = true;
		$GLOBALS['__hr']['queried']            = $post;
		return $post;
	}

	/**
	 * Register a product (post row + WC object) and make it the queried product.
	 */
	private function visit_product( int $id, string $password, string $short, string $long ): void {
		$post                = new \WP_Post();
		$post->ID            = $id;
		$post->post_type     = 'product';
		$post->post_title    = 'Trade Widget';
		$post->post_password = $password;

		$product                    = new \Head_Renderer_Test_Product();
		$product->id                = $id;
		$product->name              = 'Trade Widget';
		$product->short_description = $short;
		$product->description       = $long;

		$GLOBALS['__hr']['posts'][ $id ]   = $post;
		$GLOBALS['__hr']['is_product']     = true;
		$GLOBALS['__hr']['queried']        = $post;
		$GLOBALS['__test_products'][ $id ] = $product;
	}

	/* ------------------------------------------------------------------ */
	/* Shop page                                                            */
	/* ------------------------------------------------------------------ */

	public function test_deleted_shop_page_yields_no_context(): void {
		// The archive still serves, so is_shop() is true, but the configured
		// shop page ID points at a post that no longer exists.
		$GLOBALS['__hr']['is_shop']      = true;
		$GLOBALS['__hr']['shop_page_id'] = 123;

		$this->assertNull( $this->renderer()->context() );
	}

	public function test_deleted_shop_page_leaves_title_robots_and_head_untouched(): void {
		$GLOBALS['__hr']['is_shop']      = true;
		$GLOBALS['__hr']['shop_page_id'] = 123;
		$renderer                        = $this->renderer();

		$this->assertSame( 'x', $renderer->filter_document_title( 'x' ) );
		$this->assertSame( array( 'max-image-preview' => 'large' ), $renderer->filter_wp_robots( array( 'max-image-preview' => 'large' ) ) );

		ob_start();
		$renderer->print_head();
		$this->assertSame( '', ob_get_clean() );
	}

	public function test_unset_shop_page_yields_no_context(): void {
		$GLOBALS['__hr']['is_shop']      = true;
		$GLOBALS['__hr']['shop_page_id'] = -1;

		$this->assertNull( $this->renderer()->context() );
	}

	public function test_existing_shop_page_still_builds_the_shop_context(): void {
		$shop               = new \WP_Post();
		$shop->ID           = 123;
		$shop->post_title   = 'Shop';
		$shop->post_content = '<p>Everything we sell.</p>';

		$GLOBALS['__hr']['posts'][123]        = $shop;
		$GLOBALS['__hr']['is_shop']           = true;
		$GLOBALS['__hr']['shop_page_id']      = 123;
		$GLOBALS['__seo_query_vars']['paged'] = 2;

		$renderer = $this->renderer();
		$ctx      = $renderer->context();

		$this->assertSame( 'shop', $ctx['type'] );
		$this->assertSame( 123, $ctx['id'] );
		$this->assertSame( 'https://shop.test/shop/', $ctx['url'] );
		$this->assertSame( 2, $ctx['paged'] );
		$this->assertSame( '<p>Everything we sell.</p>', $ctx['description'] );
		$this->assertSame( 'Shop | 6.8', $renderer->filter_document_title( '' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Password-protected content                                           */
	/* ------------------------------------------------------------------ */

	public function test_protected_page_content_stays_out_of_the_description_tags(): void {
		$this->visit_post(
			array(
				'ID'            => 42,
				'post_title'    => 'Wholesale',
				'post_password' => 'members-only',
				'post_content'  => '<p>' . self::SECRET . '</p>',
			)
		);

		$html = $this->head_html();

		$this->assertStringNotContainsString( 'SECRET', $html );
		$this->assertStringNotContainsString( 'description', $html, 'no fallback description at all for a locked page' );
		$this->assertStringContainsString( '<link rel="canonical" href="https://shop.test/?p=42" />', $html, 'the other tags still print' );
	}

	public function test_protected_post_excerpt_stays_out_of_the_description_tags(): void {
		$this->visit_post(
			array(
				'ID'            => 43,
				'post_type'     => 'post',
				'post_title'    => 'Members news',
				'post_password' => 'members-only',
				'post_excerpt'  => self::SECRET,
				'post_content'  => '<p>Body.</p>',
			)
		);

		$this->assertStringNotContainsString( 'SECRET', $this->head_html() );
	}

	public function test_protected_page_still_uses_the_seo_description_the_merchant_wrote(): void {
		$this->post_meta[42] = array( '_storedash_seo_description' => array( 'Trade customers: log in to see prices.' ) );
		$this->visit_post(
			array(
				'ID'            => 42,
				'post_title'    => 'Wholesale',
				'post_password' => 'members-only',
				'post_content'  => '<p>' . self::SECRET . '</p>',
			)
		);

		$html = $this->head_html();

		$this->assertStringContainsString( '<meta name="description" content="Trade customers: log in to see prices." />', $html );
		$this->assertStringContainsString( '<meta property="og:description" content="Trade customers: log in to see prices." />', $html );
		$this->assertStringContainsString( '<meta name="twitter:description" content="Trade customers: log in to see prices." />', $html );
		$this->assertStringNotContainsString( 'SECRET', $html );
	}

	public function test_page_the_visitor_unlocked_gets_its_description_back(): void {
		$this->visit_post(
			array(
				'ID'            => 42,
				'post_title'    => 'Wholesale',
				'post_password' => 'members-only',
				'post_content'  => '<p>' . self::SECRET . '</p>',
			)
		);
		$GLOBALS['__hr']['unlocked'] = array( 42 );

		$this->assertStringContainsString( '<meta name="description" content="' . self::SECRET . '" />', $this->head_html() );
	}

	public function test_public_page_description_is_unchanged(): void {
		$this->visit_post(
			array(
				'ID'           => 7,
				'post_title'   => 'Visit us',
				'post_content' => '<p>Opening hours and <strong>directions</strong>.</p>',
			)
		);
		$html = $this->head_html();
		$this->assertStringContainsString( '<meta name="description" content="Opening hours and directions." />', $html );
		$this->assertStringContainsString( '<meta property="og:description" content="Opening hours and directions." />', $html );
		$this->assertStringContainsString( '<meta name="twitter:description" content="Opening hours and directions." />', $html );

		// Excerpt still wins over content.
		$this->visit_post(
			array(
				'ID'           => 8,
				'post_type'    => 'post',
				'post_title'   => 'News',
				'post_excerpt' => 'Short teaser.',
				'post_content' => '<p>Long body.</p>',
			)
		);
		$this->assertStringContainsString( '<meta name="description" content="Short teaser." />', $this->head_html() );
	}

	public function test_protected_product_descriptions_stay_out_of_the_description_tags(): void {
		$this->visit_product( 55, 'trade-only', 'SECRET short: trade price 4.20', '<p>SECRET long: supplier terms.</p>' );
		$html = $this->head_html();
		$this->assertStringNotContainsString( 'SECRET', $html );
		$this->assertStringContainsString( '<meta property="og:type" content="product" />', $html, 'the other tags still print' );

		// Long description is the fallback when there is no short one.
		$this->visit_product( 56, 'trade-only', '', '<p>SECRET long: supplier terms.</p>' );
		$this->assertStringNotContainsString( 'SECRET', $this->head_html() );
	}

	public function test_protected_product_still_uses_the_seo_description_the_merchant_wrote(): void {
		$this->post_meta[55] = array( '_storedash_seo_description' => array( 'Trade-only widget.' ) );
		$this->visit_product( 55, 'trade-only', 'SECRET short: trade price 4.20', '<p>SECRET long: supplier terms.</p>' );

		$html = $this->head_html();

		$this->assertStringContainsString( '<meta name="description" content="Trade-only widget." />', $html );
		$this->assertStringNotContainsString( 'SECRET', $html );
	}

	public function test_public_product_description_is_unchanged(): void {
		$this->visit_product( 60, '', 'A soft cotton shirt.', '<p>Long product story.</p>' );
		$this->assertStringContainsString( '<meta name="description" content="A soft cotton shirt." />', $this->head_html() );

		$this->visit_product( 61, '', '  ', '<p>Long product story.</p>' );
		$this->assertStringContainsString( '<meta name="description" content="Long product story." />', $this->head_html() );
	}

	/* ------------------------------------------------------------------ */
	/* JSON-LD Product description (same fallback, up to 5,000 chars)       */
	/* ------------------------------------------------------------------ */

	private function schema_description(): string {
		$output = new Schema_Output( $this->renderer(), array() );
		$ctx    = $output->collect_context();
		return $ctx['product']['description'];
	}

	public function test_protected_product_descriptions_stay_out_of_the_schema(): void {
		$this->visit_product( 55, 'trade-only', 'SECRET short: trade price 4.20', '<p>SECRET long: supplier terms.</p>' );
		$this->assertSame( '', $this->schema_description() );

		$this->visit_product( 56, 'trade-only', '', '<p>SECRET long: supplier terms.</p>' );
		$this->assertSame( '', $this->schema_description() );
	}

	public function test_protected_product_schema_still_uses_the_seo_description_the_merchant_wrote(): void {
		$this->post_meta[55] = array( '_storedash_seo_description' => array( 'Trade-only widget.' ) );
		$this->visit_product( 55, 'trade-only', 'SECRET short: trade price 4.20', '<p>SECRET long: supplier terms.</p>' );

		$this->assertSame( 'Trade-only widget.', $this->schema_description() );
	}

	public function test_public_product_schema_description_is_unchanged(): void {
		$this->visit_product( 60, '', 'A soft cotton shirt.', '<p>Long product story.</p>' );
		$this->assertSame( 'A soft cotton shirt.', $this->schema_description() );

		$this->visit_product( 61, '', '  ', '<p>Long product story.</p>' );
		$this->assertSame( '<p>Long product story.</p>', $this->schema_description() );
	}
}
