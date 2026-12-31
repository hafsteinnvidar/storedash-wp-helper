<?php
/**
 * Gift_Discount_Rule tests — the cart side of "free gift with purchase":
 * the gift goes in when the cart qualifies and the gift is in stock, and
 * comes out the moment either stops being true.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Discounts\Engine\Discount_Matcher;
use StoreDash\Discounts\Engine\Gift_Discount_Rule;

require_once dirname( __DIR__, 2 ) . '/inc/Discounts/Engine/Trait_Sale_Check.php';
require_once dirname( __DIR__, 2 ) . '/inc/Discounts/Engine/Discount_Matcher.php';
require_once dirname( __DIR__, 2 ) . '/inc/Discounts/Engine/Gift_Promotion.php';
require_once dirname( __DIR__, 2 ) . '/inc/Discounts/Engine/Gift_Discount_Rule.php';

if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
		return true;
	}
}
if ( ! function_exists( 'remove_filter' ) ) {
	function remove_filter( $hook, $callback, $priority = 10 ) {
		return true;
	}
}

/** Product with the stock / status surface the gift engine reads. */
class Gift_Test_Product extends WC_Product {

	/** @var string */
	public $name = 'Tote bag';
	/** @var string */
	public $status = 'publish';
	/** @var string */
	public $stock_status = 'instock';
	/** @var bool */
	public $manage_stock = false;
	/** @var int|null */
	public $stock_quantity = null;

	public function exists() {
		return true;
	}

	public function get_name() {
		return $this->name;
	}

	public function get_status() {
		return $this->status;
	}

	public function get_stock_status() {
		return $this->stock_status;
	}

	public function managing_stock() {
		return $this->manage_stock;
	}

	public function get_stock_quantity() {
		return $this->stock_quantity;
	}

	public function get_image_id() {
		return 0;
	}
}

/** Real scope rules, no DB. */
class Gift_Test_Matcher extends Discount_Matcher {

	public function __construct() {} // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedFunction
}

/** Serves a fixed set of gift rules. */
class Gift_Test_DB_Handler {

	/** @var array */
	public $rules = array();

	public function get_active_discounts( $rule_type = null ) {
		return 'gift' === $rule_type ? $this->rules : array();
	}
}

/** Fake cart with is_empty(). */
class Gift_Test_Cart extends Fake_WC_Cart {

	public function is_empty() {
		return empty( $this->cart_contents );
	}
}

/**
 * @covers \StoreDash\Discounts\Engine\Gift_Discount_Rule
 */
class Gift_Discount_RuleTest extends TestCase {

	const GIFT_ID = 900;

	/** @var Gift_Test_DB_Handler */
	private $db;
	/** @var Gift_Discount_Rule */
	private $engine;
	/** @var Gift_Test_Cart */
	private $cart;
	/** @var Gift_Test_Product */
	private $gift;

	protected function setUp(): void {
		parent::setUp();
		$this->db     = new Gift_Test_DB_Handler();
		$this->engine = new Gift_Discount_Rule( $this->db, new Gift_Test_Matcher() );
		$this->cart   = new Gift_Test_Cart();

		$this->gift                                       = new Gift_Test_Product( self::GIFT_ID );
		$GLOBALS['__test_products']                       = array( self::GIFT_ID => $this->gift );
		$GLOBALS['__test_product_terms']                  = array();
	}

	protected function tearDown(): void {
		$GLOBALS['__test_products'] = array();
		parent::tearDown();
	}

	private function rule( array $config, array $row = array() ) {
		$this->db->rules[] = (object) array_merge(
			array(
				'id'                   => 7,
				'rule_type'            => 'gift',
				'target_ids'           => '',
				'exclude_ids'          => '',
				'disable_on_sale'      => 0,
				'disable_with_coupons' => 0,
				'rule_config'          => json_encode( array_merge( array( 'gift_product_id' => self::GIFT_ID ), $config ) ),
			),
			$row
		);
	}

	private function line( $key, $product_id, $qty, $price = '1000', array $extra = array() ) {
		$product                           = new Gift_Test_Product( $product_id );
		$product->price                    = $price;
		$product->regular_price            = $price;
		$this->cart->cart_contents[ $key ] = array_merge(
			array(
				'product_id'   => $product_id,
				'variation_id' => 0,
				'quantity'     => $qty,
				'data'         => $product,
			),
			$extra
		);
		return $product;
	}

