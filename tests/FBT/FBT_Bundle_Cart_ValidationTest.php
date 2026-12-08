<?php
/**
 * The bundle button honours `woocommerce_add_to_cart_validation`.
 *
 * WooCommerce's own add-to-cart handlers (product form, AJAX button, Store
 * API) ask this filter before they add anything; WC_Cart::add_to_cart()
 * itself does not. Stores hook rules onto it: minimum / maximum quantities,
 * purchase restrictions, WooCommerce's own password-protected-product check.
 * The bundle button must ask too — for the main product and for every
 * companion — with the same arguments WooCommerce passes:
 * `( $passed, $product_id, $quantity )`, plus `$variation_id, $variations`
 * for a variation.
 *
 * A product the filter refuses is not added. With nothing hooked, the bundle
 * is added exactly as before.
 *
 * @package StoreDash\Tests\FBT
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Services\FBT\FBT_Cart;
use StoreDash\Services\FBT\FBT_Data;
use StoreDash\Services\FBT\FBT_Test_Json_Response;

require_once __DIR__ . '/fbt-stubs.php';

class FBT_Bundle_Cart_ValidationTest extends TestCase {

	const HOOK = 'woocommerce_add_to_cart_validation';

	const SIMPLE_ID         = 600;
	const VARIABLE_ID       = 500;
	const VARIATION_ID      = 501;
	const COMPANION_A       = 900;
	const COMPANION_B       = 901;
	const COMPANION_PARENT  = 700;
	const COMPANION_VARIANT = 701;

	/** @var FBT_Test_Cart */
	private $cart;

	protected function setUp(): void {
		$variable       = new FBT_Test_Product( self::VARIABLE_ID );
		$variable->type = 'variable';

		$companion_parent       = new FBT_Test_Product( self::COMPANION_PARENT );
		$companion_parent->type = 'variable';

		$companion_variant                           = new FBT_Test_Variation( self::COMPANION_VARIANT, self::COMPANION_PARENT );
		$companion_variant->fbt_variation_attributes = array( 'attribute_pa_size' => 'm' );

		$GLOBALS['__fbt_products'] = array(
			self::SIMPLE_ID         => new FBT_Test_Product( self::SIMPLE_ID ),
			self::VARIABLE_ID       => $variable,
			self::VARIATION_ID      => new FBT_Test_Variation( self::VARIATION_ID, self::VARIABLE_ID ),
			self::COMPANION_A       => new FBT_Test_Product( self::COMPANION_A ),
			self::COMPANION_B       => new FBT_Test_Product( self::COMPANION_B ),
			self::COMPANION_PARENT  => $companion_parent,
			self::COMPANION_VARIANT => $companion_variant,
		);

		// Two simple companions and one stored variation, 10% off.
		$bundle                = array(
			'storedash_fbt_ids'      => array(
				array( 'id' => self::COMPANION_A ),
				array( 'id' => self::COMPANION_B ),
				array(
					'id'           => self::COMPANION_PARENT,
					'variation_id' => self::COMPANION_VARIANT,
				),
			),
			'storedash_fbt_discount' => '10',
		);
		$GLOBALS['__fbt_meta'] = array(
			self::SIMPLE_ID   => $bundle,
			self::VARIABLE_ID => $bundle,
		);

		$this->cart          = new FBT_Test_Cart();
		$wc                  = new stdClass();
		$wc->cart            = $this->cart;
		$GLOBALS['__fbt_wc'] = $wc;

		$GLOBALS['__fbt_filters']      = array();
		$GLOBALS['__fbt_filter_calls'] = array();
		$GLOBALS['__fbt_notices']      = array();

		FBT_Data::flush_cache();
		$_POST = array();
	}

	protected function tearDown(): void {
		$GLOBALS['__fbt_filters']      = array();
		$GLOBALS['__fbt_filter_calls'] = array();
		$GLOBALS['__fbt_notices']      = array();
		$_POST                         = array();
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

	/**
	 * Every recorded call of the validation filter, without the hook name.
	 *
	 * @return array<int, array>
	 */
	private function validation_calls(): array {
		$calls = array();
		foreach ( $GLOBALS['__fbt_filter_calls'] as $call ) {
			if ( self::HOOK === $call[0] ) {
				$calls[] = array_slice( $call, 1 );
			}
		}

		return $calls;
	}

	/**
	 * Hook a store rule that refuses the given product ids, with a notice,
	 * like a real validation plugin.
	 *
	 * @param int[] $refused Product ids to refuse.
	 */
	private function refuse( array $refused ): void {
		$GLOBALS['__fbt_filters'][ self::HOOK ] = static function ( $passed, $product_id ) use ( $refused ) {
			if ( in_array( (int) $product_id, $refused, true ) ) {
				\StoreDash\Services\FBT\wc_add_notice( 'Not allowed by a store rule.', 'error' );
				return false;
			}
			return $passed;
		};
	}

	private function items( array $ids, int $qty = 1 ): string {
		$items = array();
		foreach ( $ids as $id ) {
			$items[] = array(
				'id'  => $id,
				'qty' => $qty,
			);
		}

		return json_encode( $items );
	}

	// --- The filter is asked, with WooCommerce's own arguments ---------------.

	public function test_simple_main_product_and_companions_are_validated_like_woocommerce_does(): void {
		$this->submit(
			array(
				'product_id' => (string) self::SIMPLE_ID,
				'items'      => $this->items( array( self::COMPANION_A, self::COMPANION_B ), 2 ),
			)
		);

		$this->assertSame(
			array(
				array( true, self::SIMPLE_ID, 1 ),
				array( true, self::COMPANION_A, 2 ),
				array( true, self::COMPANION_B, 2 ),
			),
			$this->validation_calls()
		);
	}

	public function test_variable_main_product_is_validated_with_its_variation_and_attributes(): void {
		$this->submit(
			array(
				'product_id'   => (string) self::VARIABLE_ID,
				'variation_id' => (string) self::VARIATION_ID,
				'variation'    => '{"attribute_pa_size":"m"}',
				'items'        => '[]',
			)
		);

		$this->assertSame(
			array(
				array( true, self::VARIABLE_ID, 1, self::VARIATION_ID, array( 'attribute_pa_size' => 'm' ) ),
			),
			$this->validation_calls()
		);
	}

	public function test_variation_companion_is_validated_as_parent_product_plus_variation(): void {
		$this->submit(
			array(
				'product_id' => (string) self::SIMPLE_ID,
				'items'      => $this->items( array( self::COMPANION_VARIANT ), 3 ),
			)
		);

		$this->assertSame(
			array(
				array( true, self::SIMPLE_ID, 1 ),
				array( true, self::COMPANION_PARENT, 3, self::COMPANION_VARIANT, array( 'attribute_pa_size' => 'm' ) ),
			),
			$this->validation_calls()
		);
	}

	public function test_each_product_is_validated_before_it_is_added(): void {
		$cart  = $this->cart;
		$added = array();

		$GLOBALS['__fbt_filters'][ self::HOOK ] = static function ( $passed, $product_id ) use ( $cart, &$added ) {
			$added[ (int) $product_id ] = count( $cart->calls );
			return $passed;
		};

		$this->submit(
			array(
				'product_id' => (string) self::SIMPLE_ID,
				'items'      => $this->items( array( self::COMPANION_A ) ),
			)
		);

		$this->assertSame(
			array(
				self::SIMPLE_ID   => 0, // Nothing in the cart yet.
				self::COMPANION_A => 1, // Only the main product.
			),
			$added
		);
	}

	public function test_product_outside_the_bundle_is_refused_without_asking_the_filter(): void {
		$response = $this->submit(
			array(
				'product_id' => (string) self::SIMPLE_ID,
				'items'      => $this->items( array( 4242 ) ),
			)
		);

		$this->assertSame( array( 4242 ), $response->data['failed'] );
		$this->assertSame( array( array( true, self::SIMPLE_ID, 1 ) ), $this->validation_calls() );
	}

	// --- A refused product is not added --------------------------------------.

	public function test_refused_main_product_adds_nothing_and_shows_the_rules_reason(): void {
		$this->refuse( array( self::SIMPLE_ID ) );

		$response = $this->submit(
			array(
				'product_id' => (string) self::SIMPLE_ID,
				'items'      => $this->items( array( self::COMPANION_A ) ),
			)
		);

		$this->assertFalse( $response->ok );
		$this->assertSame( 400, $response->status );
		$this->assertSame( array( 'message' => 'Not allowed by a store rule.' ), $response->data, 'the shopper sees why, not a generic error' );
		$this->assertSame( array(), $this->cart->calls, 'Nothing may be added when the main product is refused.' );
		$this->assertSame( array(), $this->cart->cart_contents );
		$this->assertSame( array(), $GLOBALS['__fbt_notices'], 'The rule\'s notice must not leak onto the next page load.' );
	}

	public function test_refused_main_product_reason_is_plain_text(): void {
		$GLOBALS['__fbt_filters'][ self::HOOK ] = static function () {
			\StoreDash\Services\FBT\wc_add_notice( '<strong>Gift message</strong> is a required field &amp; must be filled in.', 'error' );
			return false;
		};

		$response = $this->submit(
			array(
				'product_id' => (string) self::SIMPLE_ID,
				'items'      => '[]',
			)
		);

		$this->assertSame( 'Gift message is a required field & must be filled in.', $response->data['message'] );
	}

	public function test_refused_main_product_without_a_notice_falls_back_to_the_generic_message(): void {
		$GLOBALS['__fbt_filters'][ self::HOOK ] = static function () {
			return false;
		};

		$response = $this->submit(
			array(
				'product_id' => (string) self::SIMPLE_ID,
				'items'      => '[]',
			)
		);

		$this->assertSame( 'Could not add to cart. Please try again.', $response->data['message'] );
	}

	public function test_refused_variable_main_product_adds_nothing(): void {
		$this->refuse( array( self::VARIABLE_ID ) );

		$response = $this->submit(
			array(
				'product_id'   => (string) self::VARIABLE_ID,
				'variation_id' => (string) self::VARIATION_ID,
				'variation'    => '{"attribute_pa_size":"m"}',
				'items'        => $this->items( array( self::COMPANION_A ) ),
			)
		);

		$this->assertFalse( $response->ok );
		$this->assertSame( 400, $response->status );
		$this->assertSame( array(), $this->cart->calls );
	}

	public function test_refused_companion_is_not_added_and_is_reported_as_failed(): void {
		$this->refuse( array( self::COMPANION_A ) );

		$response = $this->submit(
			array(
				'product_id' => (string) self::SIMPLE_ID,
				'items'      => $this->items( array( self::COMPANION_A, self::COMPANION_B ) ),
			)
		);

		$this->assertTrue( $response->ok );
		$this->assertSame( array( self::COMPANION_A ), $response->data['failed'] );
		$this->assertSame( array( 'key_' . self::COMPANION_B . '_0' ), $response->data['companion_keys'] );
		$this->assertSame(
			array( 'key_' . self::SIMPLE_ID . '_0', 'key_' . self::COMPANION_B . '_0' ),
			array_keys( $this->cart->cart_contents ),
			'The refused companion must not be in the cart.'
		);
		$this->assertSame( array(), $GLOBALS['__fbt_notices'] );
	}

	public function test_refused_variation_companion_is_not_added(): void {
		// The rule is keyed on the parent product, as on the product page.
		$this->refuse( array( self::COMPANION_PARENT ) );

		$response = $this->submit(
			array(
				'product_id' => (string) self::SIMPLE_ID,
				'items'      => $this->items( array( self::COMPANION_VARIANT ) ),
			)
		);

		$this->assertTrue( $response->ok );
		$this->assertSame( array( self::COMPANION_VARIANT ), $response->data['failed'] );
		$this->assertSame( array(), $response->data['companion_keys'] );
		$this->assertCount( 1, $this->cart->calls, 'Only the main product reaches the cart.' );
	}

	/**
	 * @dataProvider falsy_results
	 *
	 * @param mixed $result What the hooked rule returns.
	 */
	public function test_any_falsy_filter_result_refuses_the_product( $result ): void {
		$GLOBALS['__fbt_filters'][ self::HOOK ] = static function () use ( $result ) {
			return $result;
		};

		$response = $this->submit(
			array(
				'product_id' => (string) self::SIMPLE_ID,
				'items'      => '[]',
			)
		);

		$this->assertFalse( $response->ok );
		$this->assertSame( array(), $this->cart->calls );
	}

	public function falsy_results(): array {
		return array(
			'false'        => array( false ),
			'null'         => array( null ),
			'zero'         => array( 0 ),
			'empty string' => array( '' ),
		);
	}

	// --- Nothing hooked: exactly the old behaviour ---------------------------.

	public function test_bundle_is_added_exactly_as_before_when_no_rule_is_hooked(): void {
		$response = $this->submit(
			array(
				'product_id' => (string) self::SIMPLE_ID,
				'items'      => $this->items( array( self::COMPANION_A, self::COMPANION_VARIANT ), 2 ),
			)
		);

		$main_key = 'key_' . self::SIMPLE_ID . '_0';
		$fbt_data = array(
			'storedash_fbt_parent_id'  => self::SIMPLE_ID,
			'storedash_fbt_parent_key' => $main_key,
			'storedash_fbt_price_item' => '90',
		);

		$this->assertSame(
			array(
				array( self::SIMPLE_ID, 1 ),
				array( self::COMPANION_A, 2, 0, array(), $fbt_data ),
				array( self::COMPANION_VARIANT, 2, 0, array(), $fbt_data ),
			),
			$this->cart->calls,
			'The add_to_cart() calls must be the ones the handler always made.'
		);
		$this->assertTrue( $response->ok );
		$this->assertSame(
			array(
				'main_key'       => $main_key,
				'companion_keys' => array( 'key_' . self::COMPANION_A . '_0', 'key_' . self::COMPANION_VARIANT . '_0' ),
				'failed'         => array(),
				'discount'       => 10.0,
				'items_count'    => 3,
				'cart_hash'      => 'hash',
			),
			$response->data
		);
	}

	public function test_a_rule_that_approves_everything_changes_nothing(): void {
		$GLOBALS['__fbt_filters'][ self::HOOK ] = static function ( $passed ) {
			return $passed;
		};

		$response = $this->submit(
			array(
				'product_id' => (string) self::SIMPLE_ID,
				'items'      => $this->items( array( self::COMPANION_A, self::COMPANION_B ) ),
			)
		);

		$this->assertTrue( $response->ok );
		$this->assertSame( array(), $response->data['failed'] );
		$this->assertCount( 3, $this->cart->calls );
	}
}
