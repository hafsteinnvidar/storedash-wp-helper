<?php
/**
 * The Store API product-price filters must never reach a cart charge.
 *
 * They swap `get_price()` for the DISPLAY-context discount price, which skips
 * the cart gates (disable_with_coupons, cart conditions) and ignores what the
 * cart orchestrator decided for a line. They used to be attached on
 * `rest_pre_dispatch` and never removed. WordPress fires that filter for every
 * sub-request of a batch — including one that matches no route — so a public
 * Store API batch of `POST /wc/store/v1/products` (no such handler) followed
 * by `/wc/store/v1/checkout` priced the cart through the display filters: a
 * "not with coupons" rule stacked on a coupon, a BOGO paid line was cut too.
 *
 * The filters are now attached only while a matched product route's own
 * callback runs, and stand down while cart totals are being calculated.
 *
 * @package StoreDash\Tests\Discounts
 */

namespace StoreDash\Discounts\Blocks {
	// Hook doubles in the namespace of the class under test: PHP resolves an
	// unqualified call there first, so these win no matter which global stubs
	// another suite loaded.
	if ( ! function_exists( __NAMESPACE__ . '\\add_filter' ) ) {
		function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
			foreach ( $GLOBALS['__store_api_test_filters'][ $hook ] ?? array() as $entry ) {
				if ( $entry['callback'] === $callback && $entry['priority'] === $priority ) {
					return true; // WordPress keeps one registration per callback + priority.
				}
			}
			$GLOBALS['__store_api_test_filters'][ $hook ][] = array(
				'callback' => $callback,
				'priority' => $priority,
				'args'     => $accepted_args,
			);
			return true;
		}

		function remove_filter( $hook, $callback, $priority = 10 ) {
			$removed = false;
			foreach ( $GLOBALS['__store_api_test_filters'][ $hook ] ?? array() as $index => $entry ) {
				if ( $entry['callback'] === $callback && $entry['priority'] === $priority ) {
					unset( $GLOBALS['__store_api_test_filters'][ $hook ][ $index ] );
					$removed = true;
				}
			}
			if ( empty( $GLOBALS['__store_api_test_filters'][ $hook ] ) ) {
				unset( $GLOBALS['__store_api_test_filters'][ $hook ] );
			}
			return $removed;
		}

		function did_action( $hook ) {
			return (int) ( $GLOBALS['__store_api_test_did_action'][ $hook ] ?? 0 );
		}
	}
}

namespace {
	// The cart-calculating guard checks that did_action() exists at all.
	if ( ! function_exists( 'did_action' ) ) {
		function did_action( $hook ) {
			return 0;
		}
	}
}

namespace StoreDash\Tests\Discounts {

	use PHPUnit\Framework\TestCase;
	use ReflectionClass;
	use StoreDash\Discounts\Blocks\Store_API_Integration;
	use StoreDash\Discounts\Engine\Discount_Resolver;
	use WC_Product;

	require_once __DIR__ . '/../../inc/Discounts/Blocks/Store_API_Integration.php';

	/** Matcher double: every rule matches; discounts are (or are not) active. */
	final class Price_Filter_Fake_Matcher {
		/** @var bool */
		public $active = true;

		public function discount_applies_to_product( $discount, $product ) {
			return true;
		}

		public function has_active_discounts() {
			return $this->active;
		}
	}

	/** DB-handler double returning a fixed active-discount list. */
	final class Price_Filter_Fake_DB {
		/** @var array */
		public $discounts = array();

		public function get_active_discounts( $rule_type = null ) {
			return $this->discounts;
		}
	}

	/** REST request double: only the route is read. */
	final class Price_Filter_Request {
		/** @var string */
		private $route;

		public function __construct( $route ) {
			$this->route = $route;
		}

		public function get_route() {
			return $this->route;
		}
	}

	/** The integration with its Store API schema registration switched off. */
	final class Price_Filter_Integration extends Store_API_Integration {
		public function register_endpoint_data() {}
	}

	/**
	 * @covers \StoreDash\Discounts\Blocks\Store_API_Integration
	 */
	class Store_API_Price_Filter_ScopeTest extends TestCase {

		const PRICE_HOOKS = array(
			'woocommerce_product_get_price',
			'woocommerce_product_variation_get_price',
			'woocommerce_variation_prices_price',
			'woocommerce_get_variation_prices_hash',
			'woocommerce_product_is_on_sale',
		);

		/** @var Price_Filter_Fake_Matcher */
		private $matcher;

