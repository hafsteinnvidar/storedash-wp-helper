<?php
/**
 * The cart "Price" column of a quantity-discounted line must use the tax basis
 * the cart displays, like every other line.
 *
 * WooCommerce's own value for `woocommerce_cart_item_price` is
 * WC_Cart::get_product_price(): the unit price run through
 * wc_get_price_including_tax() or wc_get_price_excluding_tax(), depending on
 * the "display prices in the cart" setting. Quantity_Discount_Rule replaces
 * that value with a struck-through "was" price and the discounted price — and
 * printed both as stored. On a store that enters prices without tax but shows
 * the cart with tax (or the reverse) the two unit prices were in the wrong tax
 * basis while the line subtotal next to them was right.
 *
 * The doubles below repeat WooCommerce's conversion for a single base tax rate.
 *
 * @package StoreDash\Tests\Discounts
 */

namespace StoreDash\Discounts\Engine {
	// Declared in the namespace of the class under test so they are the ones it
	// calls. With no rate configured they return the price untouched.
	if ( ! function_exists( __NAMESPACE__ . '\\wc_get_price_including_tax' ) ) {
		/**
		 * wc_get_price_including_tax(): add tax when prices are stored without it.
		 */
		function wc_get_price_including_tax( $product, $args = array() ) {
			$price = ( isset( $args['price'] ) && '' !== $args['price'] ) ? max( 0.0, (float) $args['price'] ) : (float) $product->get_price();
			$rate  = isset( $GLOBALS['__test_tax_rate'] ) ? (float) $GLOBALS['__test_tax_rate'] : 0.0;

			if ( $rate > 0 && empty( $GLOBALS['__test_prices_include_tax'] ) ) {
				return round( $price * ( 1 + $rate ), \wc_get_price_decimals() );
			}

			return $price;
		}

		/**
		 * wc_get_price_excluding_tax(): take tax off when prices are stored with it.
		 */
		function wc_get_price_excluding_tax( $product, $args = array() ) {
			$price = ( isset( $args['price'] ) && '' !== $args['price'] ) ? max( 0.0, (float) $args['price'] ) : (float) $product->get_price();
			$rate  = isset( $GLOBALS['__test_tax_rate'] ) ? (float) $GLOBALS['__test_tax_rate'] : 0.0;

			if ( $rate > 0 && ! empty( $GLOBALS['__test_prices_include_tax'] ) ) {
				return $price - ( $price - $price / ( 1 + $rate ) );
			}

			return $price;
		}
	}
}

namespace {
	if ( ! function_exists( 'wp_kses_post' ) ) {
		function wp_kses_post( $html ) {
			return (string) $html;
		}
	}
}

namespace StoreDash\Tests\Discounts {

	use PHPUnit\Framework\TestCase;
	use ReflectionClass;
	use StoreDash\Discounts\Engine\Quantity_Discount_Rule;
	use WC_Product;

	require_once __DIR__ . '/../../inc/Discounts/Engine/Quantity_Discount_Rule.php';

	/** Cart double that knows which tax basis the cart displays. */
	final class Tax_Display_Cart extends \Fake_WC_Cart {

		/** @var bool */
		public $display_including_tax = true;

		public function display_prices_including_tax() {
			return $this->display_including_tax;
		}

		/**
		 * WC_Cart::get_product_price() — WooCommerce's own value for the
		 * `woocommerce_cart_item_price` filter.
		 */
		public function get_product_price( $product ) {
			$price = $this->display_prices_including_tax()
				? \StoreDash\Discounts\Engine\wc_get_price_including_tax( $product )
				: \StoreDash\Discounts\Engine\wc_get_price_excluding_tax( $product );

			return \wc_price( $price );
		}
	}

	/**
	 * @covers \StoreDash\Discounts\Engine\Quantity_Discount_Rule::display_cart_item_price
	 */
	class Quantity_Cart_Line_Price_Tax_DisplayTest extends TestCase {

		/** @var Tax_Display_Cart */
		private $cart;

