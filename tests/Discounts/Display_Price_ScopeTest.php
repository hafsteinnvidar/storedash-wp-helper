<?php
/**
 * Unit tests for the page-builder compat layer:
 * Display_Price_Scope + Elementor_Widget_Compat + WooLentor_Compat.
 *
 * Locks a merchant report (2026-11-10): WooLentor's own sale badge computes its
 * percentage from $product->get_price() / get_regular_price(), so a Storedash
 * discount — which never touches the stored price — rendered as "0%".
 *
 * @package StoreDash\Tests\Discounts
 */

namespace StoreDash\Tests\Discounts;

use PHPUnit\Framework\TestCase;
use StoreDash\Discounts\Compat\Display_Price_Scope;
use StoreDash\Discounts\Compat\WooLentor_Compat;
use StoreDash\Discounts\Engine\Discount_Resolver;
use WC_Product;

/**
 * Matcher double: every rule applies; reports active discounts.
 */
final class Scope_Fake_Matcher {

	/** @var bool */
	public $has_active = true;

	public function discount_applies_to_product( $discount, $product ) {
		return true;
	}

	public function has_active_discounts() {
		return $this->has_active;
	}
}

/**
 * DB-handler double returning a fixed active-discount list.
 */
final class Scope_Fake_DB {

	/** @var array */
	public $discounts = array();

	public function get_active_discounts( $rule_type = null ) {
		return $this->discounts;
	}
}

/**
 * Scope with the WordPress hook calls recorded instead of executed, and the
 * cart-calculation probe controllable.
 */
final class Recording_Scope extends Display_Price_Scope {

	/** @var string[] Currently attached hooks. */
	public $attached = array();

	/** @var int Total attach() calls. */
	public $attach_calls = 0;

	/** @var bool */
	public $calculating = false;

	protected function attach( $hook, $method, $args ) {
		++$this->attach_calls;
		$this->attached[] = $hook;
	}

	protected function detach( $hook, $method ) {
		$this->attached = array_values( array_diff( $this->attached, array( $hook ) ) );
	}

	protected function cart_is_calculating() {
		return $this->calculating;
	}
}

/**
 * Product whose getters run the scope's filter while it is open — exactly what
 * WooCommerce's `woocommerce_product_get_price` / `_get_sale_price` hooks do.
 * The resolver reads these same getters, which is what makes compounding
 * possible and the re-entrancy guard necessary.
 */
class Scoped_Product extends WC_Product {

	/** @var Display_Price_Scope|null */
	public $scope = null;

	public function get_price() {
		return $this->through_scope( $this->price );
	}

	public function get_sale_price() {
		return $this->through_scope( $this->sale_price );
	}

	private function through_scope( $stored ) {
		return ( $this->scope && $this->scope->is_open() ) ? $this->scope->filter_price( $stored, $this ) : $stored;
	}
}

/**
 * Variable-product double: variations carry the prices.
 */
final class Scoped_Variable_Product extends Scoped_Product {

	/** @var array get_variation_prices() shape. */
	public $variation_prices = array( 'price' => array() );

	public function __construct( $id = 0 ) {
		parent::__construct( $id );
		$this->type = 'variable';
	}

	public function get_variation_prices( $for_display = false ) {
		return $this->variation_prices;
	}
}

/**
 * Elementor widget double.
 */
final class Fake_Elementor_Widget {

	/** @var string */
	private $name;

	public function __construct( $name ) {
		$this->name = $name;
	}

	public function get_name() {
		return $this->name;
	}
}

/**
 * WooLentor adapter with the page-type probe controllable.
 */
final class Testable_WooLentor_Compat extends WooLentor_Compat {

	/** @var bool */
	public $on_cart_or_checkout = false;

	protected function is_cart_or_checkout() {
		return $this->on_cart_or_checkout;
	}

	public function supports( $name ) {
		return $this->supports_widget( $name );
	}
}

/**
 * @covers \StoreDash\Discounts\Compat\Display_Price_Scope
 * @covers \StoreDash\Discounts\Compat\Elementor_Widget_Compat
 * @covers \StoreDash\Discounts\Compat\WooLentor_Compat
 * @covers \StoreDash\Discounts\Engine\Discount_Resolver
 */
class Display_Price_ScopeTest extends TestCase {

