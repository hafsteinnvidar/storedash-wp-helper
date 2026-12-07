<?php
/**
 * A second "Add selected to cart" click on the same product page.
 *
 * The main cart line carries `storedash_fbt_keys`: the companion lines that
 * leave the cart with it. A second click (other companions ticked) must ADD
 * to that list. If it replaced the list, the first click's companions would
 * lose their link and stay in the cart — still at the bundle price — after
 * the shopper removes the main product.
 *
 * @package StoreDash\Tests\FBT
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Services\FBT\FBT_Cart;
use StoreDash\Services\FBT\FBT_Data;
use StoreDash\Services\FBT\FBT_Test_Json_Response;

require_once __DIR__ . '/fbt-stubs.php';

/**
 * Cart double that keeps a line across adds, the way WC_Cart::add_to_cart()
 * does: adding a product that is already in the cart raises its quantity and
 * keeps everything else on the line. It fires `woocommerce_add_to_cart` and
 * `woocommerce_cart_item_removed` at the FBT handler like WooCommerce would.
 */
class FBT_Test_Persistent_Cart extends FBT_Test_Cart {

	/** @var array<string, array> */
	public $removed_cart_contents = array();

	/** @var FBT_Cart|null Receives the two WooCommerce actions; null = hooks not wired. */
	public $handler = null;

	public function add_to_cart( $product_id = 0, $quantity = 1, $variation_id = 0, $variation = array(), $cart_item_data = array() ) {
		$this->calls[] = func_get_args();

		$product = \StoreDash\Services\FBT\wc_get_product( $product_id );
		if ( ! $product || ( ! $variation_id && $product->is_type( 'variable' ) ) ) {
			return false;
		}

		$key = 'key_' . $product_id . '_' . $variation_id;

		if ( isset( $this->cart_contents[ $key ] ) ) {
			$this->cart_contents[ $key ]['quantity'] += $quantity;
		} else {
			$this->cart_contents[ $key ] = array_merge(
				$cart_item_data,
				array(
					'product_id'   => $product_id,
					'variation_id' => $variation_id,
					'variation'    => $variation,
					'quantity'     => $quantity,
				)
			);
		}

		if ( $this->handler ) {
			$this->handler->link_companion_to_parent( $key, $product_id, $quantity, $variation_id, $variation, $cart_item_data );
		}

		return $key;
	}

	public function remove_cart_item( $key ) {
		if ( ! isset( $this->cart_contents[ $key ] ) ) {
			return false;
		}

		$this->removed_cart_contents[ $key ] = $this->cart_contents[ $key ];
		unset( $this->cart_contents[ $key ] );

		if ( $this->handler ) {
			$this->handler->remove_companion_items( $key, $this );
		}

		return true;
	}
}

class FBT_Bundle_Second_ClickTest extends TestCase {

	const MAIN_ID = 600;
	const A_ID    = 900;
	const B_ID    = 901;

	const MAIN_KEY = 'key_600_0';
	const A_KEY    = 'key_900_0';
	const B_KEY    = 'key_901_0';

	/** @var FBT_Test_Persistent_Cart */
	private $cart;

	/** @var FBT_Cart */
	private $handler;

	protected function setUp(): void {
		$a        = new FBT_Test_Product( self::A_ID );
		$a->price = '200';
		$b        = new FBT_Test_Product( self::B_ID );
		$b->price = '50';

		$GLOBALS['__fbt_products'] = array(
			self::MAIN_ID => new FBT_Test_Product( self::MAIN_ID ),
			self::A_ID    => $a,
			self::B_ID    => $b,
		);

		$GLOBALS['__fbt_meta'] = array(
			self::MAIN_ID => array(
				'storedash_fbt_ids'      => array(
					array( 'id' => self::A_ID ),
					array( 'id' => self::B_ID ),
				),
				'storedash_fbt_discount' => '10',
			),
		);

		$this->handler       = ( new ReflectionClass( FBT_Cart::class ) )->newInstanceWithoutConstructor();
		$this->cart          = new FBT_Test_Persistent_Cart();
		$this->cart->handler = $this->handler;

		$wc                  = new stdClass();
		$wc->cart            = $this->cart;
		$GLOBALS['__fbt_wc'] = $wc;

		FBT_Data::flush_cache();
		$_POST = array();
	}

	protected function tearDown(): void {
		$_POST = array();
	}

	/**
	 * One click on the bundle button with the given companions ticked.
	 *
	 * @param int[] $companion_ids Ticked companion ids.
	 * @return FBT_Test_Json_Response
	 */
	private function click( array $companion_ids ): FBT_Test_Json_Response {
		$items = array();
		foreach ( $companion_ids as $id ) {
			$items[] = array(
				'id'  => $id,
				'qty' => 1,
			);
		}

		$_POST = array(
			'nonce'      => 'n',
			'product_id' => (string) self::MAIN_ID,
			'items'      => json_encode( $items ),
		);

		try {
			$this->handler->handle_add_bundle();
		} catch ( FBT_Test_Json_Response $response ) {
			return $response;
		}

		$this->fail( 'handle_add_bundle() sent no JSON response.' );
	}

