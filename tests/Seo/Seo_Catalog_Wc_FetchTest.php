<?php
/**
 * Seo_Catalog_Controller::wc_fetch(): which products the default fetcher puts
 * in the public catalog.txt.
 *
 * The catalog lists published, catalog-visible, password-free products. In
 * WooCommerce "catalog-visible" means every product shown on the shop
 * listing: "Shop and search results" and "Shop only". "Search results only"
 * and "Hidden" products are not on the shop listing and stay out.
 *
 * Every test runs in its own PHP process: the fixture defines global
 * WooCommerce functions (wc_get_products(), …) that must not leak into the
 * other suites.
 *
 * @package StoreDash\Tests\Seo
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Seo\Controllers\Seo_Catalog_Controller;

require_once __DIR__ . '/seo-stubs.php';

/**
 * @covers \StoreDash\Seo\Controllers\Seo_Catalog_Controller::wc_fetch
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class Seo_Catalog_Wc_FetchTest extends TestCase {

	protected function setUp(): void {
		require_once __DIR__ . '/fixtures/catalog-wc-fetch-stubs.php';
		$GLOBALS['__catalog_products']   = array(
			new Catalog_Fetch_Test_Product( 'Everywhere', 'visible' ),
			new Catalog_Fetch_Test_Product( 'Shop Only', 'catalog' ),
			new Catalog_Fetch_Test_Product( 'Search Only', 'search' ),
			new Catalog_Fetch_Test_Product( 'Hidden', 'hidden' ),
			new Catalog_Fetch_Test_Product( 'Locked', 'visible', 'secret' ),
		);
		$GLOBALS['__catalog_query_args'] = null;
	}

	/**
	 * Product names wc_fetch() returns for page 1.
	 */
	private function names(): array {
		$result = Seo_Catalog_Controller::wc_fetch( 1, Seo_Catalog_Controller::PER_PAGE );
		return array_column( $result['rows'], 'name' );
	}

	public function test_shop_only_products_are_listed(): void {
		$this->assertContains( 'Shop Only', $this->names() );
	}

	public function test_products_visible_everywhere_are_listed(): void {
		$this->assertContains( 'Everywhere', $this->names() );
	}

	public function test_search_only_and_hidden_products_stay_out(): void {
		$names = $this->names();
		$this->assertNotContains( 'Search Only', $names );
		$this->assertNotContains( 'Hidden', $names );
	}

	public function test_password_protected_products_stay_out(): void {
		$this->assertNotContains( 'Locked', $this->names() );
	}

	public function test_total_counts_every_product_the_query_matched(): void {
		$result = Seo_Catalog_Controller::wc_fetch( 1, Seo_Catalog_Controller::PER_PAGE );
		// Everywhere + Shop Only + Locked (the password skip happens after the query).
		$this->assertSame( 3, $result['total'] );
	}

	public function test_query_stays_published_non_variation_products_by_id(): void {
		Seo_Catalog_Controller::wc_fetch( 2, 500 );
		$args = $GLOBALS['__catalog_query_args'];
		$this->assertSame( 'publish', $args['status'] );
		$this->assertSame( array( 'simple', 'variable', 'grouped', 'external' ), $args['type'] );
		$this->assertSame( 500, $args['limit'] );
		$this->assertSame( 2, $args['page'] );
		$this->assertSame( 'ID', $args['orderby'] );
		$this->assertSame( 'ASC', $args['order'] );
		$this->assertTrue( $args['paginate'] );
	}

	public function test_row_shape(): void {
		$result = Seo_Catalog_Controller::wc_fetch( 1, Seo_Catalog_Controller::PER_PAGE );
		$this->assertSame(
			array(
				'name'         => 'Everywhere',
				'price'        => '10.00',
				'currency'     => 'ISK',
				'stock_status' => 'instock',
				'url'          => 'https://shop.test/product/everywhere/',
			),
			$result['rows'][0]
		);
	}
}
