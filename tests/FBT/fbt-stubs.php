<?php
/**
 * Stubs + class loading for the standalone FBT (frequently bought together)
 * suites. Not a test file: loaded via require_once.
 *
 * The FBT classes live in the `StoreDash\Services\FBT` namespace, so every
 * WordPress / WooCommerce function they call is stubbed IN that namespace:
 * PHP resolves an unqualified call to the namespaced function first, which
 * keeps these doubles independent of whatever global stubs another suite
 * loaded earlier. Per-test behaviour dispatches through `$GLOBALS['__fbt_*']`.
 *
 * @package StoreDash\Tests\FBT
 */

namespace StoreDash\Services\FBT {

	/**
	 * What `wp_send_json_success()` / `wp_send_json_error()` would have sent.
	 * Thrown, because the real functions end the request.
	 */
	class FBT_Test_Json_Response extends \Exception {

		/** @var bool */
		public $ok;
		/** @var mixed */
		public $data;
		/** @var int|null */
		public $status;

		public function __construct( $ok, $data, $status ) {
			parent::__construct( 'json response' );
			$this->ok     = $ok;
			$this->data   = $data;
			$this->status = $status;
		}
	}

	function add_action( $hook, $callback = null, $priority = 10, $args = 1 ) {
		$GLOBALS['__fbt_hooks'][] = array( $hook, $callback, $priority );
		return true;
	}

	function add_filter( $hook, $callback = null, $priority = 10, $args = 1 ) {
		$GLOBALS['__fbt_hooks'][] = array( $hook, $callback, $priority );
		return true;
	}

	function add_shortcode( $tag, $callback ) {
		return true;
	}

	function get_post_meta( $post_id, $key = '', $single = false ) {
		// Opt-in: several stored rows for one key (duplicate meta rows on a
		// legacy store), oldest first — `__fbt_meta` holds one value per key.
		$rows = $GLOBALS['__fbt_meta_rows'][ (int) $post_id ][ $key ] ?? null;
		if ( is_array( $rows ) ) {
			if ( $single ) {
				return isset( $rows[0] ) ? $rows[0] : '';
			}
			return $rows;
		}

		$value = $GLOBALS['__fbt_meta'][ (int) $post_id ][ $key ] ?? null;
		if ( null === $value ) {
			return $single ? '' : array();
		}
		return $single ? $value : array( $value );
	}

	function update_postmeta_cache( $ids ) {}

	function _prime_post_caches( $ids, $terms = true, $meta = true ) {}

	function update_object_term_cache( $ids, $type ) {}

	function wc_get_product( $id ) {
		return $GLOBALS['__fbt_products'][ (int) $id ] ?? false;
	}

	function WC() {
		return $GLOBALS['__fbt_wc'];
	}

	function wc_load_cart() {}

	function wc_clear_notices() {
		$GLOBALS['__fbt_notices'] = array();
	}

	// Queued shopper notices, as wc_add_notice() keeps them in the session.
	function wc_add_notice( $message, $notice_type = 'success', $data = array() ) {
		$GLOBALS['__fbt_notices'][] = array( $notice_type, $message );
	}

	// WooCommerce 3.9+ shape: [ [ 'notice' => string, 'data' => array ], … ].
	function wc_get_notices( $notice_type = '' ) {
		$out = array();
		foreach ( (array) ( $GLOBALS['__fbt_notices'] ?? array() ) as $queued ) {
			if ( '' === $notice_type || $notice_type === $queued[0] ) {
				$out[] = array(
					'notice' => $queued[1],
					'data'   => array(),
				);
			}
		}
		return $out;
	}

	// Pass-through unless a test registers `$GLOBALS['__fbt_filters'][ $hook ]`.
	// Every call is recorded with the exact arguments it was given.
	function apply_filters( $hook, $value, ...$args ) {
		$GLOBALS['__fbt_filter_calls'][] = array_merge( array( $hook, $value ), $args );

		$callback = $GLOBALS['__fbt_filters'][ $hook ] ?? null;

		return is_callable( $callback ) ? $callback( $value, ...$args ) : $value;
	}

