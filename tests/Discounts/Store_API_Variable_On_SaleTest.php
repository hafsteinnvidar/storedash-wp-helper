<?php
/**
 * Store API `on_sale` for a variable product must not be LOST when a rule
 * discounts one of its variations.
 *
 * WooCommerce decides a variable product is on sale from its variation price
 * lists (WC_Product_Variable::is_on_sale): `regular_price !== sale_price &&
 * sale_price === price`. On Store API product routes this plugin lowers the
 * `price` of every variation a rule discounts, and WooCommerce's data store
 * then resets that variation's `sale_price` to its regular price — so
 * `sale_price === price` no longer holds for the product and WooCommerce's own
 * verdict flips to false, even when ANOTHER variation is on a real merchant
 * sale. filter_product_is_on_sale() only re-checked the cheapest variation, so
 * when that one carried the merchant sale (and no rule) the product lost its
 * sale flag: with the plugin's discount active the storefront showed LESS of a
 * sale than plain WooCommerce.
 *
 * The variable-product double below repeats WooCommerce's own two formulas
 * (data store price lists + is_on_sale), so each case can compare the Store API
 * answer with what WooCommerce says for the same product without the plugin.
 *
 * @package StoreDash\Tests\Discounts
 */

namespace StoreDash\Tests\Discounts;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use StoreDash\Discounts\Blocks\Store_API_Integration;
use StoreDash\Discounts\Engine\Discount_Resolver;
use WC_Product;

require_once __DIR__ . '/../../inc/Discounts/Blocks/Store_API_Integration.php';

/**
 * Variable product that builds its price lists and its sale verdict the way
 * WooCommerce does.
 */
final class On_Sale_Variable_Product extends WC_Product {

	/** @var WC_Product[] Variations by id. */
	public $variations = array();

	/** @var Store_API_Integration|null Plugin filters to run, null = plain WooCommerce. */
	public $integration = null;

	/** @var int Times the children were listed (they are only listed to be loaded). */
	public $children_listed = 0;

	public function __construct( $id = 0 ) {
		parent::__construct( $id );
		$this->type          = 'variable';
		$this->regular_price = '';
	}

	public function get_visible_children() {
		++$this->children_listed;
		return array_keys( $this->variations );
	}

	/**
	 * WC_Product_Variable_Data_Store_CPT::read_price_data(): `price` goes
	 * through `woocommerce_variation_prices_price`; a sale price that is not
	 * the price being charged is replaced by the regular price; lists are
	 * sorted low to high.
	 */
	public function get_variation_prices( $for_display = false ) {
		$prices = array(
			'price'         => array(),
			'regular_price' => array(),
			'sale_price'    => array(),
		);

		foreach ( $this->variations as $id => $variation ) {
			$price = $variation->get_price();
			if ( $this->integration ) {
				$price = $this->integration->filter_variation_prices_price( $price, $variation );
			}
			$price         = number_format( (float) $price, 2, '.', '' );
			$regular_price = number_format( (float) $variation->get_regular_price(), 2, '.', '' );
			$sale_price    = '' === (string) $variation->get_sale_price()
				? ''
				: number_format( (float) $variation->get_sale_price(), 2, '.', '' );

			if ( $sale_price === $regular_price || $sale_price !== $price ) {
				$sale_price = $regular_price;
			}

			$prices['price'][ $id ]         = $price;
			$prices['regular_price'][ $id ] = $regular_price;
			$prices['sale_price'][ $id ]    = $sale_price;
		}

		asort( $prices['price'] );
		asort( $prices['regular_price'] );
		asort( $prices['sale_price'] );

		return $prices;
	}

	/**
	 * WC_Product_Variable::is_on_sale(), with the plugin's
	 * `woocommerce_product_is_on_sale` filter when it is attached.
	 */
	public function is_on_sale( $context = 'view' ) {
		$prices  = $this->get_variation_prices();
		$on_sale = $prices['regular_price'] !== $prices['sale_price'] && $prices['sale_price'] === $prices['price'];

		if ( 'view' === $context && $this->integration ) {
			return $this->integration->filter_product_is_on_sale( $on_sale, $this );
		}

		return $on_sale;
	}
}

/** Resolver with the rulebook stubbed: product id => discounted unit price. */
final class On_Sale_Stub_Resolver extends Discount_Resolver {

	/** @var array product_id => unit price a rule gives that product. */
	public $unit_prices = array();

	public function __construct() {}

	public function resolve( $product, $quantity = 1, $context = 'display', $cart_item_key = null ) {
		if ( ! isset( $this->unit_prices[ $product->get_id() ] ) ) {
			return null;
		}

		return (object) array(
			'unit_price' => $this->unit_prices[ $product->get_id() ],
			'kind'       => 'price',
		);
	}
}

/** The integration without hook registration, outside any cart calculation. */
final class On_Sale_Integration extends Store_API_Integration {
	public function register_endpoint_data() {}

	protected function cart_is_calculating() {
		return false;
	}
}

/**
 * @covers \StoreDash\Discounts\Blocks\Store_API_Integration::filter_product_is_on_sale
 */
class Store_API_Variable_On_SaleTest extends TestCase {

	/** @var On_Sale_Stub_Resolver */
	private $resolver;

	/** @var On_Sale_Integration */
	private $integration;

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['__test_products'] = array();