		protected function setUp(): void {
			parent::setUp();
			$GLOBALS['__test_price_decimals']     = 2;
			$GLOBALS['__test_tax_rate']           = 0.24;
			$GLOBALS['__test_prices_include_tax'] = false;
			$this->cart                           = new Tax_Display_Cart();
			$GLOBALS['__test_wc_cart']            = $this->cart;
		}

		protected function tearDown(): void {
			unset( $GLOBALS['__test_tax_rate'], $GLOBALS['__test_prices_include_tax'] );
			$GLOBALS['__test_wc_cart'] = null;
			parent::tearDown();
		}

		/**
		 * A cart line the orchestrator priced with a quantity tier.
		 *
		 * @param float $original   Price without the rule (stored basis).
		 * @param float $discounted Unit price charged (stored basis).
		 * @return array
		 */
		private function discounted_line( $original, $discounted ) {
			$product                = new WC_Product( 5 );
			$product->regular_price = (string) $original;
			$product->set_price( $discounted ); // What the orchestrator does.

			return array(
				'quantity'                    => 3,
				'data'                        => $product,
				'storedash_quantity_discount' => array(
					'original_price'   => $original,
					'discounted_price' => $discounted,
				),
			);
		}

		private function price_html( array $cart_item, $default = 'DEFAULT' ) {
			$rule = ( new ReflectionClass( Quantity_Discount_Rule::class ) )->newInstanceWithoutConstructor();
			return $rule->display_cart_item_price( $default, $cart_item, 'key' );
		}

		public function test_prices_stored_without_tax_are_shown_with_tax_when_the_cart_displays_tax() {
			$GLOBALS['__test_prices_include_tax'] = false;
			$this->cart->display_including_tax    = true;
			$line                                 = $this->discounted_line( 1000.0, 900.0 );

			$html = $this->price_html( $line );

			$this->assertSame( '<del>$1,240.00</del> <ins>$1,116.00</ins>', $html );

			// The discounted price is exactly what WooCommerce prints for this line by default.
			$this->assertSame( '$1,116.00', $this->cart->get_product_price( $line['data'] ) );
		}

		public function test_prices_stored_with_tax_are_shown_without_tax_when_the_cart_hides_tax() {
			$GLOBALS['__test_prices_include_tax'] = true;
			$this->cart->display_including_tax    = false;
			$line                                 = $this->discounted_line( 1240.0, 1116.0 );

			$html = $this->price_html( $line );

			$this->assertSame( '<del>$1,000.00</del> <ins>$900.00</ins>', $html );
			$this->assertSame( '$900.00', $this->cart->get_product_price( $line['data'] ) );
		}

		/**
		 * @return array[]
		 */
		public function matching_bases() {
			return array(
				'stored with tax, shown with tax'       => array( true, true ),
				'stored without tax, shown without tax' => array( false, false ),
			);
		}

		/**
		 * @dataProvider matching_bases
		 *
		 * @param bool $prices_include_tax    Store setting.
		 * @param bool $display_including_tax Cart display setting.
		 */
		public function test_matching_tax_bases_print_the_stored_prices_as_before( $prices_include_tax, $display_including_tax ) {
			$GLOBALS['__test_prices_include_tax'] = $prices_include_tax;
			$this->cart->display_including_tax    = $display_including_tax;
			$line                                 = $this->discounted_line( 1000.0, 900.0 );

			$this->assertSame( '<del>$1,000.00</del> <ins>$900.00</ins>', $this->price_html( $line ) );
			$this->assertSame( '$900.00', $this->cart->get_product_price( $line['data'] ) );
		}

		public function test_without_a_cart_or_line_product_the_stored_prices_are_printed() {
			$line = $this->discounted_line( 1000.0, 900.0 );

			$GLOBALS['__test_wc_cart'] = null;
			$this->assertSame( '<del>$1,000.00</del> <ins>$900.00</ins>', $this->price_html( $line ) );

			$GLOBALS['__test_wc_cart'] = $this->cart;
			unset( $line['data'] );
			$this->assertSame( '<del>$1,000.00</del> <ins>$900.00</ins>', $this->price_html( $line ) );
		}

		public function test_line_without_a_quantity_discount_keeps_woocommerces_price() {
			$this->assertSame( 'DEFAULT', $this->price_html( array( 'quantity' => 1 ) ) );
		}
	}
}
