<?php
/**
 * Headless (Store API) bundle path: which `/cart/add-item` requests get the
 * bundle discount.
 *
 * A storefront sends the main product's id as `storedash_fbt_parent` on a
 * companion add. FBT_Cart::store_api_cart_item_data() tags the new line with
 * the FBT meta only when every gate passes; anything else is added as a
 * normal full-price line. The discount is always read from the main
 * product's own bundle meta — never from the request.
 *
 * FBT_Cart::link_companion_to_parent() then records the companion on the
 * main line, so removing the main product removes it too.
 *
 * @package StoreDash\Tests\FBT
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Services\FBT\FBT_Cart;
use StoreDash\Services\FBT\FBT_Data;

require_once __DIR__ . '/fbt-stubs.php';

if ( ! class_exists( 'WP_REST_Request' ) ) {
	/**
	 * Minimal WP_REST_Request double. Same shape as the guarded copy in
	 * tests/Credit/Credit_ControllersTest.php, so whichever file loads first
	 * serves every suite.
	 */
	class WP_REST_Request { // phpcs:ignore
		private $body;
		public function __construct( array $body = array() ) {
			$this->body = json_encode( $body );
		}
		public function get_body() {
			return $this->body;
		}
		public function get_params() {
			return array();
		}
		public function get_param( $key ) {
			return null;
		}
	}
}

/** Store API add-item request double: plain params. */
class FBT_Test_Store_Api_Request extends WP_REST_Request {

	/** @var array */
	public $params = array();

	public function __construct( array $params = array() ) {
		$this->params = $params;
	}

	public function get_param( $key ) {
		return $this->params[ $key ] ?? null;
	}
}

class FBT_Cart_Store_Api_TaggingTest extends TestCase {

	const MAIN_ID           = 600;
	const COMPANION_ID      = 900;
	const VARIABLE_COMP_ID  = 700;
	const VARIATION_COMP_ID = 701;
	const STRANGER_ID       = 950;
	const MAIN_KEY          = 'main_line_key';

	/** @var FBT_Test_Cart */
	private $cart;

	/** @var FBT_Cart */
	private $handler;

	protected function setUp(): void {
		$variable_companion       = new FBT_Test_Product( self::VARIABLE_COMP_ID );
		$variable_companion->type = 'variable';

		$GLOBALS['__fbt_products'] = array(
			self::MAIN_ID           => new FBT_Test_Product( self::MAIN_ID ),
			self::COMPANION_ID      => new FBT_Test_Product( self::COMPANION_ID ),
			self::VARIABLE_COMP_ID  => $variable_companion,
			self::VARIATION_COMP_ID => new FBT_Test_Variation( self::VARIATION_COMP_ID, self::VARIABLE_COMP_ID ),
			self::STRANGER_ID       => new FBT_Test_Product( self::STRANGER_ID ),
		);

		// The main product bundles one simple and one variable companion, 10% off.
		$GLOBALS['__fbt_meta'] = array(
			self::MAIN_ID => array(
				'storedash_fbt_ids'      => array(
					array( 'id' => self::COMPANION_ID ),
					array( 'id' => self::VARIABLE_COMP_ID ),
				),
				'storedash_fbt_discount' => '10',
			),
		);

		$this->cart                = new FBT_Test_Cart();
		$this->cart->cart_contents = array(
			self::MAIN_KEY => array(
				'product_id'   => self::MAIN_ID,
				'variation_id' => 0,
				'quantity'     => 1,
			),
		);

		$wc                  = new stdClass();
		$wc->cart            = $this->cart;
		$GLOBALS['__fbt_wc'] = $wc;

		FBT_Data::flush_cache();

		$this->handler = ( new ReflectionClass( FBT_Cart::class ) )->newInstanceWithoutConstructor();
	}

	/**
	 * The add-item data WooCommerce hands the filter.
	 *
	 * @param int $id Product id being added.
	 * @return array
	 */
	private function add_data( int $id ): array {
		return array(
			'id'             => $id,
			'quantity'       => 1,
			'variation'      => array(),
			'cart_item_data' => array(),
		);
	}

