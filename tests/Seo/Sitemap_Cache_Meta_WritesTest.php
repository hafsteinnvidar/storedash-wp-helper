<?php
/**
 * Sitemap cache vs. SEO meta written through the Storedash REST endpoints
 * (`POST /seo/bulk-meta`, `POST /seo/migrate`).
 *
 * Whether a URL is listed in the sitemap depends on two meta values: robots
 * (`index: false` drops it) and canonical (pointing elsewhere drops it).
 * Those endpoints write meta directly — no post save happens — so they must
 * tell the sitemap themselves, or its cached pages keep the old answer for
 * up to 12 hours. One clear per request, and only when robots / canonical
 * actually changed: titles and descriptions do not touch the sitemap.
 *
 * Every test runs in its own PHP process: the fixture replaces the no-op
 * add_action() / do_action() stubs with working ones.
 *
 * @package StoreDash\Tests\Seo
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Seo\Controllers\Seo_Migrate_Controller;
use StoreDash\Seo\Engine\Meta_Writer;
use StoreDash\Seo\Settings;

/**
 * @covers \StoreDash\Seo\Engine\Sitemap_Generator
 * @covers \StoreDash\Seo\Engine\Meta_Writer
 * @covers \StoreDash\Seo\Controllers\Seo_Bulk_Controller
 * @covers \StoreDash\Seo\Controllers\Seo_Migrate_Controller
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class Sitemap_Cache_Meta_WritesTest extends TestCase {

	const CACHED_PAGE = 'storedash_sitemap_products_1';

	/** @var \Seo_Test_Counting_Sitemap */
	private $sitemap;

	/** @var array */
	private $log = array();

	protected function setUp(): void {
		// Order matters: the working hooks must win over the shared no-op stubs.
		require_once __DIR__ . '/fixtures/working-hooks-stubs.php';
		require_once __DIR__ . '/seo-stubs.php';
		require_once __DIR__ . '/fixtures/sitemap-meta-write-doubles.php';

		$GLOBALS['__seo_options']    = array();
		$GLOBALS['__seo_transients'] = array();
		$GLOBALS['__seo_query_vars'] = array();
		$GLOBALS['__hooks']          = array();
		$GLOBALS['__fired']          = array();
		$this->log                   = array();

		// The module is on: the sitemap registers its hooks, then a visitor
		// (or crawler) requests the products page and it is cached.
		$this->sitemap = new \Seo_Test_Counting_Sitemap( Settings::normalize( array() ) );
		$this->sitemap->register_hooks();
		$this->sitemap->page_xml( 'products', 1 );
		$this->assertTrue( $this->is_cached(), 'precondition: the sitemap page is cached' );
		$GLOBALS['__fired'] = array();
	}

	protected function tearDown(): void {
		\StoreDash\Seo\Engine\Sitemap_Generator::reset_active();
	}

	private function is_cached(): bool {
		return array_key_exists( self::CACHED_PAGE, $GLOBALS['__seo_transients'] );
	}

	private function bulk( array $items ): array {
		$controller = new \Seo_Test_Sitemap_Bulk_Controller( seo_recording_writer( $this->log ) );
		return $controller->process( $items );
	}

	private function migrate( array $products, bool $dry_run ): array {
		$controller           = new \Seo_Test_Sitemap_Migrate_Controller( seo_recording_writer( $this->log ) );
		$controller->products = $products;
		return $controller->run(
			Seo_Migrate_Controller::normalize_args(
				array(
					'from'    => 'yoast',
					'dry_run' => $dry_run,
				)
			)
		);
	}

	/* ------------------------------------------------------------------ */
	/* POST /seo/bulk-meta                                                  */
	/* ------------------------------------------------------------------ */

	public function test_bulk_noindex_clears_the_cached_sitemap(): void {
		$out = $this->bulk(
			array(
				array(
					'object' => 'product',
					'id'     => 1,
					'fields' => array( 'robots' => array( 'index' => false ) ),
				),
			)
		);

		$this->assertSame( 1, $out['ok_count'] );
		$this->assertFalse( $this->is_cached(), 'the next sitemap request rebuilds without the noindexed product' );
	}

	public function test_bulk_canonical_clears_the_cached_sitemap(): void {
		$this->bulk(
			array(
				array(
					'object' => 'product',
					'id'     => 2,
					'fields' => array( 'canonical' => 'https://shop.test/product/item-1/' ),
				),
			)
		);

		$this->assertFalse( $this->is_cached() );
	}

	public function test_bulk_removing_noindex_or_canonical_clears_the_cached_sitemap(): void {
		$this->bulk(
			array(
				array(
					'object' => 'product',
					'id'     => 1,
					'fields' => array(
						'robots'    => null,
						'canonical' => '',
					),
				),
			)
		);

		$this->assertFalse( $this->is_cached(), 'a product that is indexable again must come back' );
	}

	public function test_bulk_term_noindex_clears_the_cached_sitemap(): void {
		$this->bulk(
			array(
				array(
					'object'   => 'term',
					'id'       => 5,
					'taxonomy' => 'product_cat',
					'fields'   => array( 'robots' => array( 'index' => false ) ),
				),
			)
		);

		$this->assertFalse( $this->is_cached() );
	}

	public function test_bulk_titles_and_descriptions_leave_the_cache_alone(): void {
		$out = $this->bulk(
			array(
				array(
					'object' => 'product',
					'id'     => 1,
					'fields' => array(
						'seo_title'       => 'New title',
						'seo_description' => 'New description',
						'focus_keyword'   => '',
						'og_image'        => 'https://shop.test/x.jpg',
					),
				),
			)
		);

		$this->assertSame( 1, $out['ok_count'] );
		$this->assertTrue( $this->is_cached(), 'no rebuild for fields the sitemap does not read' );
		$this->assertSame( 0, $this->sitemap->busts );
		$this->assertSame( array(), $GLOBALS['__fired'] );
	}

	public function test_bulk_clears_once_per_request_not_once_per_row(): void {
		$items = array();
		foreach ( array( 1, 2, 3 ) as $id ) {
			$items[] = array(
				'object' => 'product',
				'id'     => $id,
				'fields' => array(
					'robots'    => array( 'index' => false ),
					'canonical' => 'https://shop.test/elsewhere/',
				),
			);
		}

		$out = $this->bulk( $items );

		$this->assertSame( 3, $out['ok_count'] );
		$this->assertSame( 1, $this->sitemap->busts );
		$this->assertSame( array( Meta_Writer::INDEXING_ACTION ), $GLOBALS['__fired'] );
	}

	public function test_bulk_with_only_rejected_items_leaves_the_cache_alone(): void {
		$out = $this->bulk(
			array(
				array(
					'object' => 'product',
					'id'     => 99, // Not found.
					'fields' => array( 'robots' => array( 'index' => false ) ),
				),
				array(
					'object' => 'product',
					'id'     => 1,
					'fields' => array( 'canonical' => 'not-a-url' ), // Invalid: nothing written.
				),
			)
		);

		$this->assertSame( 0, $out['ok_count'] );
		$this->assertTrue( $this->is_cached() );
		$this->assertSame( 0, $this->sitemap->busts );
	}

	public function test_a_second_request_clears_again(): void {
		$item = array(
			array(
				'object' => 'product',
				'id'     => 1,
				'fields' => array( 'robots' => array( 'index' => false ) ),
			),
		);
		$this->bulk( $item );
		$this->sitemap->page_xml( 'products', 1 );
		$this->assertTrue( $this->is_cached() );

		$this->bulk( $item );

		$this->assertFalse( $this->is_cached() );
		$this->assertSame( 2, $this->sitemap->busts );
	}

	/* ------------------------------------------------------------------ */
	/* POST /seo/migrate                                                    */
	/* ------------------------------------------------------------------ */

	public function test_migrated_noindex_clears_the_cached_sitemap_once(): void {
		$out = $this->migrate(
			array(
				1 => array( '_yoast_wpseo_meta-robots-noindex' => array( '1' ) ),
				2 => array( '_yoast_wpseo_canonical' => array( 'https://shop.test/product/item-1/' ) ),
				3 => array( '_yoast_wpseo_title' => array( 'Plain title' ) ),
			),
			false
		);

		$this->assertSame( 3, $out['written'] );
		$this->assertFalse( $this->is_cached() );
		$this->assertSame( 1, $this->sitemap->busts );
	}

	public function test_migrate_dry_run_leaves_the_cache_alone(): void {
		$out = $this->migrate(
			array(
				1 => array( '_yoast_wpseo_meta-robots-noindex' => array( '1' ) ),
			),
			true
		);

		$this->assertSame( 1, $out['written'], 'a dry run still reports what it would write' );
		$this->assertSame( array(), $this->log, 'but writes nothing' );
		$this->assertTrue( $this->is_cached() );
		$this->assertSame( 0, $this->sitemap->busts );
	}

	public function test_migrated_titles_only_leave_the_cache_alone(): void {
		$this->migrate(
			array(
				1 => array( '_yoast_wpseo_title' => array( 'Plain title' ) ),
				2 => array( '_yoast_wpseo_metadesc' => array( 'Plain description' ) ),
			),
			false
		);

		$this->assertTrue( $this->is_cached() );
		$this->assertSame( 0, $this->sitemap->busts );
	}

	/* ------------------------------------------------------------------ */
	/* The save-post path is the same clear                                 */
	/* ------------------------------------------------------------------ */

	public function test_product_save_still_clears_the_cache(): void {
		$this->sitemap->on_save_post( 1, (object) array( 'post_type' => 'product' ) );

		$this->assertFalse( $this->is_cached() );
		$this->assertSame( 1, $this->sitemap->busts );
	}
}