	function check_ajax_referer( $action, $query_arg = false, $die = true ) {
		return true;
	}

	function wp_send_json_error( $data = null, $status = null ) {
		throw new FBT_Test_Json_Response( false, $data, $status );
	}

	function wp_send_json_success( $data = null, $status = null ) {
		throw new FBT_Test_Json_Response( true, $data, $status );
	}

	function wp_unslash( $value ) {
		return is_string( $value ) ? stripslashes( $value ) : $value;
	}

	function absint( $value ) {
		return abs( (int) $value );
	}

	function sanitize_title( $title ) {
		return strtolower( trim( preg_replace( '/[^A-Za-z0-9_\-]+/', '-', (string) $title ), '-' ) );
	}

	function __( $text, $domain = 'default' ) {
		return $text;
	}

	function esc_attr( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}

	function esc_html( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}

	function wp_kses_post( $html ) {
		return $html;
	}

	function wc_price( $price ) {
		return '<span class="amount">' . number_format( (float) $price, 2, '.', ',' ) . '</span>';
	}

	function checked( $checked, $current = true, $display = true ) {
		if ( (bool) $checked === (bool) $current ) {
			echo " checked='checked'";
		}
	}

	function disabled( $disabled, $current = true, $display = true ) {
		if ( (bool) $disabled === (bool) $current ) {
			echo " disabled='disabled'";
		}
	}

	function wp_get_attachment_image( $id, $size = 'thumbnail', $icon = false, $attr = '' ) {
		return '';
	}

	// --- FBT_Placement::register_assets() -----------------------------------.

	function wp_style_is( $handle, $status = 'enqueued' ) {
		return false;
	}

	function wp_script_is( $handle, $status = 'enqueued' ) {
		return false;
	}

	function wp_register_style( $handle, $src = '', $deps = array(), $ver = false, $media = 'all' ) {
		return true;
	}

	function wp_register_script( $handle, $src = '', $deps = array(), $ver = false, $args = array() ) {
		return true;
	}

	function wp_localize_script( $handle, $object_name, $l10n ) {
		$GLOBALS['__fbt_localized'][ $object_name ] = $l10n;
		return true;
	}

	function admin_url( $path = '' ) {
		return 'https://shop.test/wp-admin/' . $path;
	}

	function wp_create_nonce( $action = -1 ) {
		return 'nonce-' . $action;
	}

	// Store currency settings, as WooCommerce returns them (entities included).
	function wc_get_price_decimals() {
		return $GLOBALS['__fbt_currency']['decimals'];
	}

	function wc_get_price_decimal_separator() {
		return $GLOBALS['__fbt_currency']['decimal_separator'];
	}

	function wc_get_price_thousand_separator() {
		return $GLOBALS['__fbt_currency']['thousand_separator'];
	}

	function get_woocommerce_currency_symbol( $currency = '' ) {
		return $GLOBALS['__fbt_currency']['symbol'];
	}

	function get_woocommerce_price_format() {
		return $GLOBALS['__fbt_currency']['format'];
	}
}

namespace {

	// FBT_Placement guards on these with function_exists(), which only sees
	// global functions. The namespaced doubles above are the ones called.
	if ( ! function_exists( 'get_woocommerce_price_format' ) ) {
		function get_woocommerce_price_format() {
			return '%1$s%2$s';
		}
	}

	if ( ! function_exists( 'get_woocommerce_currency_symbol' ) ) {
		function get_woocommerce_currency_symbol( $currency = '' ) {
			return '';
		}
	}

	if ( ! defined( 'STOREDASH_URL' ) ) {
		define( 'STOREDASH_URL', 'https://shop.test/wp-content/plugins/storedash/' );
	}