	/**
	 * Run the filter for a companion add naming a main product.
	 *
	 * @param int   $id     Product id being added.
	 * @param mixed $parent `storedash_fbt_parent` param (null = not sent).
	 * @param array $extra  Extra request params.
	 * @return array
	 */
	private function tag( int $id, $parent = self::MAIN_ID, array $extra = array() ): array {
		$params = $extra;
		if ( null !== $parent ) {
			$params[ FBT_Cart::STORE_API_PARAM ] = $parent;
		}

		return $this->handler->store_api_cart_item_data( $this->add_data( $id ), new FBT_Test_Store_Api_Request( $params ) );
	}

	public function test_companion_of_a_main_product_in_the_cart_is_tagged_with_the_bundle_meta(): void {
		$data = $this->tag( self::COMPANION_ID );

		$this->assertSame(
			array(
				'storedash_fbt_parent_id'  => self::MAIN_ID,
				'storedash_fbt_parent_key' => self::MAIN_KEY,
				'storedash_fbt_price_item' => '90',
			),
			$data['cart_item_data']
		);
		// The rest of the add-item data is passed through untouched.
		$this->assertSame( self::COMPANION_ID, $data['id'] );
		$this->assertSame( 1, $data['quantity'] );
		$this->assertSame( array(), $data['variation'] );
	}

	public function test_fractional_discount_is_stored_as_the_percent_left_to_pay(): void {
		$GLOBALS['__fbt_meta'][ self::MAIN_ID ]['storedash_fbt_discount'] = '12.5';

		$data = $this->tag( self::COMPANION_ID );

		$this->assertSame( '87.5', $data['cart_item_data']['storedash_fbt_price_item'] );
	}

	public function test_hundred_percent_discount_tags_the_line_but_charges_full_price(): void {
		$GLOBALS['__fbt_meta'][ self::MAIN_ID ]['storedash_fbt_discount'] = '100';
		$GLOBALS['__fbt_products'][ self::COMPANION_ID ]->price           = '200';

		$data = $this->tag( self::COMPANION_ID );

		// "0% left to pay" is not a price the cart acts on: no free companions.
		$this->assertSame( '0', $data['cart_item_data']['storedash_fbt_price_item'] );
		$this->assertNull(
			FBT_Cart::fbt_unit_price(
				array_merge(
					array(
						'product_id'   => self::COMPANION_ID,
						'variation_id' => 0,
					),
					$data['cart_item_data']
				)
			)
		);
	}

	public function test_parent_id_sent_as_a_string_is_accepted(): void {
		$data = $this->tag( self::COMPANION_ID, (string) self::MAIN_ID );

		$this->assertSame( self::MAIN_ID, $data['cart_item_data']['storedash_fbt_parent_id'] );
	}

	public function test_discount_comes_from_the_main_product_meta_never_from_the_request(): void {
		$data = $this->tag(
			self::COMPANION_ID,
			self::MAIN_ID,
			array(
				'storedash_fbt_price_item' => '1',
				'storedash_fbt_discount'   => '99',
				'discount'                 => '99',
			)
		);

		$this->assertSame( '90', $data['cart_item_data']['storedash_fbt_price_item'] );
	}

	public function test_cart_item_data_set_by_another_plugin_is_kept_and_fbt_keys_overwritten(): void {
		$add                   = $this->add_data( self::COMPANION_ID );
		$add['cart_item_data'] = array(
			'other_plugin_key'         => 'kept',
			'storedash_fbt_price_item' => '1',
		);

		$data = $this->handler->store_api_cart_item_data(
			$add,
			new FBT_Test_Store_Api_Request( array( FBT_Cart::STORE_API_PARAM => self::MAIN_ID ) )
		);

		$this->assertSame( 'kept', $data['cart_item_data']['other_plugin_key'] );
		$this->assertSame( '90', $data['cart_item_data']['storedash_fbt_price_item'] );
	}

