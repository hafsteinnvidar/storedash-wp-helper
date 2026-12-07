<?php
/**
 * The product-page "Bulk Pricing" table must only list prices the cart charges.
 *
 * The cart prices a quantity tier through Discount_Resolver::compute_quantity():
 * the tier price is never above the price the shopper pays WITHOUT the rule
 * (the live merchant sale price, else the regular price), and a tier that does
 * not beat that price is not applied at all. The table printed the raw tier
 * price instead — so with a merchant sale deeper than the tier it advertised
 * "2+: 900" beside an 800 sale price, a "bulk price" the cart never charges.
 *
 * Each case renders the table and asks the real resolver what it charges for
 * the same product, rule and quantity.
 *
 * @package StoreDash\Tests\Discounts
 */

namespace {
	// Output-escaping stubs for the tier-table render (guarded: other suites
	// define their own).
	if ( ! function_exists( 'esc_html' ) ) {
		function esc_html( $text ) {
			return (string) $text;
		}
	}
	if ( ! function_exists( 'esc_html_e' ) ) {
		function esc_html_e( $text, $domain = 'default' ) {
			echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}
	if ( ! function_exists( 'wp_kses_post' ) ) {
		function wp_kses_post( $html ) {
			return (string) $html;
		}
	}
}

namespace StoreDash\Tests\Discounts {

	use PHPUnit\Framework\TestCase;
	use ReflectionClass;
	use StoreDash\Discounts\Engine\Discount_Resolver;
	use StoreDash\Discounts\Engine\Quantity_Discount_Rule;
	use WC_Product;

	require_once __DIR__ . '/../../inc/Discounts/Engine/Quantity_Discount_Rule.php';
	require_once __DIR__ . '/wc-number-format-doubles.php';

	/**
	 * @covers \StoreDash\Discounts\Engine\Quantity_Discount_Rule
	 */
	class Tier_Table_Matches_CartTest extends TestCase {

		protected function setUp(): void {
			parent::setUp();
			$GLOBALS['__test_price_decimals'] = 2;
			$GLOBALS['__test_wc_cart']        = null;
		}

		protected function tearDown(): void {
			$GLOBALS['__test_price_decimals'] = 2;
			parent::tearDown();
		}

		private function product( $regular, $sale = '' ) {
			$product                = new WC_Product( 5 );
			$product->regular_price = (string) $regular;
			$product->sale_price    = (string) $sale;
			$product->price         = '' !== (string) $sale ? (string) $sale : (string) $regular;
			return $product;
		}

		/**
		 * Quantity rule row.
		 *
		 * @param array $tiers     Tiers.
		 * @param array $overrides Column overrides.
		 * @return object
		 */
		private function rule( array $tiers, array $overrides = array() ) {
			return (object) array_merge(
				array(
					'id'                  => 3,
					'name'                => 'Bulk',
					'rule_type'           => 'quantity',
					'discount_type'       => 'percentage',
					'amount'              => 0,
					'priority'            => 10,
					'apply_to_sale_price' => '0',
					'rule_config'         => json_encode( array( 'tiers' => $tiers ) ),
				),
				$overrides
			);
		}

		/**
		 * Render the table.
		 *
		 * @param WC_Product $product  Product.
		 * @param object     $discount Rule.
		 * @return string HTML ('' when nothing is rendered).
		 */
		private function render( $product, $discount ) {
			$reflection = new ReflectionClass( Quantity_Discount_Rule::class );
			$engine     = $reflection->newInstanceWithoutConstructor();
			$method     = $reflection->getMethod( 'render_tier_table' );
			if ( PHP_VERSION_ID < 80100 ) {
				$method->setAccessible( true );
			}

			$config = json_decode( $discount->rule_config, true );

			ob_start();
			try {
				$method->invoke( $engine, $config['tiers'], $product, $discount );
			} finally {
				$html = (string) ob_get_clean();
			}

			return $html;
		}

		/**
		 * Table rows as min quantity => price cell text.
		 *
		 * @param string $html Table HTML.
		 * @return array
		 */
		private function rows( $html ) {
			$rows = array();
			if ( preg_match_all( '#<tr>\s*<td>\s*(\d+)[^<]*</td>\s*<td>([^<]*)</td>#', $html, $matches, PREG_SET_ORDER ) ) {
				foreach ( $matches as $match ) {
					$rows[ (int) $match[1] ] = trim( $match[2] );
				}
			}
			return $rows;
		}

		/**
		 * What the cart charges per unit at a quantity, straight from the
		 * resolver's own math (null = the rule does not apply at that quantity).
		 *
		 * @param WC_Product $product  Product.
		 * @param object     $discount Rule.
		 * @param int        $quantity Line quantity.
		 * @return float|null
		 */
		private function cart_unit_price( $product, $discount, $quantity ) {
			$reflection = new ReflectionClass( Discount_Resolver::class );
			$resolver   = $reflection->newInstanceWithoutConstructor();
			$method     = $reflection->getMethod( 'compute_application' );
			if ( PHP_VERSION_ID < 80100 ) {
				$method->setAccessible( true );
			}

			$result = $method->invoke( $resolver, $discount, $product, $quantity, 'cart' );

			return $result ? (float) $result->unit_price : null;
		}

		/**
		 * Assert the table lists exactly the tiers the cart applies, at the
		 * cart's price.
		 *
		 * @param WC_Product $product  Product.
		 * @param object     $discount Rule.
		 * @param string     $label    Case label.
		 */
		private function assert_table_matches_cart( $product, $discount, $label ) {
			$rows   = $this->rows( $this->render( $product, $discount ) );
			$config = json_decode( $discount->rule_config, true );

			$expected = array();
			foreach ( $config['tiers'] as $tier ) {
				$unit = $this->cart_unit_price( $product, $discount, (int) $tier['min_quantity'] );
				if ( null !== $unit ) {
					$expected[ (int) $tier['min_quantity'] ] = \wc_price( $unit );
				}
			}

			$this->assertSame( $expected, $rows, $label );
		}