	if ( ! defined( 'STOREDASH_VERSION' ) ) {
		define( 'STOREDASH_VERSION', '0.0.0-test' );
	}

	if ( ! class_exists( 'WC_Product_Variation' ) ) {
		class WC_Product_Variation extends WC_Product {
		}
	}

	/**
	 * The product surface the FBT classes touch. Shared by the simple /
	 * variable doubles and (via the trait) the variation double.
	 */
	trait FBT_Test_Product_Surface {

		// Prefixed so they can never clash with a property the shared
		// WC_Product stub in tests/bootstrap.php grows later.
		/** @var bool */
		public $fbt_purchasable = true;
		/** @var bool */
		public $fbt_in_stock = true;
		/** @var string */
		public $fbt_name = 'Product';

		public function is_purchasable() {
			return $this->fbt_purchasable;
		}

		public function is_in_stock() {
			return $this->fbt_in_stock;
		}

		public function get_name() {
			return $this->fbt_name;
		}

		public function get_image_id() {
			return 0;
		}

		public function get_type() {
			return $this->type;
		}

		// Like WC_Product::is_type(): a string or a list of types.
		public function is_type( $type ) {
			return is_array( $type ) ? in_array( $this->type, $type, true ) : $this->type === $type;
		}
	}

	class FBT_Test_Product extends WC_Product {
		use FBT_Test_Product_Surface;
	}

	class FBT_Test_Variation extends WC_Product_Variation {
		use FBT_Test_Product_Surface;

		/** @var array<string,string> `attribute_*` => value ('' = "Any"). */
		public $fbt_variation_attributes = array();

		public function __construct( $id = 0, $parent_id = 0 ) {
			parent::__construct( $id );
			$this->type      = 'variation';
			$this->parent_id = (int) $parent_id;
		}

		// Like WC_Product_Variation::get_variation_attributes().
		public function get_variation_attributes( $with_prefix = true ) {
			return $this->fbt_variation_attributes;
		}
	}

	/**
	 * Cart double. Records every add_to_cart() call with the exact arguments
	 * it was given, and mirrors the one WooCommerce gate these suites care
	 * about: WC_Cart::add_to_cart() refuses a variable product that arrives
	 * without a variation id (it throws, catches, and returns false).
	 */
	class FBT_Test_Cart {

		/** @var array<int, array> */
		public $calls = array();
		/** @var array<string, array> */
		public $cart_contents = array();

		public function add_to_cart( $product_id = 0, $quantity = 1, $variation_id = 0, $variation = array(), $cart_item_data = array() ) {
			$this->calls[] = func_get_args();

			$product = \StoreDash\Services\FBT\wc_get_product( $product_id );
			if ( ! $product || ( ! $variation_id && $product->is_type( 'variable' ) ) ) {
				return false;
			}

			$key                         = 'key_' . $product_id . '_' . $variation_id;
			$this->cart_contents[ $key ] = array_merge(
				array(
					'product_id'   => $product_id,
					'variation_id' => $variation_id,
					'variation'    => $variation,
					'quantity'     => $quantity,
				),
				$cart_item_data
			);

			return $key;
		}

		public function calculate_totals() {}

		// Like WC_Cart::get_cart(): the lines, keyed by cart item key.
		public function get_cart() {
			return $this->cart_contents;
		}

		public function get_cart_contents_count() {
			return count( $this->cart_contents );
		}

		public function get_cart_hash() {
			return 'hash';
		}
	}

	require_once __DIR__ . '/../../inc/services/fbt/class-fbt-config.php';
	require_once __DIR__ . '/../../inc/services/fbt/class-fbt-data.php';
	require_once __DIR__ . '/../../inc/services/fbt/class-fbt-renderer.php';
	require_once __DIR__ . '/../../inc/services/fbt/class-fbt-cart.php';
	require_once __DIR__ . '/../../inc/services/fbt/class-fbt-placement.php';
}