	public function test_variation_of_an_allowed_variable_companion_is_tagged(): void {
		// The bundle lists the variable parent; the storefront adds one of its variations.
		$data = $this->tag( self::VARIATION_COMP_ID );

		$this->assertSame( '90', $data['cart_item_data']['storedash_fbt_price_item'] );
		$this->assertSame( self::MAIN_KEY, $data['cart_item_data']['storedash_fbt_parent_key'] );
	}

	public function test_main_line_is_found_by_its_variation_id(): void {
		// Bundle meta keyed on a product that sits in the cart as a variation id.
		$this->cart->cart_contents = array(
			self::MAIN_KEY => array(
				'product_id'   => 601,
				'variation_id' => self::MAIN_ID,
				'quantity'     => 1,
			),
		);

		$data = $this->tag( self::COMPANION_ID );

		$this->assertSame( self::MAIN_KEY, $data['cart_item_data']['storedash_fbt_parent_key'] );
	}

	public function test_request_without_a_parent_is_a_normal_add(): void {
		$this->assertSame( $this->add_data( self::COMPANION_ID ), $this->tag( self::COMPANION_ID, null ) );
		$this->assertSame( $this->add_data( self::COMPANION_ID ), $this->tag( self::COMPANION_ID, 0 ) );
		$this->assertSame( $this->add_data( self::COMPANION_ID ), $this->tag( self::COMPANION_ID, 'abc' ) );
	}

	public function test_product_naming_itself_as_parent_is_a_normal_add(): void {
		$this->assertSame( $this->add_data( self::MAIN_ID ), $this->tag( self::MAIN_ID ) );
	}

	public function test_add_without_a_product_id_is_left_alone(): void {
		$this->assertSame( $this->add_data( 0 ), $this->tag( 0 ) );
	}

	/**
	 * @dataProvider no_discount_meta
	 *
	 * @param string|null $discount Stored bundle discount (null = no meta).
	 */
	public function test_main_product_without_a_bundle_discount_gives_a_normal_add( $discount ): void {
		if ( null === $discount ) {
			unset( $GLOBALS['__fbt_meta'][ self::MAIN_ID ]['storedash_fbt_discount'] );
		} else {
			$GLOBALS['__fbt_meta'][ self::MAIN_ID ]['storedash_fbt_discount'] = $discount;
		}

		$this->assertSame( $this->add_data( self::COMPANION_ID ), $this->tag( self::COMPANION_ID ) );
	}

	public function no_discount_meta(): array {
		return array(
			'no discount meta' => array( null ),
			'zero'             => array( '0' ),
			'negative'         => array( '-5' ),
			'above 100'        => array( '150' ),
		);
	}

	public function test_unknown_product_is_left_alone(): void {
		$this->assertSame( $this->add_data( 123456 ), $this->tag( 123456 ) );
	}

	public function test_product_outside_the_bundle_is_a_normal_add(): void {
		$this->assertSame( $this->add_data( self::STRANGER_ID ), $this->tag( self::STRANGER_ID ) );
	}

	public function test_variation_of_a_product_outside_the_bundle_is_a_normal_add(): void {
		$GLOBALS['__fbt_products'][951] = new FBT_Test_Variation( 951, self::STRANGER_ID );

		$this->assertSame( $this->add_data( 951 ), $this->tag( 951 ) );
	}

	public function test_no_cart_gives_a_normal_add(): void {
		$GLOBALS['__fbt_wc']->cart = null;

		$this->assertSame( $this->add_data( self::COMPANION_ID ), $this->tag( self::COMPANION_ID ) );
	}

	public function test_main_product_not_in_the_cart_gives_a_normal_add(): void {
		$this->cart->cart_contents = array();

		$this->assertSame( $this->add_data( self::COMPANION_ID ), $this->tag( self::COMPANION_ID ) );
	}

	public function test_main_product_in_the_cart_only_as_someone_elses_companion_does_not_count(): void {
		// The named parent is itself a discounted companion of another bundle:
		// it cannot hand a discount on to its own companions.
		$this->cart->cart_contents = array(
			'companion_line' => array(
				'product_id'               => self::MAIN_ID,
				'variation_id'             => 0,
				'quantity'                 => 1,
				'storedash_fbt_parent_id'  => 42,
				'storedash_fbt_parent_key' => 'other_main',
				'storedash_fbt_price_item' => '90',
			),
		);

		$this->assertSame( $this->add_data( self::COMPANION_ID ), $this->tag( self::COMPANION_ID ) );
	}

