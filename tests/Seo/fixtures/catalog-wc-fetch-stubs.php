<?php
/**
 * WooCommerce product-query stubs for Seo_Catalog_Wc_FetchTest.
 *
 * NOT part of the shared stubs on purpose: this defines global WooCommerce
 * functions (wc_get_products(), get_woocommerce_currency(), …) that other
 * suites probe with function_exists(). Only require this file from inside a
 * test that runs in its own PHP process (`@runTestsInSeparateProcesses`).
 *
 * wc_get_products() reads `$GLOBALS['__catalog_products']` (a list of
 * Catalog_Fetch_Test_Product) and applies the `visibility` argument the way
 * WooCommerce's product data store does (a `product_visibility` tax query):
 *   search   NOT IN [ exclude-from-search ]
 *   catalog  NOT IN [ exclude-from-catalog ]
 *   visible  NOT IN [ exclude-from-catalog, exclude-from-search ]
 *   hidden   has both terms
 * The last arguments it was called with are kept in
 * `$GLOBALS['__catalog_query_args']`.
 *
 * @package StoreDash\Tests\Seo
 */

$GLOBALS['__catalog_products']   = array();
$GLOBALS['__catalog_query_args'] = null;

/**
 * Minimal product: just the getters Seo_Catalog_Controller::wc_fetch() calls.
 */
class Catalog_Fetch_Test_Product { // phpcs:ignore
	public $name       = '';
	public $visibility = 'visible';
	public $password   = '';

	public function __construct( string $name, string $visibility = 'visible', string $password = '' ) {
		$this->name       = $name;
		$this->visibility = $visibility;
		$this->password   = $password;
	}

	public function get_name() {
		return $this->name;
	}

	public function get_post_password() {
		return $this->password;
	}

	public function get_price() {
		return '10';
	}

	public function get_stock_status() {
		return 'instock';
	}

	public function get_permalink() {
		return 'https://shop.test/product/' . strtolower( str_replace( ' ', '-', $this->name ) ) . '/';
	}

	/**
	 * `product_visibility` term slugs WooCommerce stores for this setting.
	 */
	public function visibility_terms(): array {
		$map = array(
			'visible' => array(),
			'catalog' => array( 'exclude-from-search' ),
			'search'  => array( 'exclude-from-catalog' ),
			'hidden'  => array( 'exclude-from-catalog', 'exclude-from-search' ),
		);
		return $map[ $this->visibility ];
	}
}

if ( ! function_exists( 'wc_get_products' ) ) {
	function wc_get_products( $args = array() ) {
		$GLOBALS['__catalog_query_args'] = $args;
		$excluded                        = array(
			'search'  => array( 'exclude-from-search' ),
			'catalog' => array( 'exclude-from-catalog' ),
			'visible' => array( 'exclude-from-catalog', 'exclude-from-search' ),
		);
		$visibility                      = isset( $args['visibility'] ) ? (string) $args['visibility'] : '';
		$matched                         = array();
		foreach ( $GLOBALS['__catalog_products'] as $product ) {
			$terms = $product->visibility_terms();
			if ( 'hidden' === $visibility && 2 !== count( $terms ) ) {
				continue;
			}
			if ( isset( $excluded[ $visibility ] ) && array_intersect( $excluded[ $visibility ], $terms ) ) {
				continue;
			}
			$matched[] = $product;
		}
		return (object) array(
			'products'      => $matched,
			'total'         => count( $matched ),
			'max_num_pages' => 1,
		);
	}
}

if ( ! function_exists( 'get_woocommerce_currency' ) ) {
	function get_woocommerce_currency() {
		return 'ISK';
	}
}
if ( ! function_exists( 'wc_format_decimal' ) ) {
	function wc_format_decimal( $value, $dp = false ) {
		return number_format( (float) $value, (int) $dp, '.', '' );
	}
}
if ( ! function_exists( 'wc_get_price_to_display' ) ) {
	function wc_get_price_to_display( $product ) {
		return (float) $product->get_price();
	}
}
if ( ! function_exists( 'wp_specialchars_decode' ) ) {
	function wp_specialchars_decode( $text, $quote_style = ENT_NOQUOTES ) {
		return htmlspecialchars_decode( (string) $text, $quote_style );
	}
}
