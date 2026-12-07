<?php
/**
 * The "Discount" column of the product-page Bulk Pricing table must show the
 * percentage the cart applies.
 *
 * A tier discount may be fractional (the dashboard input steps by 0.01) and the
 * cart applies it exactly, but the column was printed with `%d`, which drops
 * the fraction: 12.5% was advertised as "12%", 0.5% as "0%" — next to a "Price
 * Per Item" computed from the real 12.5%.
 *
 * @package StoreDash\Tests\Discounts
 */

namespace {
	require_once __DIR__ . '/wc-number-format-doubles.php';
}

namespace {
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
	use StoreDash\Discounts\Engine\Quantity_Discount_Rule;
	use WC_Product;

	require_once __DIR__ . '/../../inc/Discounts/Engine/Quantity_Discount_Rule.php';

	/**
	 * @covers \StoreDash\Discounts\Engine\Quantity_Discount_Rule
	 */
	class Tier_Table_Fractional_PercentTest extends TestCase {

		protected function setUp(): void {
			parent::setUp();
			$GLOBALS['__test_decimal_separator'] = '.';
		}

		protected function tearDown(): void {
			unset( $GLOBALS['__test_decimal_separator'] );
			parent::tearDown();
		}

		/**
		 * The "Discount" cell the table prints for a one-tier percentage rule.
		 *
		 * @param mixed $percent Tier discount as stored in rule_config.
		 * @return string
		 */
		private function discount_cell( $percent ) {
			$product                = new WC_Product( 5 );
			$product->regular_price = '1000';
			$product->price         = '1000';

			$tiers    = array(
				array(
					'min_quantity' => 2,
					'discount'     => $percent,
				),
			);
			$discount = (object) array(
				'id'                  => 3,
				'discount_type'       => 'percentage',
				'apply_to_sale_price' => '0',
				'rule_config'         => json_encode( array( 'tiers' => $tiers ) ),
			);

			$reflection = new ReflectionClass( Quantity_Discount_Rule::class );
			$method     = $reflection->getMethod( 'render_tier_table' );
			if ( PHP_VERSION_ID < 80100 ) {
				$method->setAccessible( true );
			}

			ob_start();
			try {
				$method->invoke( $reflection->newInstanceWithoutConstructor(), $tiers, $product, $discount );
			} finally {
				$html = (string) ob_get_clean();
			}

			// Third cell of the (only) body row.
			$this->assertSame( 1, preg_match( '#<tbody>.*?<td>.*?</td>\s*<td>.*?</td>\s*<td>(.*?)</td>#s', $html, $match ), $html );

			return trim( $match[1] );
		}

		public function test_fractional_percentage_is_shown_in_full() {
			$this->assertSame( '12.5%', $this->discount_cell( 12.5 ) );
		}

		public function test_percentage_below_one_is_not_shown_as_zero() {
			$this->assertSame( '0.5%', $this->discount_cell( 0.5 ) );
		}

		public function test_two_decimals_are_kept() {
			$this->assertSame( '7.25%', $this->discount_cell( 7.25 ) );
		}

		public function test_store_decimal_separator_is_used() {
			$GLOBALS['__test_decimal_separator'] = ',';

			$this->assertSame( '12,5%', $this->discount_cell( 12.5 ) );
		}

		public function test_whole_percentages_look_exactly_as_before() {
			$this->assertSame( '10%', $this->discount_cell( 10 ) );
			$this->assertSame( '10%', $this->discount_cell( '10' ) );
			$this->assertSame( '10%', $this->discount_cell( 10.0 ) );
			$this->assertSame( '25%', $this->discount_cell( 25 ) );

			$GLOBALS['__test_decimal_separator'] = ',';
			$this->assertSame( '10%', $this->discount_cell( 10 ) );
		}
	}
}