	public function test_main_products_own_line_wins_over_its_companion_line(): void {
		$this->cart->cart_contents = array(
			'companion_line' => array(
				'product_id'              => self::MAIN_ID,
				'variation_id'            => 0,
				'storedash_fbt_parent_id' => 42,
			),
			self::MAIN_KEY   => array(
				'product_id'   => self::MAIN_ID,
				'variation_id' => 0,
			),
		);

		$data = $this->tag( self::COMPANION_ID );

		$this->assertSame( self::MAIN_KEY, $data['cart_item_data']['storedash_fbt_parent_key'] );
	}

	public function test_anything_that_is_not_a_store_api_request_is_passed_through(): void {
		$add = $this->add_data( self::COMPANION_ID );

		$this->assertSame( $add, $this->handler->store_api_cart_item_data( $add, array( FBT_Cart::STORE_API_PARAM => self::MAIN_ID ) ) );
		$this->assertSame( $add, $this->handler->store_api_cart_item_data( $add, null ) );
		$this->assertSame(
			'not an array',
			$this->handler->store_api_cart_item_data( 'not an array', new FBT_Test_Store_Api_Request( array( FBT_Cart::STORE_API_PARAM => self::MAIN_ID ) ) )
		);
	}

	public function test_tagged_line_is_charged_the_bundle_price(): void {
		$GLOBALS['__fbt_products'][ self::COMPANION_ID ]->price = '200';

		$data = $this->tag( self::COMPANION_ID );
		$line = array_merge(
			array(
				'product_id'   => self::COMPANION_ID,
				'variation_id' => 0,
			),
			$data['cart_item_data']
		);

		$this->assertSame( 180.0, FBT_Cart::fbt_unit_price( $line ) );
	}

	// --- link_companion_to_parent() (woocommerce_add_to_cart) ---------------.

	public function test_companion_line_is_recorded_on_its_main_line(): void {
		$item_data = array( 'storedash_fbt_parent_key' => self::MAIN_KEY );

		$this->handler->link_companion_to_parent( 'comp_a', self::COMPANION_ID, 1, 0, array(), $item_data );
		$this->handler->link_companion_to_parent( 'comp_b', self::VARIABLE_COMP_ID, 1, self::VARIATION_COMP_ID, array(), $item_data );

		$this->assertSame( array( 'comp_a', 'comp_b' ), $this->cart->cart_contents[ self::MAIN_KEY ]['storedash_fbt_keys'] );
	}

	public function test_adding_the_same_companion_again_does_not_record_it_twice(): void {
		$item_data = array( 'storedash_fbt_parent_key' => self::MAIN_KEY );

		$this->handler->link_companion_to_parent( 'comp_a', self::COMPANION_ID, 1, 0, array(), $item_data );
		$this->handler->link_companion_to_parent( 'comp_a', self::COMPANION_ID, 1, 0, array(), $item_data );

		$this->assertSame( array( 'comp_a' ), $this->cart->cart_contents[ self::MAIN_KEY ]['storedash_fbt_keys'] );
	}

	public function test_line_without_fbt_meta_is_not_linked(): void {
		$before = $this->cart->cart_contents;

		$this->handler->link_companion_to_parent( 'plain', self::STRANGER_ID, 1, 0, array(), array() );
		$this->handler->link_companion_to_parent( 'plain', self::STRANGER_ID, 1, 0, array(), null );

		$this->assertSame( $before, $this->cart->cart_contents );
	}

	public function test_companion_whose_main_line_is_gone_is_not_linked(): void {
		$before = $this->cart->cart_contents;

		$this->handler->link_companion_to_parent( 'comp_a', self::COMPANION_ID, 1, 0, array(), array( 'storedash_fbt_parent_key' => 'gone' ) );

		$this->assertSame( $before, $this->cart->cart_contents );
	}
}
