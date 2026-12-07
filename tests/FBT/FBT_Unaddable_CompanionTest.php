<?php
/**
 * Companions the bundle button could never add are not offered by the widget.
 *
 * WooCommerce only takes a variable product into the cart as one concrete
 * variation with every attribute chosen. Two stored bundle entries cannot
 * satisfy that from the widget, which has no option picker:
 *   - a variable product stored without a variation, and
 *   - a stored variation that leaves an attribute on "Any".
 *
 * Shown as ticked checkboxes, they were counted in the bundle total and then
 * refused by the cart. They are left out of the widget instead (and so out
 * of its totals). The allow-list is untouched: a headless storefront, which
 * has its own option picker, can still add a chosen variation at the bundle
 * price through the Store API.
 *
 * @package StoreDash\Tests\FBT
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Services\FBT\FBT_Cart;
use StoreDash\Services\FBT\FBT_Config;
use StoreDash\Services\FBT\FBT_Data;
use StoreDash\Services\FBT\FBT_Renderer;

require_once __DIR__ . '/fbt-stubs.php';
require_once __DIR__ . '/FBT_Cart_Store_Api_TaggingTest.php'; // Store API request double.

class FBT_Unaddable_CompanionTest extends TestCase {

	const MAIN_ID      = 600;
	const SIMPLE_ID    = 900;
	const VARIABLE_ID  = 700;
	const VARIATION_ID = 701;

	protected function setUp(): void {
		$main        = new FBT_Test_Product( self::MAIN_ID );
		$main->price = '100';

		$simple           = new FBT_Test_Product( self::SIMPLE_ID );
		$simple->price    = '20';
		$simple->fbt_name = 'Simple companion';

		$variable           = new FBT_Test_Product( self::VARIABLE_ID );
		$variable->type     = 'variable';
		$variable->price    = '50';
		$variable->fbt_name = 'Variable companion';

		$variation                           = new FBT_Test_Variation( self::VARIATION_ID, self::VARIABLE_ID );
		$variation->price                    = '55';
		$variation->fbt_name                 = 'Variable companion - M';
		$variation->fbt_variation_attributes = array( 'attribute_pa_size' => 'm' );

		$GLOBALS['__fbt_products'] = array(
			self::MAIN_ID      => $main,
			self::SIMPLE_ID    => $simple,
			self::VARIABLE_ID  => $variable,
			self::VARIATION_ID => $variation,
		);

		$GLOBALS['__fbt_meta']      = array();
		$GLOBALS['__fbt_meta_rows'] = array();
		$GLOBALS['__seo_options']   = array();

		FBT_Config::flush_cache();
		FBT_Data::flush_cache();
	}

	/**
	 * Store the main product's bundle entries, 10% off.
	 *
	 * @param array $entries `storedash_fbt_ids` entries.
	 */
	private function bundle_of( array $entries ): void {
		$GLOBALS['__fbt_meta'][ self::MAIN_ID ] = array(
			'storedash_fbt_ids'      => $entries,
			'storedash_fbt_discount' => '10',
		);
		FBT_Data::flush_cache();
	}

	private function render(): string {
		return FBT_Renderer::render( FBT_Config::get(), $GLOBALS['__fbt_products'][ self::MAIN_ID ] );
	}

	public function test_variable_companion_stored_without_a_variation_is_not_offered(): void {
		$this->bundle_of(
			array(
				array( 'id' => self::SIMPLE_ID ),
				array( 'id' => self::VARIABLE_ID ),
			)
		);

		$bundle = FBT_Data::bundle( self::MAIN_ID );

		$this->assertSame(
			array( self::SIMPLE_ID ),
			array_column( $bundle['items'], 'product_id' ),
			'A variable product with no variation can never be added by the bundle button.'
		);
	}

	public function test_variable_subscription_companion_without_a_variation_is_not_offered(): void {
		$GLOBALS['__fbt_products'][ self::VARIABLE_ID ]->type = 'variable-subscription';

		$this->bundle_of(
			array(
				array( 'id' => self::SIMPLE_ID ),
				array( 'id' => self::VARIABLE_ID ),
			)
		);

		$this->assertSame( array( self::SIMPLE_ID ), array_column( FBT_Data::bundle( self::MAIN_ID )['items'], 'product_id' ) );
	}

	public function test_stored_variation_with_an_any_attribute_is_not_offered(): void {
		$GLOBALS['__fbt_products'][ self::VARIATION_ID ]->fbt_variation_attributes = array(
			'attribute_pa_size'   => 'm',
			'attribute_pa_colour' => '', // "Any colour": the shopper would have to pick one.
		);

		$this->bundle_of(
			array(
				array( 'id' => self::SIMPLE_ID ),
				array(
					'id'           => self::VARIABLE_ID,
					'variation_id' => self::VARIATION_ID,
				),
			)
		);

		$this->assertSame( array( self::SIMPLE_ID ), array_column( FBT_Data::bundle( self::MAIN_ID )['items'], 'product_id' ) );
	}

	public function test_fully_specified_stored_variation_is_still_offered(): void {
		$this->bundle_of(
			array(
				array( 'id' => self::SIMPLE_ID ),
				array(
					'id'           => self::VARIABLE_ID,
					'variation_id' => self::VARIATION_ID,
				),
			)
		);

		$bundle = FBT_Data::bundle( self::MAIN_ID );

		$this->assertSame( array( self::SIMPLE_ID, self::VARIABLE_ID ), array_column( $bundle['items'], 'product_id' ) );
		$this->assertSame( $GLOBALS['__fbt_products'][ self::VARIATION_ID ], $bundle['items'][1]['product'] );
		$this->assertSame( self::VARIATION_ID, $bundle['items'][1]['variation_id'] );
	}

	public function test_bundle_with_only_unaddable_companions_is_not_rendered_at_all(): void {
		$this->bundle_of( array( array( 'id' => self::VARIABLE_ID ) ) );

		$this->assertNull( FBT_Data::bundle( self::MAIN_ID ) );
		$this->assertSame( '', $this->render() );
	}

	public function test_widget_does_not_show_the_unaddable_companion_or_count_it_in_the_totals(): void {
		$this->bundle_of(
			array(
				array( 'id' => self::SIMPLE_ID ),
				array( 'id' => self::VARIABLE_ID ),
			)
		);

		$html = $this->render();

		$this->assertStringContainsString( 'Simple companion', $html );
		$this->assertStringNotContainsString( 'Variable companion', $html );
		$this->assertSame( 1, substr_count( $html, 'class="storedash-fbt-checkbox"' ), 'Only the addable companion gets a checkbox.' );
		$this->assertStringNotContainsString( 'value="' . self::VARIABLE_ID . '"', $html );

		// Extras: 20 only (not 20 + 50). Total: 100 + 20 at 10% off = 118.
		$this->assertStringContainsString( 'data-fbt-items-total="20"', $html );
		$this->assertStringContainsString( '<span class="amount">118.00</span>', $html );
		$this->assertStringNotContainsString( '163.00', $html, 'The unaddable companion must not be in the grand total.' );
	}

	public function test_allow_list_still_names_the_variable_companion_for_headless_storefronts(): void {
		$this->bundle_of(
			array(
				array( 'id' => self::SIMPLE_ID ),
				array( 'id' => self::VARIABLE_ID ),
			)
		);

		// A headless storefront has its own option picker and adds the chosen
		// variation through the Store API: that must keep the bundle price.
		$this->assertSame( array( self::SIMPLE_ID, self::VARIABLE_ID ), FBT_Data::allowed_companion_ids( self::MAIN_ID ) );
		$this->assertTrue( FBT_Data::has_bundle_meta( self::MAIN_ID ) );

		$cart                = new FBT_Test_Cart();
		$cart->cart_contents = array(
			'main_line' => array(
				'product_id'   => self::MAIN_ID,
				'variation_id' => 0,
			),
		);
		$wc                  = new stdClass();
		$wc->cart            = $cart;
		$GLOBALS['__fbt_wc'] = $wc;

		$handler = ( new ReflectionClass( FBT_Cart::class ) )->newInstanceWithoutConstructor();
		$data    = $handler->store_api_cart_item_data(
			array(
				'id'             => self::VARIATION_ID,
				'quantity'       => 1,
				'variation'      => array(),
				'cart_item_data' => array(),
			),
			new FBT_Test_Store_Api_Request( array( FBT_Cart::STORE_API_PARAM => self::MAIN_ID ) )
		);

		$this->assertSame( '90', $data['cart_item_data']['storedash_fbt_price_item'] );
	}
}
