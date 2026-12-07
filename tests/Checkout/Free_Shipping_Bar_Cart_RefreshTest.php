<?php
/**
 * Classic cart: the free-shipping bar must follow the cart after an AJAX
 * update (quantity change, coupon, item removed).
 *
 * The bar prints on `woocommerce_before_cart`, which WooCommerce's cart
 * template fires OUTSIDE `<form class="woocommerce-cart-form">`. cart.js only
 * swaps that form (and `.cart_totals`) after an update, so the bar kept the
 * old amount until a full reload. The fix keeps the bar where it is and adds
 * an inert, freshly rendered copy inside the form (`woocommerce_cart_actions`)
 * plus a small script on WooCommerce's `updated_wc_div` event that puts the
 * copy in place.
 *
 * Also pins what must NOT change: the first render of the bar, the block
 * cart path, and the fragment filter.
 *
 * The bar class lives in `StoreDash\Checkout\FreeShipping`, so its WordPress /
 * WooCommerce calls are stubbed in that namespace (PHP resolves an
 * unqualified call there first) — nothing is added to the global namespace.
 *
 * @package StoreDash\Tests\Checkout
 */

namespace StoreDash\Checkout\FreeShipping {

	// The class guards its conditional tags with function_exists(), which
	// only looks at global functions: answer for the doubles defined below.
	function function_exists( $name ) {
		return \function_exists( __NAMESPACE__ . '\\' . $name ) || \function_exists( $name );
	}

	function add_action( $hook, $callback = null, $priority = 10, $args = 1 ) {
		$GLOBALS['__fs_hooks'][] = array( $hook, $callback, $priority );
		return true;
	}

	function add_filter( $hook, $callback = null, $priority = 10, $args = 1 ) {
		$GLOBALS['__fs_hooks'][] = array( $hook, $callback, $priority );
		return true;
	}

	function is_admin() {
		return false;
	}

	function is_order_received_page() {
		return false;
	}

	// Page context: `$GLOBALS['__fs_page']` = { cart, checkout, block }.
	function is_cart() {
		return ! empty( $GLOBALS['__fs_page']['cart'] );
	}

	function is_checkout() {
		return ! empty( $GLOBALS['__fs_page']['checkout'] );
	}

	function is_page() {
		return ! empty( $GLOBALS['__fs_page']['cart'] ) || ! empty( $GLOBALS['__fs_page']['checkout'] );
	}

	function get_queried_object() {
		return new \stdClass();
	}

	function has_block( $block_name, $post = null ) {
		return ( $GLOBALS['__fs_page']['block'] ?? '' ) === $block_name;
	}

	function wp_enqueue_style( $handle, $src = '', $deps = array(), $ver = false, $media = 'all' ) {
		$GLOBALS['__fs_assets']['styles'][] = $handle;
	}

	function wp_enqueue_script( $handle, $src = '', $deps = array(), $ver = false, $args = array() ) {
		$GLOBALS['__fs_assets']['scripts'][ $handle ] = $src;
	}

	function wp_localize_script( $handle, $object_name, $l10n ) {
		$GLOBALS['__fs_assets']['localized'][ $object_name ] = $l10n;
		return true;
	}

	function wp_add_inline_script( $handle, $data, $position = 'after' ) {
		$GLOBALS['__fs_assets']['inline'][] = array( $handle, $data, $position );
		return true;
	}

	function esc_attr( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}

	function esc_html( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}

	function __( $text, $domain = 'default' ) {
		return $text;
	}

	function wc_get_price_decimals() {
		return 0;
	}

	function wc_price( $price ) {
		return '<span class="amount">' . number_format( (float) $price, 0, ',', '.' ) . ' kr.</span>';
	}

	function WC() {
		$wc       = new \stdClass();
		$wc->cart = $GLOBALS['__fs_cart'];
		return $wc;
	}
}

namespace {

	use PHPUnit\Framework\TestCase;
	use StoreDash\Checkout\Config;
	use StoreDash\Checkout\FreeShipping\Free_Shipping_Bar;