	private function gift_line( $key, $rule_id = 7, $qty = 1 ) {
		return $this->line(
			$key,
			self::GIFT_ID,
			$qty,
			'0',
			array(
				'storedash_is_free_item'     => true,
				'storedash_discount_percent' => 100,
				'storedash_gift_rule_id'     => $rule_id,
			)
		);
	}

	public function test_adds_gift_when_cart_reaches_quantity() {
		$this->rule( array( 'threshold' => 2, 'gift_quantity' => 1, 'cart_label' => 'Gjöf' ) );
		$this->line( 'a', 1, 2 );

		$this->engine->sync_gifts( $this->cart );

		$this->assertCount( 1, $this->cart->added );
		$added = $this->cart->added[0];
		$this->assertSame( self::GIFT_ID, $added['product_id'] );
		$this->assertSame( 1, $added['qty'] );
		$this->assertTrue( $added['data']['storedash_is_free_item'] );
		$this->assertSame( 100, $added['data']['storedash_discount_percent'] );
		$this->assertSame( 7, $added['data']['storedash_gift_rule_id'] );
		$this->assertSame( 'Gjöf', $added['data']['storedash_gift_label'] );
	}

	public function test_no_gift_below_threshold_and_existing_one_leaves() {
		$this->rule( array( 'threshold' => 3 ) );
		$this->line( 'a', 1, 2 );
		$this->gift_line( 'g' );

		$this->engine->sync_gifts( $this->cart );

		$this->assertSame( array(), $this->cart->added );
		$this->assertSame( array( 'g' ), $this->cart->removed );
	}

	public function test_sold_out_gift_turns_promotion_off() {
		$this->rule( array( 'threshold' => 1 ) );
		$this->line( 'a', 1, 5 );
		$this->gift_line( 'g' );
		$this->gift->stock_status = 'outofstock';

		$this->engine->sync_gifts( $this->cart );

		$this->assertSame( array(), $this->cart->added );
		$this->assertSame( array( 'g' ), $this->cart->removed );
		$this->assertSame( array(), $this->engine->cart_offers( $this->cart ) );
	}

	public function test_backorder_counts_as_sold_out() {
		$this->rule( array( 'threshold' => 1 ) );
		$this->line( 'a', 1, 1 );
		$this->gift->stock_status = 'onbackorder';

		$this->engine->sync_gifts( $this->cart );

		$this->assertSame( array(), $this->cart->added );
	}

	public function test_managed_stock_must_cover_paid_units_of_the_gift_too() {
		$this->rule( array( 'threshold' => 1 ) );
		$this->gift->manage_stock   = true;
		$this->gift->stock_quantity = 1;
		// Shopper is buying the last tote bag; no stock left to give one away.
		$this->line( 'a', self::GIFT_ID, 1 );

		$this->engine->sync_gifts( $this->cart );
		$this->assertSame( array(), $this->cart->added );

		$this->gift->stock_quantity = 2;
		$this->engine->sync_gifts( $this->cart );
		$this->assertCount( 1, $this->cart->added );
	}

	public function test_spend_trigger_uses_current_line_price() {
		$this->rule( array( 'trigger' => 'spend', 'threshold' => 5000 ) );
		$this->line( 'a', 1, 2, '2000' );

		$this->engine->sync_gifts( $this->cart );
		$this->assertSame( array(), $this->cart->added );

		$this->cart->cart_contents['a']['quantity'] = 3;
		$this->engine->sync_gifts( $this->cart );
		$this->assertCount( 1, $this->cart->added );
	}

	public function test_only_products_in_scope_count() {
		$this->rule( array( 'threshold' => 2 ), array( 'target_ids' => '1' ) );
		$this->line( 'a', 1, 1 );
		$this->line( 'b', 2, 5 );

		$this->engine->sync_gifts( $this->cart );
		$this->assertSame( array(), $this->cart->added );

		$this->cart->cart_contents['a']['quantity'] = 2;
		$this->engine->sync_gifts( $this->cart );
		$this->assertCount( 1, $this->cart->added );
	}

	public function test_free_lines_never_count_toward_the_rule() {
		$this->rule( array( 'threshold' => 2 ) );
		$this->line( 'a', 1, 1 );
		$this->line( 'free', 1, 3, '0', array( 'storedash_is_free_item' => true ) );

		$this->engine->sync_gifts( $this->cart );

		$this->assertSame( array(), $this->cart->added );
	}

