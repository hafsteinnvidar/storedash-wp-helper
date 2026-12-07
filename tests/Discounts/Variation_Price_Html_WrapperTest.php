<?php
/**
 * The price shown when a shopper picks a variation must keep WooCommerce's
 * `<span class="price">` wrapper.
 *
 * WooCommerce builds a variation's `price_html` as
 * `'<span class="price">' . $variation->get_price_html() . '</span>'`
 * (WC_Product_Variable::get_available_variation). Dynamic_Price_Display then
 * replaced it with the discounted sale markup alone, without the wrapper — so
 * WooCommerce's and the theme's `.price` rules (struck-through old price, bold
 * new price, colour, size) stopped matching the selected-variation price of a
 * discounted product.
 *
 * @package StoreDash\Tests\Discounts
 */

namespace StoreDash\Discounts\Engine {
	// WooCommerce doubles in the namespace of the class under test, so they are
	// the ones it calls whatever global stubs other suites define.
	if ( ! function_exists( __NAMESPACE__ . '\\wc_get_price_to_display' ) ) {
		function wc_get_price_to_display( $product, $args = array() ) {
			return isset( $args['price'] ) ? (float) $args['price'] : (float) $product->get_price();
		}
	}
	if ( ! function_exists( __NAMESPACE__ . '\\wc_format_sale_price' ) ) {
		function wc_format_sale_price( $regular_price, $sale_price ) {
			return '<del aria-hidden="true">' . $regular_price . '</del> <ins aria-hidden="true">' . $sale_price . '</ins>';
		}
	}
	if ( ! function_exists( __NAMESPACE__ . '\\is_cart' ) ) {
		function is_cart() {
			return ! empty( $GLOBALS['__test_is_cart_page'] );
		}
	}
	if ( ! function_exists( __NAMESPACE__ . '\\is_checkout' ) ) {
		function is_checkout() {
			return false;
		}
	}
}

namespace StoreDash\Tests\Discounts {

	use PHPUnit\Framework\TestCase;
	use ReflectionClass;
	use StoreDash\Discounts\Engine\Discount_Resolver;
	use StoreDash\Discounts\Engine\Dynamic_Price_Display;
	use WC_Product;

	/** Variation double with a price suffix, like a real product. */
	final class Wrapper_Test_Variation extends WC_Product {

		/** @var string */
		public $suffix = '';

		public function get_price_suffix() {
			return $this->suffix;
		}
	}

	/** Resolver with the rulebook stubbed: product id => result. */
	final class Wrapper_Test_Resolver extends Discount_Resolver {

		/** @var array product_id => result object. */
		public $results = array();

		public function __construct() {}

		public function resolve( $product, $quantity = 1, $context = 'display', $cart_item_key = null ) {
			return $this->results[ $product->get_id() ] ?? null;
		}
	}

	/**
	 * Runs in its own process: the Auth suites define REST_REQUEST for the whole
	 * PHPUnit process, and every method under test stands down on a REST request.
	 *
	 * @covers \StoreDash\Discounts\Engine\Dynamic_Price_Display::modify_variation_data
	 * @runTestsInSeparateProcesses
	 * @preserveGlobalState disabled
	 */
	class Variation_Price_Html_WrapperTest extends TestCase {

		/** @var Dynamic_Price_Display */
		private $display;

		/** @var Wrapper_Test_Resolver */
		private $resolver;

		protected function setUp(): void {
			parent::setUp();
			unset( $GLOBALS['__test_is_cart_page'] );

			$this->resolver = new Wrapper_Test_Resolver();

			$reflection    = new ReflectionClass( Dynamic_Price_Display::class );
			$this->display = $reflection->newInstanceWithoutConstructor();

			$matcher = new class() {
				public function has_active_discounts() {
					return true;
				}
			};

			foreach ( array(
				'resolver' => $this->resolver,
				'matcher'  => $matcher,
			) as $name => $value ) {
				$property = $reflection->getProperty( $name );
				if ( PHP_VERSION_ID < 80100 ) {
					$property->setAccessible( true );
				}
				$property->setValue( $this->display, $value );
			}
		}