		$this->resolver    = new On_Sale_Stub_Resolver();
		$ref               = new ReflectionClass( On_Sale_Integration::class );
		$this->integration = $ref->newInstanceWithoutConstructor();

		$property = ( new ReflectionClass( Store_API_Integration::class ) )->getProperty( 'resolver' );
		if ( PHP_VERSION_ID < 80100 ) {
			$property->setAccessible( true );
		}
		$property->setValue( $this->integration, $this->resolver );
	}

	protected function tearDown(): void {
		$GLOBALS['__test_products'] = array();
		parent::tearDown();
	}

	/**
	 * Register a variable product.
	 *
	 * @param int   $id         Variable product id.
	 * @param array $variations variation id => array( regular, sale ) ('' = no sale).
	 * @param array $dates      variation id => array( 'to' => DateTime ) sale schedule.
	 * @return On_Sale_Variable_Product
	 */
	private function variable( $id, array $variations, array $dates = array() ) {
		$variable = new On_Sale_Variable_Product( $id );

		foreach ( $variations as $variation_id => $prices ) {
			list( $regular, $sale ) = $prices;
			$ended                  = isset( $dates[ $variation_id ]['to'] );

			$variation                = new WC_Product( $variation_id );
			$variation->type          = 'variation';
			$variation->parent_id     = $id;
			$variation->regular_price = $regular;
			$variation->sale_price    = $sale;
			// WooCommerce puts `_price` back to regular when a scheduled sale ends.
			$variation->price = ( '' !== $sale && ! $ended ) ? $sale : $regular;
			if ( $ended ) {
				$variation->date_on_sale_to = $dates[ $variation_id ]['to'];
			}

			$variable->variations[ $variation_id ]       = $variation;
			$GLOBALS['__test_products'][ $variation_id ] = $variation;
		}

		$GLOBALS['__test_products'][ $id ] = $variable;

		return $variable;
	}

	public function test_merchant_sale_on_the_cheapest_variation_survives_a_rule_on_a_sibling() {
		// 31: on a merchant sale (1000 → 800), no rule. 32: regular 1000, a rule takes it to 900.
		$variable = $this->variable(
			30,
			array(
				31 => array( '1000', '800' ),
				32 => array( '1000', '' ),
			)
		);

		$this->assertTrue( $variable->is_on_sale(), 'Plain WooCommerce: a variation is on sale, so the product is.' );

		$this->resolver->unit_prices[32] = 900.0;
		$variable->integration           = $this->integration;

		$this->assertTrue( $variable->is_on_sale(), 'A rule on a sibling variation must not remove the sale flag.' );
	}

	public function test_merchant_sale_survives_when_the_same_variation_is_discounted_further() {
		// 41: merchant sale 1000 → 950, and a rule takes it on to 855. 42: regular 500, no rule (cheapest).
		$variable = $this->variable(
			40,
			array(
				41 => array( '1000', '950' ),
				42 => array( '500', '' ),
			)
		);

		$this->assertTrue( $variable->is_on_sale(), 'Plain WooCommerce says on sale.' );

		$this->resolver->unit_prices[41] = 855.0;
		$variable->integration           = $this->integration;

		$this->assertTrue( $variable->is_on_sale() );
	}

	public function test_ended_merchant_sale_is_not_reported_as_a_sale() {
		// 51: old sale price left behind by a sale that ended. 52: cheapest, no rule. 53: rule 2000 → 1800.
		$variable = $this->variable(
			50,
			array(
				51 => array( '1000', '800' ),
				52 => array( '900', '' ),
				53 => array( '2000', '' ),
			),
			array( 51 => array( 'to' => new \DateTime( '-1 day' ) ) )
		);

		$this->assertFalse( $variable->is_on_sale(), 'Plain WooCommerce: the sale is over.' );

		$this->resolver->unit_prices[53] = 1800.0;
		$variable->integration           = $this->integration;

		// Unchanged by this fix: only a LIVE merchant sale adds the flag here.
		$this->assertFalse( $variable->is_on_sale() );
	}

	public function test_rule_on_the_cheapest_variation_still_reports_on_sale() {
		$variable = $this->variable(
			60,
			array(
				61 => array( '1000', '' ),
				62 => array( '2000', '' ),
			)
		);

		$this->resolver->unit_prices[61] = 800.0;
		$variable->integration           = $this->integration;

		$this->assertTrue( $variable->is_on_sale() );
		$this->assertSame( 0, $variable->children_listed, 'The cheapest variation answered; no need to load the others.' );
	}

	public function test_product_no_rule_touches_never_loads_its_variations() {
		// The common case on a product listing: no sale, no rule. WooCommerce's
		// own "not on sale" is final, and loading every variation to re-check it
		// would cost a product load per variation per listed product.
		$variable = $this->variable(
			70,
			array(
				71 => array( '1000', '' ),
				72 => array( '2000', '' ),
			)
		);

		$variable->integration = $this->integration;

		$this->assertFalse( $variable->is_on_sale() );
		$this->assertSame( 0, $variable->children_listed );
	}

	public function test_already_on_sale_is_passed_through_untouched() {
		$variable = $this->variable( 80, array( 81 => array( '1000', '800' ) ) );

		$this->assertTrue( $this->integration->filter_product_is_on_sale( true, $variable ) );
		$this->assertSame( 0, $variable->children_listed );
	}
}
