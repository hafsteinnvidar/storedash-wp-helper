<?php
/**
 * Store API savings on a "same product" BOGO free line must equal what the
 * rule really took off that line.
 *
 * Bogo_Discount_Rule::set_free_item_price() prices the free line from the
 * merchant's LIVE sale price when there is one (regular price otherwise). The
 * Store API extension used to report `regular - charged`, so a product on a
 * merchant sale showed a bigger saving than the shopper got (regular 100,
 * sale 80, 50% BOGO → charged 40, real saving 40, reported 60).
 *
 * Every case prices the line with the real engine first, then asserts the
 * reported saving is `no-discount price - charged price`.
 *
 * @package StoreDash\Tests\Discounts
 */

namespace StoreDash\Tests\Discounts;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use StoreDash\Discounts\Blocks\Store_API_Integration;
use StoreDash\Discounts\Engine\Bogo_Discount_Rule;
use WC_Product;

require_once __DIR__ . '/../../inc/Discounts/Engine/Bogo_Discount_Rule.php';
require_once __DIR__ . '/../../inc/Discounts/Blocks/Store_API_Integration.php';

/**
 * @covers \StoreDash\Discounts\Blocks\Store_API_Integration
 */
class Store_API_Bogo_Free_Line_SavingsTest extends TestCase {

	protected function tearDown(): void {
		$GLOBALS['__test_wc_cart'] = null;
		parent::tearDown();
	}

	/**
	 * Integration without its hook-registering constructor, and with no active
	 * quantity rules (cart_data_callback also lists quantity offers).
	 */
	private function make_integration(): Store_API_Integration {
		$ref         = new ReflectionClass( Store_API_Integration::class );
		$integration = $ref->newInstanceWithoutConstructor();

		$db_handler = $ref->getProperty( 'db_handler' );
		if ( PHP_VERSION_ID < 80100 ) {
			$db_handler->setAccessible( true );
		}
		$db_handler->setValue(
			$integration,
			new class() {
				public function get_active_discounts( $rule_type = null ) {
					return array();
				}
			}
		);

		return $integration;
	}

	/**
	 * A free line, priced by the real BOGO engine.
	 *
	 * @param string $regular  Regular price.
	 * @param string $sale     Sale price ('' = none).
	 * @param float  $percent  BOGO percent off the free line.
	 * @param int    $quantity Free units.
	 * @param array  $dates    Optional 'from' / 'to' sale schedule (DateTime).
	 * @return \Fake_WC_Cart Cart holding the one free line under key 'free'.
	 */
	private function cart_with_priced_free_line( $regular, $sale, $percent, $quantity = 1, array $dates = array() ) {
		$product                = new WC_Product( 42 );
		$product->regular_price = $regular;
		$product->sale_price    = $sale;
		$product->price         = '' !== $sale ? $sale : $regular;
		if ( isset( $dates['from'] ) ) {
			$product->date_on_sale_from = $dates['from'];
		}
		if ( isset( $dates['to'] ) ) {
			$product->date_on_sale_to = $dates['to'];
		}

		$cart                = new \Fake_WC_Cart();
		$cart->cart_contents = array(
			'free' => array(
				'quantity'                   => $quantity,
				'data'                       => $product,
				'storedash_is_free_item'     => true,
				'storedash_discount_percent' => $percent,
			),
		);

		// The charge: what the cart really sets on the line.
		( new ReflectionClass( Bogo_Discount_Rule::class ) )->newInstanceWithoutConstructor()->set_free_item_price( $cart );

		$GLOBALS['__test_wc_cart'] = $cart;

		return $cart;
	}

	public function test_partial_bogo_on_a_merchant_sale_reports_the_saving_off_the_sale_price() {
		$cart = $this->cart_with_priced_free_line( '100', '80', 50 );

		// The cart charges 50% off the 80 sale price.
		$this->assertSame( 40.0, (float) $cart->cart_contents['free']['data']->get_price() );

		$item      = $this->make_integration()->cart_item_data_callback( $cart->cart_contents['free'] );
		$cart_data = $this->make_integration()->cart_data_callback();

		// Without the rule the shopper pays 80, with it 40 → saved 40 (not 60).
		$this->assertSame( 40.0, $item['savings'] );
		$this->assertSame( '$40.00', $item['savings_formatted'] );
		$this->assertSame( 40.0, $cart_data['total_savings'] );
		$this->assertSame( '$40.00', $cart_data['total_savings_formatted'] );
	}

	public function test_fully_free_line_on_a_merchant_sale_saves_the_sale_price_per_unit() {
		$cart = $this->cart_with_priced_free_line( '100', '80', 100, 2 );

		$this->assertSame( 0.0, (float) $cart->cart_contents['free']['data']->get_price() );

		$item = $this->make_integration()->cart_item_data_callback( $cart->cart_contents['free'] );

		// 2 free units that would have cost 80 each (not 100 each).
		$this->assertSame( 160.0, $item['savings'] );
		$this->assertSame( 160.0, $this->make_integration()->cart_data_callback()['total_savings'] );
	}

	public function test_ended_sale_is_not_the_baseline() {
		// WooCommerce keeps the old sale price after a scheduled sale ends; the
		// engine then prices from the regular price, and so must the saving.
		$cart = $this->cart_with_priced_free_line( '100', '80', 50, 1, array( 'to' => new \DateTime( '-1 day' ) ) );

		$this->assertSame( 50.0, (float) $cart->cart_contents['free']['data']->get_price() );

		$item = $this->make_integration()->cart_item_data_callback( $cart->cart_contents['free'] );

		// Not 30 (80 - 50): the dead sale price is not what the shopper would pay.
		$this->assertSame( 50.0, (float) $item['savings'] );
		$this->assertSame( 50.0, (float) $this->make_integration()->cart_data_callback()['total_savings'] );
	}

	public function test_product_without_a_sale_still_reports_regular_minus_charged() {
		$cart = $this->cart_with_priced_free_line( '10', '', 100, 3 );

		$item = $this->make_integration()->cart_item_data_callback( $cart->cart_contents['free'] );

		$this->assertSame( 30.0, (float) $item['savings'] );
		$this->assertSame( 30.0, (float) $this->make_integration()->cart_data_callback()['total_savings'] );
	}

	public function test_free_line_with_no_stored_prices_reports_zero_instead_of_erroring() {
		// A product with an empty regular price: `'' - ''` is a TypeError on PHP 8.
		$cart = $this->cart_with_priced_free_line( '', '', 100 );

		$item = $this->make_integration()->cart_item_data_callback( $cart->cart_contents['free'] );

		$this->assertSame( 0.0, (float) $item['savings'] );
		$this->assertSame( 0.0, (float) $this->make_integration()->cart_data_callback()['total_savings'] );
	}
}