	public function test_coupon_gate() {
		$this->rule( array( 'threshold' => 1 ), array( 'disable_with_coupons' => 1 ) );
		$this->line( 'a', 1, 1 );
		$this->cart->applied_coupons = array( 'SALE' );

		$this->engine->sync_gifts( $this->cart );

		$this->assertSame( array(), $this->cart->added );
	}

	public function test_keeps_one_gift_line_fixes_quantity_and_price() {
		$this->rule( array( 'threshold' => 1, 'gift_quantity' => 2 ) );
		$this->line( 'a', 1, 1 );
		$kept           = $this->gift_line( 'g1', 7, 5 );
		$kept->price    = '1500';
		$this->gift_line( 'g2' );

		$this->engine->sync_gifts( $this->cart );

		$this->assertSame( array(), $this->cart->added );
		$this->assertSame( array( 'g2' ), $this->cart->removed );
		$this->assertSame( 2, $this->cart->cart_contents['g1']['quantity'] );
		$this->assertSame( '0', $kept->get_price() );
	}

	public function test_variable_gift_is_never_given() {
		$this->rule( array( 'threshold' => 1 ) );
		$this->line( 'a', 1, 1 );
		$this->gift->type = 'variable';

		$this->engine->sync_gifts( $this->cart );

		$this->assertSame( array(), $this->cart->added );
	}

	public function test_cart_offer_shows_progress_with_remaining() {
		$this->rule(
			array(
				'threshold'        => 3,
				'progress_message' => 'Bættu við {remaining} í viðbót og fáðu {gift} frítt',
			)
		);
		$this->line( 'a', 1, 1 );

		$offers = $this->engine->cart_offers( $this->cart );

		$this->assertCount( 1, $offers );
		$this->assertSame( 'progress', $offers[0]['status'] );
		$this->assertSame( 'Bættu við 2 í viðbót og fáðu Tote bag frítt', $offers[0]['message'] );
		$this->assertSame( 2.0, $offers[0]['remaining'] );
	}

	public function test_cart_offer_hides_progress_when_switched_off() {
		$this->rule( array( 'threshold' => 3, 'show_progress' => false ) );
		$this->line( 'a', 1, 1 );

		$this->assertSame( array(), $this->engine->cart_offers( $this->cart ) );
	}

	public function test_cart_offer_unlocked_message() {
		$this->rule( array( 'threshold' => 1, 'unlocked_message' => '{gift} er komin í körfuna 🎁' ) );
		$this->line( 'a', 1, 1 );

		$offers = $this->engine->cart_offers( $this->cart );

		$this->assertSame( 'unlocked', $offers[0]['status'] );
		$this->assertSame( 'Tote bag er komin í körfuna 🎁', $offers[0]['message'] );
	}

	public function test_product_offer_needs_box_on_scope_and_stock() {
		$this->rule(
			array(
				'threshold'       => 2,
				'notice_enabled'  => true,
				'notice_text'     => 'Keyptu {threshold} og fáðu {gift} með',
				'notice_position' => 'after_price',
			),
			array( 'target_ids' => '1' )
		);
		$in_scope  = new Gift_Test_Product( 1 );
		$out_scope = new Gift_Test_Product( 2 );

		$offer = $this->engine->product_offer( $in_scope );
		$this->assertSame( 'Keyptu 2 og fáðu Tote bag með', $offer['text'] );
		$this->assertSame( 'after_price', $offer['position'] );

		$this->assertNull( $this->engine->product_offer( $out_scope ) );

		$this->gift->stock_status = 'outofstock';
		$this->assertNull( $this->engine->product_offer( $in_scope ) );
	}

	public function test_product_offer_off_when_box_disabled() {
		$this->rule(
			array(
				'notice_enabled' => false,
				'notice_text'    => 'Hidden',
			)
		);

		$this->assertNull( $this->engine->product_offer( new Gift_Test_Product( 1 ) ) );
	}

	public function test_order_line_hook_needs_only_the_item(): void {
		$method = new \ReflectionMethod( Gift_Discount_Rule::class, 'tag_order_line' );
		$this->assertSame( 1, $method->getNumberOfRequiredParameters() );
	}
}