	require_once __DIR__ . '/checkout-stubs.php';

	if ( ! defined( 'STOREDASH_URL' ) ) {
		define( 'STOREDASH_URL', 'https://shop.test/wp-content/plugins/storedash/' );
	}
	if ( ! defined( 'STOREDASH_VERSION' ) ) {
		define( 'STOREDASH_VERSION', '0.0.0-test' );
	}

	require_once __DIR__ . '/../../inc/Checkout/FreeShipping/Free_Shipping_Bar.php';

	/**
	 * The slice of WC_Cart the bar reads.
	 */
	class Free_Shipping_Bar_Test_Cart {

		/** @var float */
		public $subtotal = 0.0;

		public function get_subtotal() {
			return $this->subtotal;
		}

		public function get_subtotal_tax() {
			return 0.0;
		}

		public function get_discount_total() {
			return 0.0;
		}

		public function get_discount_tax() {
			return 0.0;
		}

		public function is_empty() {
			return false;
		}

		public function display_prices_including_tax() {
			return false;
		}
	}

	class Free_Shipping_Bar_Cart_RefreshTest extends TestCase {

		// Threshold 10 000, cart 6 000: exactly what the bar prints today.
		const BAR_AT_6000 = '<div class="storedash-fs-bar" role="status" aria-live="polite" style="">'
			. '<div class="storedash-fs-bar__text">Add <span class="amount">4.000 kr.</span> more for free shipping</div>'
			. '<div class="storedash-fs-bar__track"><div class="storedash-fs-bar__fill" style="width:60%"></div></div>'
			. '</div>';

		/** @var Free_Shipping_Bar_Test_Cart */
		private $cart;

		protected function setUp(): void {
			$this->cart           = new Free_Shipping_Bar_Test_Cart();
			$this->cart->subtotal = 6000.0;

			$GLOBALS['__fs_cart']   = $this->cart;
			$GLOBALS['__fs_hooks']  = array();
			$GLOBALS['__fs_assets'] = array();
			$GLOBALS['__fs_page']   = array( 'cart' => true );
		}

		/**
		 * Build the bar with the given `show_on` surfaces.
		 *
		 * @param array $show_on Surfaces.
		 * @return Free_Shipping_Bar
		 */
		private function bar( array $show_on = array( 'cart' ) ): Free_Shipping_Bar {
			$GLOBALS['__seo_options'] = array(
				Config::OPTION => array(
					'free_shipping_bar' => array(
						'enabled'   => true,
						'threshold' => 10000,
						'show_on'   => $show_on,
					),
				),
			);
			Config::flush_cache();

			return new Free_Shipping_Bar();
		}

		/**
		 * Callbacks the bar registered on a hook.
		 *
		 * @param string $hook Hook name.
		 * @return callable[]
		 */
		private function callbacks_on( string $hook ): array {
			$found = array();
			foreach ( $GLOBALS['__fs_hooks'] as $registered ) {
				if ( $hook === $registered[0] ) {
					$found[] = $registered[1];
				}
			}

			return $found;
		}

		/**
		 * Everything the bar prints on a hook.
		 *
		 * @param string $hook Hook name.
		 * @return string
		 */
		private function output_of( string $hook ): string {
			ob_start();
			foreach ( $this->callbacks_on( $hook ) as $callback ) {
				call_user_func( $callback );
			}

			return (string) ob_get_clean();
		}

		public function test_first_render_on_the_cart_page_is_unchanged(): void {
			$bar = $this->bar();

			$this->assertSame( array( array( $bar, 'render_cart' ) ), $this->callbacks_on( 'woocommerce_before_cart' ) );
			$this->assertSame( self::BAR_AT_6000, $this->output_of( 'woocommerce_before_cart' ) );
		}

