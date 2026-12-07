<?php
/**
 * Bundle "Add selected to cart" on a VARIABLE main product.
 *
 * WooCommerce refuses a variable product that arrives without a variation, so
 * the bundle button must carry the shopper's chosen variation through to
 * `WC_Cart::add_to_cart()`. The posted variation id is never trusted: it has
 * to be a purchasable variation OF the main product. With no variation chosen
 * the request fails with a clear message and nothing is added.
 *
 * Simple main products keep the exact call they always made.
 *
 * @package StoreDash\Tests\FBT
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Services\FBT\FBT_Cart;
use StoreDash\Services\FBT\FBT_Config;
use StoreDash\Services\FBT\FBT_Data;
use StoreDash\Services\FBT\FBT_Renderer;
use StoreDash\Services\FBT\FBT_Test_Json_Response;

require_once __DIR__ . '/fbt-stubs.php';

class FBT_Bundle_Variable_ProductTest extends TestCase {

	const VARIABLE_ID  = 500;
	const VARIATION_ID = 501;
	const SIMPLE_ID    = 600;
	const COMPANION_ID = 900;

	/** @var FBT_Test_Cart */
	private $cart;

	protected function setUp(): void {
		$variable       = new FBT_Test_Product( self::VARIABLE_ID );
		$variable->type = 'variable';

		$GLOBALS['__fbt_products'] = array(
			self::VARIABLE_ID  => $variable,
			self::VARIATION_ID => new FBT_Test_Variation( self::VARIATION_ID, self::VARIABLE_ID ),
			self::SIMPLE_ID    => new FBT_Test_Product( self::SIMPLE_ID ),
			self::COMPANION_ID => new FBT_Test_Product( self::COMPANION_ID ),
			// A variation of some OTHER variable product.
			701                => new FBT_Test_Variation( 701, 700 ),
		);

		// Both main products bundle the same companion at 10% off.
		$bundle                = array(
			'storedash_fbt_ids'      => array( array( 'id' => self::COMPANION_ID, 'qty' => 1 ) ),
			'storedash_fbt_discount' => '10',
		);
		$GLOBALS['__fbt_meta'] = array(
			self::VARIABLE_ID => $bundle,
			self::SIMPLE_ID   => $bundle,
		);

		$this->cart          = new FBT_Test_Cart();
		$wc                  = new stdClass();
		$wc->cart            = $this->cart;
		$GLOBALS['__fbt_wc'] = $wc;

		$GLOBALS['__seo_options'] = array();
		FBT_Config::flush_cache();
		FBT_Data::flush_cache();

		$_POST = array();
	}

	protected function tearDown(): void {
		$_POST = array();
	}

	/**
	 * Run the AJAX handler with the given POST body.
	 *
	 * @param array $post POST fields (nonce added).
	 * @return FBT_Test_Json_Response
	 */
	private function submit( array $post ): FBT_Test_Json_Response {
		$_POST   = array_merge( array( 'nonce' => 'n' ), $post );
		$handler = ( new ReflectionClass( FBT_Cart::class ) )->newInstanceWithoutConstructor();

		try {
			$handler->handle_add_bundle();
		} catch ( FBT_Test_Json_Response $response ) {
			return $response;
		}

		$this->fail( 'handle_add_bundle() sent no JSON response.' );
	}

	public function test_variable_main_product_is_added_with_the_chosen_variation(): void {
		$response = $this->submit(
			array(
				'product_id'   => (string) self::VARIABLE_ID,
				'variation_id' => (string) self::VARIATION_ID,
				'variation'    => '{"attribute_pa_size":"m"}',
				'items'        => '[]',
			)
		);

		$this->assertTrue( $response->ok, 'Bundle add failed: ' . wp_json_encode( $response->data ) );
		$this->assertSame(
			array( self::VARIABLE_ID, 1, self::VARIATION_ID, array( 'attribute_pa_size' => 'm' ) ),
			$this->cart->calls[0],
			'The main product must go to the cart as parent id + chosen variation id + its attributes.'
		);
	}

	public function test_variable_main_product_without_a_variation_fails_clearly_and_adds_nothing(): void {
		$response = $this->submit(
			array(
				'product_id' => (string) self::VARIABLE_ID,
				'items'      => '[{"id":' . self::COMPANION_ID . ',"qty":1}]',
			)
		);

		$this->assertFalse( $response->ok );
		$this->assertSame( 400, $response->status );
		$this->assertSame( 'Please choose product options before adding to cart.', $response->data['message'] );
		$this->assertSame( array(), $this->cart->calls, 'Nothing may be added when no variation was chosen.' );
	}

	public function test_variation_of_another_product_is_rejected(): void {
		$response = $this->submit(
			array(
				'product_id'   => (string) self::VARIABLE_ID,
				'variation_id' => '701',
				'items'        => '[]',
			)
		);

		$this->assertFalse( $response->ok );
		$this->assertSame( 400, $response->status );
		$this->assertSame( array(), $this->cart->calls, 'A variation that belongs to another product must never reach the cart.' );
	}

	public function test_non_variation_id_posted_as_the_variation_is_rejected(): void {
		$response = $this->submit(
			array(
				'product_id'   => (string) self::VARIABLE_ID,
				'variation_id' => (string) self::SIMPLE_ID,
				'items'        => '[]',
			)
		);

		$this->assertFalse( $response->ok );
		$this->assertSame( 400, $response->status );
		$this->assertSame( array(), $this->cart->calls );
	}

	public function test_unknown_variation_id_is_rejected(): void {
		$response = $this->submit(
			array(
				'product_id'   => (string) self::VARIABLE_ID,
				'variation_id' => '999999',
				'items'        => '[]',
			)
		);

		$this->assertFalse( $response->ok );
		$this->assertSame( 400, $response->status );
		$this->assertSame( array(), $this->cart->calls );
	}

	public function test_unpurchasable_variation_is_rejected(): void {
		$GLOBALS['__fbt_products'][ self::VARIATION_ID ]->fbt_purchasable = false;

		$response = $this->submit(
			array(
				'product_id'   => (string) self::VARIABLE_ID,
				'variation_id' => (string) self::VARIATION_ID,
				'items'        => '[]',
			)
		);

		$this->assertFalse( $response->ok );
		$this->assertSame( 400, $response->status );
		$this->assertSame( 'This product cannot be purchased.', $response->data['message'] );
		$this->assertSame( array(), $this->cart->calls );
	}

	public function test_only_attribute_fields_with_text_values_reach_the_cart(): void {
		$this->submit(
			array(
				'product_id'   => (string) self::VARIABLE_ID,
				'variation_id' => (string) self::VARIATION_ID,
				'variation'    => '{"attribute_pa_size":"m","attribute_colour":"Dark Blue","quantity":"99","storedash_fbt_price_item":"1","attribute_bad":{"x":"y"},"attribute_list":["a"]}',
				'items'        => '[]',
			)
		);

		$this->assertSame(
			array(
				'attribute_pa_size' => 'm',
				'attribute_colour'  => 'Dark Blue',
			),
			$this->cart->calls[0][3]
		);
	}

	public function test_malformed_variation_field_adds_the_variation_with_no_attributes(): void {
		$response = $this->submit(
			array(
				'product_id'   => (string) self::VARIABLE_ID,
				'variation_id' => (string) self::VARIATION_ID,
				'variation'    => 'not json',
				'items'        => '[]',
			)
		);

		$this->assertTrue( $response->ok );
		$this->assertSame( array( self::VARIABLE_ID, 1, self::VARIATION_ID, array() ), $this->cart->calls[0] );
	}

	public function test_companions_of_a_variable_main_product_stay_keyed_on_the_parent_product(): void {
		$response = $this->submit(
			array(
				'product_id'   => (string) self::VARIABLE_ID,
				'variation_id' => (string) self::VARIATION_ID,
				'variation'    => '{"attribute_pa_size":"m"}',
				'items'        => '[{"id":' . self::COMPANION_ID . ',"qty":2}]',
			)
		);

		$main_key = 'key_' . self::VARIABLE_ID . '_' . self::VARIATION_ID;

		$this->assertTrue( $response->ok );
		$this->assertSame( $main_key, $response->data['main_key'] );
		$this->assertSame( 10.0, $response->data['discount'] );
		$this->assertSame(
			array(
				self::COMPANION_ID,
				2,
				0,
				array(),
				array(
					'storedash_fbt_parent_id'  => self::VARIABLE_ID,
					'storedash_fbt_parent_key' => $main_key,
					'storedash_fbt_price_item' => '90',
				),
			),
			$this->cart->calls[1]
		);
		$this->assertSame( $response->data['companion_keys'], $this->cart->cart_contents[ $main_key ]['storedash_fbt_keys'] );
	}

	public function test_simple_main_product_is_added_exactly_as_before(): void {
		$response = $this->submit(
			array(
				'product_id'   => (string) self::SIMPLE_ID,
				// Stray variation fields on a simple product are ignored.
				'variation_id' => (string) self::VARIATION_ID,
				'variation'    => '{"attribute_pa_size":"m"}',
				'items'        => '[{"id":' . self::COMPANION_ID . ',"qty":1}]',
			)
		);

		$this->assertTrue( $response->ok );
		$this->assertSame( array( self::SIMPLE_ID, 1 ), $this->cart->calls[0], 'A simple main product keeps the plain add_to_cart( id, 1 ) call.' );
		$this->assertSame( 'key_' . self::SIMPLE_ID . '_0', $response->data['main_key'] );
		$this->assertCount( 1, $response->data['companion_keys'] );
	}

	public function test_widget_markup_tells_the_script_the_main_product_is_variable(): void {
		$config = FBT_Config::get();

		$variable_html = FBT_Renderer::render( $config, $GLOBALS['__fbt_products'][ self::VARIABLE_ID ] );
		$this->assertStringContainsString( 'data-product-id="' . self::VARIABLE_ID . '"', $variable_html );
		$this->assertStringContainsString(
			'data-product-type="variable"',
			$variable_html,
			'Without the product type the script cannot know it has to send the chosen variation.'
		);

		$simple_html = FBT_Renderer::render( $config, $GLOBALS['__fbt_products'][ self::SIMPLE_ID ] );
		$this->assertStringContainsString( 'data-product-id="' . self::SIMPLE_ID . '"', $simple_html );
		$this->assertStringContainsString( 'data-product-type="simple"', $simple_html );
	}

	public function test_widget_rendered_for_a_variation_points_at_its_variable_parent(): void {
		$html = FBT_Renderer::render( FBT_Config::get(), $GLOBALS['__fbt_products'][ self::VARIATION_ID ] );

		$this->assertStringContainsString( 'data-product-id="' . self::VARIABLE_ID . '"', $html );
		$this->assertStringContainsString( 'data-product-type="variable"', $html );
	}
}