	public function test_second_click_keeps_the_first_clicks_companion_linked_to_the_main_line(): void {
		$this->click( array( self::A_ID ) );
		$this->click( array( self::B_ID ) );

		$this->assertSame(
			array( self::A_KEY, self::B_KEY ),
			$this->cart->cart_contents[ self::MAIN_KEY ]['storedash_fbt_keys'],
			'The first click\'s companion must still be linked to the main line after a second click.'
		);
	}

	public function test_first_click_links_survive_even_when_the_add_to_cart_hook_is_not_wired(): void {
		$this->cart->handler = null;

		$this->click( array( self::A_ID ) );
		$this->click( array( self::B_ID ) );

		$this->assertSame( array( self::A_KEY, self::B_KEY ), $this->cart->cart_contents[ self::MAIN_KEY ]['storedash_fbt_keys'] );
	}

	public function test_removing_the_main_product_removes_the_companions_of_both_clicks(): void {
		$this->click( array( self::A_ID ) );
		$this->click( array( self::B_ID ) );

		$this->cart->remove_cart_item( self::MAIN_KEY );

		$this->assertSame(
			array(),
			array_keys( $this->cart->cart_contents ),
			'No companion may stay in the cart at the bundle price once its main product is gone.'
		);
	}

	public function test_bundle_price_of_each_companion_line_is_the_same_after_a_second_click(): void {
		$this->click( array( self::A_ID ) );

		$a_line_after_first  = $this->cart->cart_contents[ self::A_KEY ];
		$a_price_after_first = FBT_Cart::fbt_unit_price( $a_line_after_first );

		$this->click( array( self::B_ID ) );

		$this->assertSame( 180.0, $a_price_after_first );
		$this->assertSame( $a_line_after_first, $this->cart->cart_contents[ self::A_KEY ], 'The first companion line is not touched by the second click.' );
		$this->assertSame( 180.0, FBT_Cart::fbt_unit_price( $this->cart->cart_contents[ self::A_KEY ] ) );
		$this->assertSame( 45.0, FBT_Cart::fbt_unit_price( $this->cart->cart_contents[ self::B_KEY ] ) );
		$this->assertSame(
			array(
				'storedash_fbt_parent_id'  => self::MAIN_ID,
				'storedash_fbt_parent_key' => self::MAIN_KEY,
				'storedash_fbt_price_item' => '90',
				'product_id'               => self::B_ID,
				'variation_id'             => 0,
				'variation'                => array(),
				'quantity'                 => 1,
			),
			$this->cart->cart_contents[ self::B_KEY ]
		);
		// The main line is never a discounted line.
		$this->assertNull( FBT_Cart::fbt_unit_price( $this->cart->cart_contents[ self::MAIN_KEY ] ) );
	}

	public function test_response_and_cart_line_keys_of_the_second_click_keep_their_shape(): void {
		$first  = $this->click( array( self::A_ID ) );
		$second = $this->click( array( self::B_ID ) );

		$this->assertTrue( $first->ok );
		$this->assertTrue( $second->ok );
		$this->assertSame(
			array(
				'main_key'       => self::MAIN_KEY,
				'companion_keys' => array( self::A_KEY ),
				'failed'         => array(),
				'discount'       => 10.0,
				'items_count'    => 2,
				'cart_hash'      => 'hash',
			),
			$first->data
		);
		// `companion_keys` reports THIS click's companions only, as before.
		$this->assertSame(
			array(
				'main_key'       => self::MAIN_KEY,
				'companion_keys' => array( self::B_KEY ),
				'failed'         => array(),
				'discount'       => 10.0,
				'items_count'    => 3,
				'cart_hash'      => 'hash',
			),
			$second->data
		);
		$this->assertSame( array( self::MAIN_KEY, self::A_KEY, self::B_KEY ), array_keys( $this->cart->cart_contents ) );
		$this->assertSame( 2, $this->cart->cart_contents[ self::MAIN_KEY ]['quantity'] );
	}

	public function test_same_companion_on_both_clicks_is_linked_once(): void {
		$this->click( array( self::A_ID ) );
		$this->click( array( self::A_ID ) );

		$this->assertSame( array( self::A_KEY ), $this->cart->cart_contents[ self::MAIN_KEY ]['storedash_fbt_keys'] );
		$this->assertSame( 2, $this->cart->cart_contents[ self::A_KEY ]['quantity'] );
	}

	public function test_single_click_links_exactly_its_own_companions(): void {
		$response = $this->click( array( self::A_ID, self::B_ID ) );

		$this->assertSame( array( self::A_KEY, self::B_KEY ), $response->data['companion_keys'] );
		$this->assertSame( $response->data['companion_keys'], $this->cart->cart_contents[ self::MAIN_KEY ]['storedash_fbt_keys'] );
	}

	public function test_second_click_with_nothing_ticked_leaves_the_links_alone(): void {
		$this->click( array( self::A_ID ) );
		$response = $this->click( array() );

		$this->assertSame( array(), $response->data['companion_keys'] );
		$this->assertSame( array( self::A_KEY ), $this->cart->cart_contents[ self::MAIN_KEY ]['storedash_fbt_keys'] );
	}
}