		public function test_cart_form_carries_a_fresh_copy_of_the_bar_for_cartjs_to_swap_in(): void {
			$this->bar();

			// `woocommerce_cart_actions` fires inside <form class="woocommerce-cart-form">,
			// the region cart.js replaces after every AJAX cart update.
			$this->assertSame(
				'<template class="storedash-fs-bar-fresh">' . self::BAR_AT_6000 . '</template>',
				$this->output_of( 'woocommerce_cart_actions' ),
				'Nothing inside the swapped cart form carries the bar, so it goes stale after a cart update.'
			);

			// The shopper raises the quantity: 6 000 -> 12 000. The form WooCommerce
			// swaps in now carries the unlocked bar.
			$this->cart->subtotal = 12000.0;
			$fresh                = $this->output_of( 'woocommerce_cart_actions' );

			$this->assertStringContainsString( 'class="storedash-fs-bar is-unlocked"', $fresh );
			$this->assertStringContainsString( 'You&#039;ve unlocked free shipping', $fresh );
			$this->assertStringContainsString( 'style="width:100%"', $fresh );
		}

		public function test_classic_cart_page_gets_the_swap_script_after_wc_cart(): void {
			$this->bar()->prepare_page();

			$inline = $GLOBALS['__fs_assets']['inline'] ?? array();

			$this->assertCount( 1, $inline, 'No script moves the fresh bar into place after cart.js updates the cart.' );
			$this->assertSame( 'wc-cart', $inline[0][0] );
			$this->assertStringContainsString( 'updated_wc_div', $inline[0][1] );
			$this->assertStringContainsString( 'template.storedash-fs-bar-fresh', $inline[0][1] );
			$this->assertStringContainsString( '.storedash-fs-bar', $inline[0][1] );

			// Classic cart still loads the stylesheet only — no block script.
			$this->assertSame( array( 'storedash-checkout-bar' ), $GLOBALS['__fs_assets']['styles'] );
			$this->assertArrayNotHasKey( 'scripts', $GLOBALS['__fs_assets'] );
		}

		public function test_block_cart_path_is_untouched(): void {
			$GLOBALS['__fs_page'] = array(
				'cart'  => true,
				'block' => 'woocommerce/cart',
			);
			$bar                  = $this->bar();
			$bar->prepare_page();

			$this->assertArrayNotHasKey( 'inline', $GLOBALS['__fs_assets'] );
			$this->assertSame( array( 'storedash-checkout-bar' ), array_keys( $GLOBALS['__fs_assets']['scripts'] ) );
			$this->assertSame( 'cart', $GLOBALS['__fs_assets']['localized']['storedashFsBar']['surface'] );
			$this->assertSame(
				'<template id="storedash-fs-bar-tpl">' . self::BAR_AT_6000 . '</template>',
				$this->output_of( 'wp_footer' )
			);
		}

		public function test_bar_shown_only_on_checkout_adds_nothing_to_the_cart(): void {
			$bar = $this->bar( array( 'checkout' ) );
			$bar->prepare_page();

			$this->assertSame( '', $this->output_of( 'woocommerce_before_cart' ) );
			$this->assertSame( '', $this->output_of( 'woocommerce_cart_actions' ) );
			$this->assertArrayNotHasKey( 'inline', $GLOBALS['__fs_assets'] );
		}

		public function test_classic_checkout_page_gets_no_cart_script(): void {
			$GLOBALS['__fs_page'] = array( 'checkout' => true );
			$this->bar( array( 'cart', 'checkout' ) )->prepare_page();

			$this->assertArrayNotHasKey( 'inline', $GLOBALS['__fs_assets'] );
			$this->assertSame( self::BAR_AT_6000, $this->output_of( 'woocommerce_before_checkout_form' ) );
		}

		public function test_fragment_filter_still_adds_nothing_outside_a_cart_or_checkout_page(): void {
			// A wc-ajax fragment refresh is neither page: the cart refresh does
			// not go through fragments, and they are not widened for it.
			$GLOBALS['__fs_page'] = array();
			$fragments            = array( 'div.widget_shopping_cart_content' => '<div></div>' );

			$this->assertSame( $fragments, $this->bar()->add_fragment( $fragments ) );
		}
	}
}
