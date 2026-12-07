<?php
/**
 * Main-query, post and product stubs for Head_Renderer_ContextTest.
 *
 * NOT part of the shared stubs on purpose: these define global WordPress /
 * WooCommerce conditionals and loaders (is_shop(), get_post(),
 * post_password_required(), …) that other suites probe with
 * function_exists(). Only require this file from inside a test that runs in
 * its own PHP process (`@runTestsInSeparateProcesses`).
 *
 * Everything reads `$GLOBALS['__hr']`:
 *   is_product / is_shop / is_singular  bool   main-query conditionals
 *   shop_page_id                        int    wc_get_page_id( 'shop' )
 *   queried                             object get_queried_object()
 *   posts                               array  ID => WP_Post (a missing ID = deleted post)
 *   unlocked                            int[]  post IDs whose password the visitor has entered
 *
 * Products come from the shared `$GLOBALS['__test_products']` registry that
 * tests/bootstrap.php's wc_get_product() reads.
 *
 * Stubs are function_exists()-guarded so a later shared stub cannot cause a
 * redeclare fatal; the test's control cases fail if a different stub wins.
 *
 * @package StoreDash\Tests\Seo
 */

$GLOBALS['__hr'] = array(
	'is_product'   => false,
	'is_shop'      => false,
	'is_singular'  => false,
	'shop_page_id' => 0,
	'queried'      => null,
	'posts'        => array(),
	'unlocked'     => array(),
);

if ( ! class_exists( 'WP_Post' ) ) {
	class WP_Post { // phpcs:ignore
		public $ID            = 0;
		public $post_type     = 'page';
		public $post_title    = '';
		public $post_excerpt  = '';
		public $post_content  = '';
		public $post_password = '';
	}
}

/**
 * Minimal product: just the getters Head_Renderer / Schema_Output call.
 */
class Head_Renderer_Test_Product { // phpcs:ignore
	public $id                = 0;
	public $name              = '';
	public $price             = '19.90';
	public $short_description = '';
	public $description       = '';

	public function get_id() {
		return $this->id;
	}
	public function get_name() {
		return $this->name;
	}
	public function get_price() {
		return $this->price;
	}
	public function get_short_description() {
		return $this->short_description;
	}
	public function get_description() {
		return $this->description;
	}
	public function get_sku() {
		return '';
	}
	public function get_image_id() {
		return 0;
	}
	public function get_gallery_image_ids() {
		return array();
	}
	public function get_stock_status() {
		return 'instock';
	}
	public function is_on_sale() {
		return false;
	}
	public function get_date_on_sale_to() {
		return null;
	}
	public function is_type( $type ) {
		return 'simple' === $type;
	}
	public function get_type() {
		return 'simple';
	}
	public function get_review_count() {
		return 0;
	}
}

if ( ! function_exists( 'is_feed' ) ) {
	function is_feed() {
		return false;
	}
}
if ( ! function_exists( 'is_product' ) ) {
	function is_product() {
		return $GLOBALS['__hr']['is_product'];
	}
}
if ( ! function_exists( 'is_shop' ) ) {
	function is_shop() {
		return $GLOBALS['__hr']['is_shop'];
	}
}
if ( ! function_exists( 'is_singular' ) ) {
	function is_singular( $post_types = '' ) {
		return $GLOBALS['__hr']['is_singular'];
	}
}
if ( ! function_exists( 'is_search' ) ) {
	function is_search() {
		return false;
	}
}
if ( ! function_exists( 'is_category' ) ) {
	function is_category() {
		return false;
	}
}
if ( ! function_exists( 'is_tag' ) ) {
	function is_tag() {
		return false;
	}
}
if ( ! function_exists( 'is_tax' ) ) {
	function is_tax() {
		return false;
	}
}
if ( ! function_exists( 'get_queried_object' ) ) {
	function get_queried_object() {
		return $GLOBALS['__hr']['queried'];
	}
}
if ( ! function_exists( 'get_queried_object_id' ) ) {
	function get_queried_object_id() {
		$queried = $GLOBALS['__hr']['queried'];
		return $queried && isset( $queried->ID ) ? (int) $queried->ID : 0;
	}
}
if ( ! function_exists( 'wc_get_page_id' ) ) {
	function wc_get_page_id( $page ) {
		return 'shop' === $page ? $GLOBALS['__hr']['shop_page_id'] : -1;
	}
}

// Like core: a WP_Post passes through, an ID is looked up, anything else (or a
// deleted post) is null.
if ( ! function_exists( 'get_post' ) ) {
	function get_post( $post = null ) {
		if ( $post instanceof WP_Post ) {
			return $post;
		}
		$id = (int) $post;
		return isset( $GLOBALS['__hr']['posts'][ $id ] ) ? $GLOBALS['__hr']['posts'][ $id ] : null;
	}
}

// Like core's post_password_required(): no password = never required; with a
// password it is required until this visitor has entered it.
if ( ! function_exists( 'post_password_required' ) ) {
	function post_password_required( $post = null ) {
		$post = get_post( $post );
		if ( ! $post || '' === (string) $post->post_password ) {
			return false;
		}
		return ! in_array( (int) $post->ID, $GLOBALS['__hr']['unlocked'], true );
	}
}

if ( ! function_exists( 'get_the_title' ) ) {
	function get_the_title( $post ) {
		return $post->post_title;
	}
}
if ( ! function_exists( 'get_permalink' ) ) {
	function get_permalink( $post ) {
		return 'https://shop.test/?p=' . ( is_object( $post ) ? (int) $post->ID : (int) $post );
	}
}
if ( ! function_exists( 'get_post_type_archive_link' ) ) {
	function get_post_type_archive_link( $post_type ) {
		return 'https://shop.test/shop/';
	}
}
if ( ! function_exists( 'get_locale' ) ) {
	function get_locale() {
		return 'en_US';
	}
}
if ( ! function_exists( 'wp_specialchars_decode' ) ) {
	function wp_specialchars_decode( $text, $quote_style = ENT_NOQUOTES ) {
		return htmlspecialchars_decode( (string) $text, $quote_style );
	}
}
if ( ! function_exists( 'wp_get_attachment_image_url' ) ) {
	function wp_get_attachment_image_url( $attachment_id, $size = 'thumbnail' ) {
		return false;
	}
}
if ( ! function_exists( 'get_the_terms' ) ) {
	function get_the_terms( $post, $taxonomy ) {
		return false;
	}
}
if ( ! function_exists( 'wc_get_price_to_display' ) ) {
	function wc_get_price_to_display( $product ) {
		return (float) $product->get_price();
	}
}
if ( ! function_exists( 'wc_format_decimal' ) ) {
	function wc_format_decimal( $number, $dp = false ) {
		return number_format( (float) $number, (int) $dp, '.', '' );
	}
}
if ( ! function_exists( 'get_woocommerce_currency' ) ) {
	function get_woocommerce_currency() {
		return 'USD';
	}
}