	/** @var Scope_Fake_Matcher */
	private $matcher;

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['__test_products'] = array();
	}

	protected function tearDown(): void {
		$GLOBALS['__test_products'] = array();
		parent::tearDown();
	}

	private function discount( array $overrides = array() ) {
		return (object) array_merge(
			array(
				'id'                     => 1,
				'rule_type'              => 'store_wide',
				'discount_type'          => 'percentage',
				'amount'                 => '20.00',
				'priority'               => 10,
				'rule_config'            => null,
				'target_ids'             => '',
				'exclude_ids'            => '',
				'conditions'             => '{}',
				'disable_on_sale'        => '0',
				'disable_lower_priority' => '0',
				'disable_with_coupons'   => '0',
				'apply_to_sale_price'    => '0',
			),
			$overrides
		);
	}

	private function make_scope( array $discounts ) {
		$this->matcher = new Scope_Fake_Matcher();
		$db            = new Scope_Fake_DB();
		$db->discounts = $discounts;

		return new Recording_Scope( new Discount_Resolver( $this->matcher, $db ) );
	}

	private function product( Display_Price_Scope $scope, $regular, $sale = '', $id = 101 ) {
		$product                = new Scoped_Product( $id );
		$product->scope         = $scope;
		$product->regular_price = (string) $regular;
		$product->sale_price    = (string) $sale;
		$product->price         = '' !== (string) $sale ? (string) $sale : (string) $regular;
		return $product;
	}

	/**
	 * WooLentor's badge arithmetic, verbatim from woolentor_sale_flash().
	 */
	private function woolentor_percent( WC_Product $product ) {
		return ( 1 - round( $product->get_price() / $product->get_regular_price(), 2 ) ) * 100;
	}

	private function all_hooks() {
		return array_merge( Display_Price_Scope::HOOKS, array( Display_Price_Scope::HASH_HOOK ) );
	}

	// ── Scope lifecycle ─────────────────────────────────────────────────

	public function test_enter_attaches_every_getter_once_and_leave_detaches() {
		$scope = $this->make_scope( array() );

		$this->assertFalse( $scope->is_open() );
		$this->assertSame( array(), $scope->attached );

		$scope->enter();
		$this->assertTrue( $scope->is_open() );
		$this->assertSame( $this->all_hooks(), $scope->attached );

		$scope->leave();
		$this->assertFalse( $scope->is_open() );
		$this->assertSame( array(), $scope->attached );
	}

	public function test_nested_scopes_share_one_set_of_filters() {
		$scope = $this->make_scope( array() );

		$scope->enter();
		$scope->enter();
		$this->assertSame( count( $this->all_hooks() ), $scope->attach_calls );

		$scope->leave();
		$this->assertTrue( $scope->is_open(), 'Inner leave must not close the outer scope.' );
		$this->assertSame( $this->all_hooks(), $scope->attached );

		$scope->leave();
		$this->assertFalse( $scope->is_open() );
		$this->assertSame( array(), $scope->attached );
	}

	public function test_stray_leave_is_ignored() {
		$scope = $this->make_scope( array() );

		$scope->leave();
		$scope->enter();

		$this->assertTrue( $scope->is_open(), 'A stray leave() must not unbalance the next enter().' );
	}

	// ── The reported case ───────────────────────────────────────────────

	public function test_woolentor_badge_reads_zero_percent_outside_a_scope() {
		$scope   = $this->make_scope( array( $this->discount() ) );
		$product = $this->product( $scope, 4830 );

		// The reported bug: on sale (per our flag) yet price === regular.
		$this->assertEqualsWithDelta( 0.0, $this->woolentor_percent( $product ), 0.0001 );
	}

	public function test_woolentor_badge_reads_the_discount_inside_a_scope() {
		$scope   = $this->make_scope( array( $this->discount() ) );
		$product = $this->product( $scope, 4830 );

		$scope->enter();
		$this->assertSame( 3864.0, (float) $product->get_price() );
		$this->assertEqualsWithDelta( 20.0, $this->woolentor_percent( $product ), 0.0001 );
		$scope->leave();

		// And the stored price is the merchant's again the moment it closes.
		$this->assertSame( '4830', $product->get_price() );
	}

	public function test_sale_price_getter_is_swapped_too() {
		// Newer WooLentor grid templates compute from get_sale_price(); an empty
		// sale price would otherwise read as "100% off".
		$scope   = $this->make_scope( array( $this->discount() ) );
		$product = $this->product( $scope, 4830 );

		$this->assertSame( '', $product->get_sale_price() );

		$scope->enter();
		$this->assertSame( 3864.0, (float) $product->get_sale_price() );
		$scope->leave();

		$this->assertSame( '', $product->get_sale_price() );
	}

	// ── Never compounds, never raises ───────────────────────────────────

	public function test_rule_over_a_merchant_sale_is_priced_from_the_real_prices() {
		// 17% merchant sale (100 → 83) + 20% store-wide off regular = 80.
		$scope   = $this->make_scope( array( $this->discount() ) );
		$product = $this->product( $scope, 100, 83 );

		$scope->enter();
		$this->assertSame( 80.0, (float) $product->get_price() );
		$this->assertSame( 80.0, (float) $product->get_sale_price() );
		$scope->leave();
	}

	public function test_apply_to_sale_price_does_not_compound_on_the_swapped_sale_price() {
		// 20% off the SALE price: 90 → 72. The resolver reads get_sale_price()
		// while the scope is open; if it saw the swapped 72 it would price the
		// rule again (57.6). The re-entrancy guard hands it the real 90.
		$scope   = $this->make_scope( array( $this->discount( array( 'apply_to_sale_price' => '1' ) ) ) );
		$product = $this->product( $scope, 100, 90 );

		$scope->enter();
		$this->assertSame( 72.0, (float) $product->get_sale_price() );
		$this->assertSame( 72.0, (float) $product->get_price() );
		// Asking twice (badge + price) must not drift either.
		$this->assertSame( 72.0, (float) $product->get_price() );
		$scope->leave();
	}

	public function test_resolver_is_not_left_marked_as_resolving() {
		$scope   = $this->make_scope( array( $this->discount() ) );
		$product = $this->product( $scope, 100 );

		$scope->enter();
		$product->get_price();
		$scope->leave();

		$this->assertFalse( Discount_Resolver::is_resolving() );
	}

	public function test_stored_price_already_below_the_discount_is_kept() {
		// 5% off regular 100 = 95, but the merchant sells at 90.
		$scope   = $this->make_scope( array( $this->discount( array( 'amount' => '5.00' ) ) ) );
		$product = $this->product( $scope, 100, 90 );

		$scope->enter();
		$this->assertSame( '90', $product->get_price() );
		$this->assertSame( '90', $product->get_sale_price() );
		$scope->leave();
	}

	public function test_product_without_a_matching_rule_is_untouched() {
		$scope   = $this->make_scope( array() );
		$product = $this->product( $scope, 100 );

		$scope->enter();
		$this->assertSame( '100', $product->get_price() );
		$this->assertSame( '', $product->get_sale_price() );
		$scope->leave();
	}

	public function test_no_active_discounts_short_circuits() {
		$scope                    = $this->make_scope( array( $this->discount() ) );
		$this->matcher->has_active = false;
		$product                  = $this->product( $scope, 100 );

		$scope->enter();
		$this->assertSame( '100', $product->get_price() );
		$scope->leave();
	}

	public function test_cart_calculation_always_sees_the_stored_price() {
		$scope              = $this->make_scope( array( $this->discount() ) );
		$product            = $this->product( $scope, 100 );
		$scope->calculating = true;

		$scope->enter();
		$this->assertSame( '100', $product->get_price() );
		$this->assertSame( '', $product->get_sale_price() );
		$scope->leave();
	}

	public function test_non_product_values_pass_through() {
		$scope = $this->make_scope( array( $this->discount() ) );

		$this->assertSame( '100', $scope->filter_price( '100', null ) );
	}

	// ── Variable products ───────────────────────────────────────────────

	public function test_variable_parent_reports_its_cheapest_variations_discount_price() {
		$scope = $this->make_scope( array( $this->discount() ) );

		$cheap = $this->product( $scope, 4830, '', 201 );
		$dear  = $this->product( $scope, 6000, '', 202 );

		$GLOBALS['__test_products'] = array(
			201 => $cheap,
			202 => $dear,
		);

		// Some stores' variable parents carry a regular price of their own.
		$parent                   = new Scoped_Variable_Product( 200 );
		$parent->scope            = $scope;
		$parent->regular_price    = '4830';
		$parent->price            = '4830';
		$parent->variation_prices = array(
			'price' => array(
				201 => '4830',
				202 => '6000',
			),
		);

		$scope->enter();
		$this->assertSame( 3864.0, (float) $parent->get_price() );
		$this->assertEqualsWithDelta( 20.0, $this->woolentor_percent( $parent ), 0.0001 );
		$scope->leave();

		$this->assertSame( '4830', $parent->get_price() );
	}

	public function test_variation_price_table_reads_get_the_discount() {
		// A variable parent has no regular price, so a badge can only compute a
		// percentage from get_variation_prices(). WooCommerce builds that table
		// by passing each variation's stored price AND sale price through the
		// `woocommerce_variation_prices_*` filters, then keeps the sale price
		// only when it is identical (===) to the price.
		$scope     = $this->make_scope( array( $this->discount() ) );
		$variation = $this->product( $scope, 890, '', 301 );

		$price = $scope->filter_price( '890', $variation );
		$sale  = $scope->filter_price( '', $variation );

		$this->assertSame( 712.0, $price );
		$this->assertSame( $price, $sale, 'Price and sale price must be identical or WooCommerce drops the sale.' );
	}

	public function test_variation_price_cache_is_keyed_by_the_active_discounts() {
		$scope = $this->make_scope( array( $this->discount() ) );
		$other = $this->make_scope( array( $this->discount( array( 'amount' => '30.00' ) ) ) );

		$hash       = $scope->filter_variation_prices_hash( array( false ) );
		$other_hash = $other->filter_variation_prices_hash( array( false ) );

		$this->assertArrayHasKey( 'storedash_discount_scope', $hash );
		$this->assertNotSame( $hash['storedash_discount_scope'], $other_hash['storedash_discount_scope'] );
		$this->assertSame( 'not-an-array', $scope->filter_variation_prices_hash( 'not-an-array' ) );
	}

	// ── WooLentor adapter ───────────────────────────────────────────────

	/**
	 * @dataProvider widget_names
	 */
	public function test_woolentor_widget_matching( $name, $expected ) {
		$compat = new Testable_WooLentor_Compat( $this->make_scope( array() ) );

		$this->assertSame( $expected, $compat->supports( $name ) );
	}

	public static function widget_names() {
		return array(
			// From the original report.
			'universal product'      => array( 'woolentor-universal-product', true ),
			'product tab'            => array( 'woolentor-product-tab', true ),
			'product archive'        => array( 'woolentor-product-archive-addons', true ),
			'custom archive (Pro)'   => array( 'woolentor-custom-product-archive', true ),
			// Other product-card widgets.
			'flash sale'             => array( 'woolentor-flash-sale-product', true ),
			'related'                => array( 'wl-product-related', true ),
			'upsell'                 => array( 'wl-single-product-upsell', true ),
			'recently viewed'        => array( 'wl-recently-viewed-products', true ),
			// Cart / checkout side: priced by the cart engine, never scoped.
			'add to cart'            => array( 'wl-product-add-to-cart', false ),
			'cart table'             => array( 'wl-cart-table', false ),
			'checkout order review'  => array( 'wl-checkout-order-review', false ),
			'mini cart'              => array( 'wl-mini-cart', false ),
			// Not product cards.
			'banner'                 => array( 'woolentor-addbanner-addons', false ),
			'testimonial'            => array( 'wl-testimonial', false ),
			// Other vendors.
			'elementor pro products' => array( 'woocommerce-products', false ),
			'core heading'           => array( 'heading', false ),
		);
	}

	public function test_scope_wraps_exactly_the_matching_widget() {
		$scope  = $this->make_scope( array() );
		$compat = new Testable_WooLentor_Compat( $scope );
		$widget = new Fake_Elementor_Widget( 'woolentor-universal-product' );

		$compat->before_widget( $widget );
		$this->assertTrue( $scope->is_open() );

		$compat->after_widget( $widget );
		$this->assertFalse( $scope->is_open() );
	}

	public function test_other_widgets_neither_open_nor_close_the_scope() {
		$scope   = $this->make_scope( array() );
		$compat  = new Testable_WooLentor_Compat( $scope );
		$ours    = new Fake_Elementor_Widget( 'woolentor-product-tab' );
		$heading = new Fake_Elementor_Widget( 'heading' );

		$compat->before_widget( $heading );
		$this->assertFalse( $scope->is_open() );

		$compat->before_widget( $ours );
		// A foreign widget rendered inside ours finishes first — it must not
		// close our scope early.
		$compat->before_widget( $heading );
		$compat->after_widget( $heading );
		$this->assertTrue( $scope->is_open() );

		$compat->after_widget( $ours );
		$this->assertFalse( $scope->is_open() );
	}

	public function test_nested_matching_widgets_close_in_order() {
		$scope  = $this->make_scope( array() );
		$compat = new Testable_WooLentor_Compat( $scope );
		$outer  = new Fake_Elementor_Widget( 'woolentor-product-tab' );
		$inner  = new Fake_Elementor_Widget( 'woolentor-universal-product' );

		$compat->before_widget( $outer );
		$compat->before_widget( $inner );
		$compat->after_widget( $inner );
		$this->assertTrue( $scope->is_open() );

		$compat->after_widget( $outer );
		$this->assertFalse( $scope->is_open() );
	}

	public function test_cart_and_checkout_pages_are_never_scoped() {
		$scope                       = $this->make_scope( array() );
		$compat                      = new Testable_WooLentor_Compat( $scope );
		$compat->on_cart_or_checkout = true;
		$widget                      = new Fake_Elementor_Widget( 'woolentor-universal-product' );

		$compat->before_widget( $widget );
		$this->assertFalse( $scope->is_open() );

		// The matching after_render must not unbalance anything.
		$compat->after_widget( $widget );
		$this->assertFalse( $scope->is_open() );
	}

	public function test_garbage_widget_arguments_are_ignored() {
		$scope  = $this->make_scope( array() );
		$compat = new Testable_WooLentor_Compat( $scope );

		$compat->before_widget( null );
		$compat->before_widget( new \stdClass() );
		$compat->after_widget( null );

		$this->assertFalse( $scope->is_open() );
	}
}