		protected function setUp(): void {
			parent::setUp();
			$GLOBALS['__store_api_test_filters']    = array();
			$GLOBALS['__store_api_test_did_action'] = array();
		}

		protected function tearDown(): void {
			$GLOBALS['__test_wc_cart']              = null;
			$GLOBALS['__store_api_test_filters']    = array();
			$GLOBALS['__store_api_test_did_action'] = array();
			parent::tearDown();
		}

		/**
		 * The real integration (constructor included, so its REST hooks are the
		 * ones production registers) over a 20% product rule that must not be
		 * combined with coupons.
		 */
		private function integration() {
			$db            = new Price_Filter_Fake_DB();
			$db->discounts = array(
				(object) array(
					'id'                     => 15,
					'name'                   => 'Twenty off',
					'rule_type'              => 'product',
					'discount_type'          => 'percentage',
					'amount'                 => '20.00',
					'priority'               => 10,
					'rule_config'            => null,
					'target_ids'             => '',
					'exclude_ids'            => '',
					'conditions'             => '{}',
					'disable_on_sale'        => '0',
					'disable_lower_priority' => '0',
					'disable_with_coupons'   => '1',
					'apply_to_sale_price'    => '0',
				),
			);

			$this->matcher = new Price_Filter_Fake_Matcher();
			$integration   = new Price_Filter_Integration();
			$reflection    = new ReflectionClass( Store_API_Integration::class );

			foreach ( array(
				'matcher'  => $this->matcher,
				'resolver' => new Discount_Resolver( $this->matcher, $db ),
			) as $name => $value ) {
				$property = $reflection->getProperty( $name );
				if ( PHP_VERSION_ID < 80100 ) {
					$property->setAccessible( true );
				}
				$property->setValue( $integration, $value );
			}

			return $integration;
		}

		private function product() {
			$product                = new WC_Product( 101 );
			$product->regular_price = '100.00';
			$product->price         = '100.00';
			return $product;
		}

		/** Run a filter through the hook double, like apply_filters(). */
		private function apply( $hook, $value, ...$args ) {
			foreach ( $GLOBALS['__store_api_test_filters'][ $hook ] ?? array() as $entry ) {
				$value = call_user_func_array( $entry['callback'], array_slice( array_merge( array( $value ), $args ), 0, $entry['args'] ) );
			}
			return $value;
		}

		/** What WC_Cart_Totals reads for a cart line: get_price() through its filter. */
		private function cart_line_price( WC_Product $product ) {
			return (float) $this->apply( 'woocommerce_product_get_price', $product->get_price(), $product );
		}

		private function attached_price_hooks() {
			return array_values( array_intersect( self::PRICE_HOOKS, array_keys( $GLOBALS['__store_api_test_filters'] ) ) );
		}

		/** WooCommerce is inside WC_Cart::calculate_totals(). */
		private function start_calculating_totals() {
			$GLOBALS['__store_api_test_did_action']['woocommerce_before_calculate_totals'] = 1;
			$GLOBALS['__store_api_test_did_action']['woocommerce_after_calculate_totals']  = 0;
		}

		private function shopper_has_a_coupon() {
			$cart                      = new \Fake_WC_Cart();
			$cart->applied_coupons     = array( 'SAVE10' );
			$GLOBALS['__test_wc_cart'] = $cart;
		}

		public function test_batch_sub_request_for_an_unmatched_products_route_cannot_reprice_the_cart() {
			$integration = $this->integration();
			$product     = $this->product();
			$this->shopper_has_a_coupon();

			// The cart engine refuses the rule because of the coupon.
			$resolver = ( new ReflectionClass( Store_API_Integration::class ) )->getProperty( 'resolver' );
			if ( PHP_VERSION_ID < 80100 ) {
				$resolver->setAccessible( true );
			}
			$this->assertNull( $resolver->getValue( $integration )->resolve( $product, 1, 'cart' ) );

			// Batch sub-request 1 — POST /wc/store/v1/products matches no handler:
			// WordPress fires rest_pre_dispatch for it and never reaches a callback.
			$this->apply( 'rest_pre_dispatch', null, null, new Price_Filter_Request( '/wc/store/v1/products' ) );

			// Batch sub-request 2 — checkout: WC_Cart::calculate_totals() runs.
			$this->start_calculating_totals();

			$this->assertSame(
				100.0,
				$this->cart_line_price( $product ),
				'Leaked display filter discounted a cart line despite disable_with_coupons + an applied coupon'
			);
			$this->assertSame( array(), $this->attached_price_hooks() );
		}