		public function test_tier_the_merchant_sale_already_beats_is_not_advertised() {
			// Regular 1000, on sale at 800. Tier: 2+ → 10% off regular = 900.
			$product  = $this->product( 1000, 800 );
			$discount = $this->rule(
				array(
					array(
						'min_quantity' => 2,
						'discount'     => 10,
					),
				)
			);

			$this->assertNull( $this->cart_unit_price( $product, $discount, 2 ), 'The cart keeps the 800 sale price.' );

			$html = $this->render( $product, $discount );

			$this->assertStringNotContainsString( '$900.00', $html );
			$this->assertSame( '', trim( $html ), 'No tier beats the sale price, so there is no table to show.' );
		}

		public function test_only_the_tiers_that_beat_the_sale_price_are_listed() {
			// 2+ → 900 (the 800 sale is cheaper), 5+ → 700 (beats the sale).
			$product  = $this->product( 1000, 800 );
			$discount = $this->rule(
				array(
					array(
						'min_quantity' => 2,
						'max_quantity' => 4,
						'discount'     => 10,
					),
					array(
						'min_quantity' => 5,
						'discount'     => 30,
					),
				)
			);

			$this->assertSame( array( 5 => '$700.00' ), $this->rows( $this->render( $product, $discount ) ) );
			$this->assertSame( 700.0, $this->cart_unit_price( $product, $discount, 5 ) );
		}

		public function test_product_without_a_sale_lists_every_tier_as_before() {
			$product  = $this->product( 1000 );
			$discount = $this->rule(
				array(
					array(
						'min_quantity' => 2,
						'max_quantity' => 4,
						'discount'     => 10,
					),
					array(
						'min_quantity' => 5,
						'discount'     => 20,
					),
				)
			);

			$html = $this->render( $product, $discount );

			$this->assertSame(
				array(
					2 => '$900.00',
					5 => '$800.00',
				),
				$this->rows( $html )
			);
			$this->assertStringContainsString( 'Bulk Pricing', $html );
			$this->assertStringContainsString( '2 - 4', $html );
			$this->assertStringContainsString( '5+', $html );
		}

		public function test_tier_that_takes_nothing_off_is_not_advertised() {
			$product  = $this->product( 1000 );
			$discount = $this->rule(
				array(
					array(
						'min_quantity'  => 2,
						'discount'      => 1200,
						'discount_type' => 'fixed_price', // A "bulk price" above the normal price.
					),
					array(
						'min_quantity' => 5,
						'discount'     => 20,
					),
				)
			);

			$this->assertSame( array( 5 => '$800.00' ), $this->rows( $this->render( $product, $discount ) ) );
		}

		/**
		 * The whole point, over a spread of prices, sale states, price bases and
		 * tier types: a row is listed if and only if the cart applies that tier,
		 * and at the price the cart charges.
		 */
		public function test_table_rows_equal_the_cart_price_for_every_combination() {
			$tier_sets = array(
				'percentages'   => array(
					array(
						'min_quantity' => 2,
						'max_quantity' => 3,
						'discount'     => 5,
					),
					array(
						'min_quantity' => 4,
						'max_quantity' => 9,
						'discount'     => 12.5,
					),
					array(
						'min_quantity' => 10,
						'discount'     => 33,
					),
				),
				'fixed amounts' => array(
					array(
						'min_quantity'  => 2,
						'max_quantity'  => 4,
						'discount'      => 50,
						'discount_type' => 'fixed_amount',
					),
					array(
						'min_quantity'  => 5,
						'discount'      => 400,
						'discount_type' => 'fixed_amount',
					),
				),
				'fixed prices'  => array(
					array(
						'min_quantity'  => 2,
						'max_quantity'  => 4,
						'discount'      => 950,
						'discount_type' => 'fixed_price',
					),
					array(
						'min_quantity'  => 5,
						'discount'      => 600,
						'discount_type' => 'fixed_price',
					),
				),
				'over 100%'     => array(
					array(
						'min_quantity' => 2,
						'discount'     => 150,
					),
				),
			);

			$products = array(
				'no sale'            => $this->product( 1000 ),
				'shallow sale'       => $this->product( 1000, 990 ),
				'mid sale'           => $this->product( 1000, 800 ),
				'deep sale'          => $this->product( 1000, 300 ),
				'odd price no sale'  => $this->product( '99.99' ),
				'odd price and sale' => $this->product( '99.99', '89.95' ),
			);

			foreach ( $products as $product_label => $product ) {
				foreach ( $tier_sets as $tier_label => $tiers ) {
					foreach ( array( '0', '1' ) as $apply_to_sale_price ) {
						$this->assert_table_matches_cart(
							$product,
							$this->rule( $tiers, array( 'apply_to_sale_price' => $apply_to_sale_price ) ),
							"{$product_label} / {$tier_label} / apply_to_sale_price={$apply_to_sale_price}"
						);
					}
				}
			}
		}

		public function test_table_rows_equal_the_cart_price_on_a_zero_decimal_store() {
			// e.g. ISK: the cart rounds the unit price to whole numbers.
			$GLOBALS['__test_price_decimals'] = 0;

			$this->assert_table_matches_cart(
				$this->product( 1999, 1890 ),
				$this->rule(
					array(
						array(
							'min_quantity' => 2,
							'max_quantity' => 4,
							'discount'     => 5,
						),
						array(
							'min_quantity' => 5,
							'discount'     => 12.5,
						),
					)
				),
				'zero-decimal store'
			);
		}
	}
}
