<?php
/**
 * FBT_Cart::fbt_unit_price() — the price a bundle companion line is charged.
 *
 * It is money, and it is shared: FBT_Cart::apply_fbt_discount() and the
 * discount engine (Cart_Discount_Orchestrator) both read it. The line carries
 * `storedash_fbt_price_item` = the percent of the product's own price the
 * shopper pays (`90` for a 10%-off bundle). The price always comes from the
 * product as WooCommerce loads it, never from the cart line's own object, so
 * running it twice can never discount twice.
 *
 * @package StoreDash\Tests\FBT
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Services\FBT\FBT_Cart;

require_once __DIR__ . '/fbt-stubs.php';

class FBT_Cart_Unit_PriceTest extends TestCase {

	const PRODUCT_ID   = 900;
	const VARIABLE_ID  = 500;
	const VARIATION_ID = 501;

	protected function setUp(): void {
		$product        = new FBT_Test_Product( self::PRODUCT_ID );
		$product->price = '200';

		$variable        = new FBT_Test_Product( self::VARIABLE_ID );
		$variable->type  = 'variable';
		$variable->price = '1000';

		$variation        = new FBT_Test_Variation( self::VARIATION_ID, self::VARIABLE_ID );
		$variation->price = '400';

		$GLOBALS['__fbt_products'] = array(
			self::PRODUCT_ID   => $product,
			self::VARIABLE_ID  => $variable,
			self::VARIATION_ID => $variation,
		);
	}

	/**
	 * A companion cart line.
	 *
	 * @param mixed $price_item    `storedash_fbt_price_item`, or null to leave it out.
	 * @param int   $product_id   Product id.
	 * @param int   $variation_id Variation id.
	 * @return array
	 */
	private function line( $price_item, int $product_id = self::PRODUCT_ID, int $variation_id = 0 ): array {
		$line = array(
			'product_id'   => $product_id,
			'variation_id' => $variation_id,
			'quantity'     => 1,
		);

		if ( null !== $price_item ) {
			$line['storedash_fbt_price_item'] = $price_item;
		}

		return $line;
	}

	public function test_ten_percent_bundle_charges_ninety_percent_of_the_product_price(): void {
		$this->assertSame( 180.0, FBT_Cart::fbt_unit_price( $this->line( '90' ) ) );
	}

	public function test_fractional_percent_gives_a_fractional_price(): void {
		$this->assertSame( 175.0, FBT_Cart::fbt_unit_price( $this->line( '87.5' ) ) );

		$GLOBALS['__fbt_products'][ self::PRODUCT_ID ]->price = '19.99';
		$this->assertEqualsWithDelta( 17.49125, FBT_Cart::fbt_unit_price( $this->line( '87.5' ) ), 0.0000001 );
	}

	public function test_numeric_percent_is_accepted_like_its_string_form(): void {
		$this->assertSame( 180.0, FBT_Cart::fbt_unit_price( $this->line( 90 ) ) );
		$this->assertSame( 175.0, FBT_Cart::fbt_unit_price( $this->line( 87.5 ) ) );
	}

	/**
	 * @dataProvider not_a_discount
	 *
	 * @param mixed $price_item Stored percent.
	 */
	public function test_line_is_not_repriced_when_the_percent_is_no_discount( $price_item ): void {
		$this->assertNull( FBT_Cart::fbt_unit_price( $this->line( $price_item ) ) );
	}

	public function not_a_discount(): array {
		return array(
			'meta missing'           => array( null ),
			'empty string'           => array( '' ),
			'100 = full price'       => array( '100' ),
			'above 100'              => array( '150' ),
			'zero (a 100% discount)' => array( '0' ),
			'zero as a number'       => array( 0 ),
			'negative'               => array( '-5' ),
			'not a number'           => array( 'abc' ),
		);
	}

	public function test_non_array_cart_line_is_ignored(): void {
		$this->assertNull( FBT_Cart::fbt_unit_price( null ) );
		$this->assertNull( FBT_Cart::fbt_unit_price( 'line' ) );
	}

	public function test_missing_product_is_not_repriced(): void {
		$this->assertNull( FBT_Cart::fbt_unit_price( $this->line( '90', 123456 ) ) );
	}

	/**
	 * @dataProvider no_price
	 *
	 * @param string $price Product price.
	 */
	public function test_product_without_a_price_is_not_repriced( string $price ): void {
		$GLOBALS['__fbt_products'][ self::PRODUCT_ID ]->price = $price;

		$this->assertNull( FBT_Cart::fbt_unit_price( $this->line( '90' ) ) );
	}

	public function no_price(): array {
		return array(
			'zero'  => array( '0' ),
			'empty' => array( '' ),
		);
	}

	public function test_variation_price_is_used_over_the_parent_product_price(): void {
		$this->assertSame( 360.0, FBT_Cart::fbt_unit_price( $this->line( '90', self::VARIABLE_ID, self::VARIATION_ID ) ) );
	}

	public function test_price_comes_from_the_product_not_from_the_cart_line_object(): void {
		// The line's own object already carries a discounted price (an earlier
		// run of the totals hook): the result must not compound on it.
		$line_object        = new FBT_Test_Product( self::PRODUCT_ID );
		$line_object->price = '180';

		$line         = $this->line( '90' );
		$line['data'] = $line_object;

		$this->assertSame( 180.0, FBT_Cart::fbt_unit_price( $line ) );
		$this->assertSame( 180.0, FBT_Cart::fbt_unit_price( $line ), 'Asking twice gives the same absolute price.' );
	}

	public function test_main_product_line_is_never_repriced(): void {
		// A main line carries the companion keys but no price percent.
		$line                       = $this->line( null );
		$line['storedash_fbt_keys'] = array( 'key_a', 'key_b' );

		$this->assertNull( FBT_Cart::fbt_unit_price( $line ) );
	}
}