		public function test_price_filters_live_only_while_a_matched_product_route_callback_runs() {
			$integration = $this->integration();
			$product     = $this->product();
			$request     = new Price_Filter_Request( '/wc/store/v1/products/101' );

			$this->assertSame( array(), $this->attached_price_hooks() );

			// respond_to_request(): before the route callback.
			$this->assertSame( 'response', $this->apply( 'rest_request_before_callbacks', 'response', array(), $request ) );
			$this->assertSame( self::PRICE_HOOKS, $this->attached_price_hooks() );
			// The product response is built here — at the discounted price.
			$this->assertSame( 80.0, $this->cart_line_price( $product ) );
			$this->assertTrue( $this->apply( 'woocommerce_product_is_on_sale', false, $product ) );

			// respond_to_request(): after the route callback.
			$this->assertSame( 'response', $this->apply( 'rest_request_after_callbacks', 'response', array(), $request ) );
			$this->assertSame( array(), $this->attached_price_hooks() );
			$this->assertSame( 100.0, $this->cart_line_price( $product ) );
		}

		public function test_nested_product_requests_keep_the_filters_until_the_outer_one_ends() {
			$this->integration();
			$outer = new Price_Filter_Request( '/wc/store/v1/products' );
			$inner = new Price_Filter_Request( '/wc/store/v1/products/101' );

			$this->apply( 'rest_request_before_callbacks', null, array(), $outer );
			$this->apply( 'rest_request_before_callbacks', null, array(), $inner );
			$this->apply( 'rest_request_after_callbacks', null, array(), $inner );
			$this->assertSame( self::PRICE_HOOKS, $this->attached_price_hooks() );

			$this->apply( 'rest_request_after_callbacks', null, array(), $outer );
			$this->assertSame( array(), $this->attached_price_hooks() );
		}

		/**
		 * @dataProvider routes_that_must_not_attach
		 */
		public function test_other_routes_never_attach_the_price_filters( $route ) {
			$this->integration();
			$request = new Price_Filter_Request( $route );

			$this->apply( 'rest_pre_dispatch', null, null, $request );
			$this->apply( 'rest_request_before_callbacks', null, array(), $request );
			$this->assertSame( array(), $this->attached_price_hooks() );

			$this->apply( 'rest_request_after_callbacks', null, array(), $request );
			$this->assertSame( array(), $this->attached_price_hooks() );
		}

		public function routes_that_must_not_attach() {
			return array(
				'store cart'     => array( '/wc/store/v1/cart' ),
				'store checkout' => array( '/wc/store/v1/checkout' ),
				'store batch'    => array( '/wc/store/v1/batch' ),
				'wc/v3 products' => array( '/wc/v3/products' ),
			);
		}

		public function test_product_route_attaches_nothing_when_no_discount_is_active() {
			$this->integration();
			$this->matcher->active = false;
			$request               = new Price_Filter_Request( '/wc/store/v1/products' );

			$this->apply( 'rest_request_before_callbacks', null, array(), $request );
			$this->assertSame( array(), $this->attached_price_hooks() );

			$this->apply( 'rest_request_after_callbacks', null, array(), $request );
			$this->assertSame( array(), $this->attached_price_hooks() );
		}

		public function test_filters_stand_down_while_cart_totals_are_calculating() {
			$integration = $this->integration();
			$product     = $this->product();
			$this->shopper_has_a_coupon();

			// Outside a totals run the display price is returned, as before.
			$this->assertSame( 80.0, (float) $integration->filter_product_price( '100.00', $product ) );
			$this->assertSame( 80.0, (float) $integration->filter_variation_prices_price( '100.00', $product ) );
			$this->assertTrue( $integration->filter_product_is_on_sale( false, $product ) );

			$this->start_calculating_totals();

			$this->assertSame( '100.00', $integration->filter_product_price( '100.00', $product ) );
			$this->assertSame( '100.00', $integration->filter_variation_prices_price( '100.00', $product ) );
			$this->assertFalse( $integration->filter_product_is_on_sale( false, $product ) );
			$this->assertTrue( $integration->filter_product_is_on_sale( true, $product ) );

			// Totals finished: display behaviour is back.
			$GLOBALS['__store_api_test_did_action']['woocommerce_after_calculate_totals'] = 1;
			$this->assertSame( 80.0, (float) $integration->filter_product_price( '100.00', $product ) );
		}
	}
}