		protected function tearDown(): void {
			unset( $GLOBALS['__test_is_cart_page'] );
			parent::tearDown();
		}

		private function variation( $id, $suffix = '' ) {
			$variation                = new Wrapper_Test_Variation( $id );
			$variation->type          = 'variation';
			$variation->regular_price = '1000';
			$variation->price         = '1000';
			$variation->suffix        = $suffix;
			return $variation;
		}

		private function discounted( $id, $unit = 800.0, $base = 1000.0 ) {
			$this->resolver->results[ $id ] = (object) array(
				'unit_price'   => $unit,
				'base_price'   => $base,
				'display_base' => $base,
				'kind'         => 'price',
				'discount'     => (object) array(
					'name'          => 'Spring',
					'amount'        => '20',
					'discount_type' => 'percentage',
				),
			);
		}

		/**
		 * The `price_html` WooCommerce itself builds for a variation whose
		 * price is shown: its filtered price HTML inside span.price.
		 *
		 * @param WC_Product $variation Variation.
		 * @return string
		 */
		private function woocommerce_price_html( $variation ) {
			$default = \wc_price( $variation->get_price() ) . $variation->get_price_suffix();

			// `woocommerce_get_price_html` → this class's own filter.
			return '<span class="price">' . $this->display->get_product_price_html( $default, $variation ) . '</span>';
		}

		public function test_discounted_variation_price_keeps_the_span_price_wrapper() {
			$variation = $this->variation( 11 );
			$this->discounted( 11 );

			$data = $this->display->modify_variation_data( array( 'price_html' => $this->woocommerce_price_html( $variation ) ), new WC_Product( 10 ), $variation );

			$this->assertSame(
				'<span class="price"><del aria-hidden="true">$1,000.00</del> <ins aria-hidden="true">$800.00</ins></span>',
				$data['price_html']
			);
		}

		public function test_result_is_exactly_what_woocommerce_builds_for_the_variation() {
			$variation = $this->variation( 12, ' <small class="woocommerce-price-suffix">incl. VAT</small>' );
			$this->discounted( 12, 750.0 );

			$woocommerce = $this->woocommerce_price_html( $variation );
			$data        = $this->display->modify_variation_data( array( 'price_html' => $woocommerce ), new WC_Product( 10 ), $variation );

			$this->assertStringContainsString( '$750.00', $woocommerce );
			$this->assertSame( $woocommerce, $data['price_html'] );
		}

		public function test_discounted_price_is_still_written_where_woocommerce_left_the_stored_price() {
			// On the cart page this class leaves `woocommerce_get_price_html`
			// alone, so WooCommerce's own price_html holds the stored price; the
			// variation data must still carry the discounted one — wrapped.
			$GLOBALS['__test_is_cart_page'] = true;
			$variation                      = $this->variation( 13 );
			$this->discounted( 13 );

			$woocommerce = $this->woocommerce_price_html( $variation );
			$this->assertSame( '<span class="price">$1,000.00</span>', $woocommerce );

			$data = $this->display->modify_variation_data( array( 'price_html' => $woocommerce ), new WC_Product( 10 ), $variation );

			$this->assertSame(
				'<span class="price"><del aria-hidden="true">$1,000.00</del> <ins aria-hidden="true">$800.00</ins></span>',
				$data['price_html']
			);
		}

		public function test_discount_data_for_scripts_is_unchanged() {
			$variation = $this->variation( 14 );
			$this->discounted( 14 );

			$data = $this->display->modify_variation_data( array(), new WC_Product( 10 ), $variation );

			$this->assertSame(
				array(
					'original_price'   => 1000.0,
					'discounted_price' => 800.0,
					'discount_name'    => 'Spring',
					'discount_amount'  => 20.0,
					'discount_type'    => 'percentage',
				),
				$data['storedash_discount']
			);
		}

		public function test_variation_without_a_discount_is_left_alone() {
			$variation = $this->variation( 15 );
			$original  = array( 'price_html' => '<span class="price">$1,000.00</span>' );

			$this->assertSame( $original, $this->display->modify_variation_data( $original, new WC_Product( 10 ), $variation ) );
		}
	}
}
