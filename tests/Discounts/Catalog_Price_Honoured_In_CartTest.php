<?php
/**
 * A struck-through catalog price must be honoured in the cart.
 *
 * The `disable_lower_priority` suppression ceiling used to read the shopper's
 * live cart whenever a cart object existed — and WooCommerce creates one on
 * every frontend request, product pages included. A flagged rule whose cart
 * gate (cart total / quantity / coupon) was unmet while browsing dropped its
 * ceiling, so the catalog showed a lower-priority rule's price; once the item
 * was in the cart the flagged rule qualified, suppressed that rule, and the
 * shopper was charged MORE than the price they had been shown.
 *
 * Cart gates are now judged only in cart context. On display surfaces the
 * ceiling is structural, so the catalog can only ever show a price the cart
 * will match or beat.
 *
 * @package StoreDash\Tests\Discounts
 */

namespace StoreDash\Tests\Discounts;

use PHPUnit\Framework\TestCase;
use StoreDash\Discounts\Engine\Discount_Priority_Resolver;
use StoreDash\Discounts\Engine\Discount_Resolver;
use WC_Product;

/** Matcher double: every rule structurally matches. */
final class Catalog_Cart_Fake_Matcher {
	public function discount_applies_to_product( $discount, $product ) {
		return true;
	}
}

/** DB-handler double returning a fixed active-discount list. */
final class Catalog_Cart_Fake_DB {
	/** @var array */
	public $discounts = array();

	public function get_active_discounts( $rule_type = null ) {
		return $this->discounts;
	}
}

/**
 * @covers \StoreDash\Discounts\Engine\Discount_Priority_Resolver
 * @covers \StoreDash\Discounts\Engine\Discount_Resolver
 */
class Catalog_Price_Honoured_In_CartTest extends TestCase {

	const PRICE = 12000;

	protected function tearDown(): void {
		$GLOBALS['__test_wc_cart'] = null;
		parent::tearDown();
	}

	private function rule( array $overrides ) {
		return (object) array_merge(
			array(
				'rule_type'              => 'store_wide',
				'discount_type'          => 'percentage',
				'amount'                 => '0',
				'priority'               => 10,
				'rule_config'            => null,
				'target_ids'             => '',
				'exclude_ids'            => '',
				'conditions'             => '{}',
				'disable_on_sale'        => '0',
				'disable_lower_priority' => '0',
				'disable_with_coupons'   => '0',
				'apply_to_sale_price'    => '0',
			),
			$overrides
		);
	}

	/** Category rule: 20% off, priority 10. */
	private function category_rule() {
		return $this->rule(
			array(
				'id'        => 2,
				'rule_type' => 'category',
				'amount'    => '20.00',
			)
		);
	}

	/** Flagged store-wide rule: 5% off, priority 1, needs a 10000 cart. */
	private function flagged_cart_total_rule() {
		return $this->rule(
			array(
				'id'                     => 1,
				'amount'                 => '5.00',
				'priority'               => 1,
				'disable_lower_priority' => '1',
				'conditions'             => '{"min_cart_total":10000}',
			)
		);
	}

	/** Flagged quantity rule: 5% from one unit, priority 1, not with coupons. */
	private function flagged_no_coupon_rule() {
		return $this->rule(
			array(
				'id'                     => 1,
				'rule_type'              => 'quantity',
				'priority'               => 1,
				'disable_lower_priority' => '1',
				'disable_with_coupons'   => '1',
				'rule_config'            => '{"tiers":[{"min_quantity":1,"discount":5}]}',
			)
		);
	}

	private function resolver( array $rules ) {
		$db            = new Catalog_Cart_Fake_DB();
		$db->discounts = $rules;
		return new Discount_Resolver( new Catalog_Cart_Fake_Matcher(), $db );
	}

	private function priority_resolver( array $rules ) {
		$db            = new Catalog_Cart_Fake_DB();
		$db->discounts = $rules;
		return new Discount_Priority_Resolver( new Catalog_Cart_Fake_Matcher(), $db );
	}

	private function product( $id = 101 ) {
		$product                = new WC_Product( $id );
		$product->regular_price = (string) self::PRICE;
		$product->price         = (string) self::PRICE;
		return $product;
	}

	/**
	 * The cart WooCommerce has on a product page: present, nothing in it.
	 *
	 * @param array $coupons Applied coupon codes.
	 */
	private function browsing_cart( array $coupons = array() ) {
		$cart                      = new \Fake_WC_Cart();
		$cart->applied_coupons     = $coupons;
		$GLOBALS['__test_wc_cart'] = $cart;
	}

	/**
	 * The cart after add-to-cart: one line of the product.
	 *
	 * @param array $coupons Applied coupon codes.
	 */
	private function cart_with_the_product( array $coupons = array() ) {
		$cart                        = new \Fake_WC_Cart();
		$cart->cart_contents['line'] = array(
			'data'     => $this->product(),
			'quantity' => 1,
		);
		$cart->count                 = 1;
		$cart->applied_coupons       = $coupons;
		$GLOBALS['__test_wc_cart']   = $cart;
	}

	private function catalog_price( array $rules ) {
		$shown = $this->resolver( $rules )->resolve( $this->product(), 1, 'display' );
		return null === $shown ? (float) self::PRICE : (float) $shown->unit_price;
	}

	private function cart_price( array $rules ) {
		$charged = $this->resolver( $rules )->resolve( $this->product(), 1, 'cart', 'line' );
		return null === $charged ? (float) self::PRICE : (float) $charged->unit_price;
	}

	public function test_cart_never_charges_more_than_the_catalog_showed_when_a_cart_total_gate_flips() {
		$rules = array( $this->flagged_cart_total_rule(), $this->category_rule() );

		$this->browsing_cart();
		$shown = $this->catalog_price( $rules );

		// Adding the 12000 product is what takes the cart over the 10000 gate.
		$this->cart_with_the_product();
		$charged = $this->cart_price( $rules );

		$this->assertSame( 11400.0, $charged, 'Cart charge must be what it has always been' );
		$this->assertLessThanOrEqual( $shown, $charged, "Catalog shows {$shown} but cart charges {$charged}" );
	}

	public function test_cart_never_charges_more_than_the_catalog_showed_when_a_coupon_is_removed() {
		$rules = array( $this->flagged_no_coupon_rule(), $this->category_rule() );

		// Browsing with a coupon applied, then removing it before checkout.
		$this->browsing_cart( array( 'WELCOME' ) );
		$shown = $this->catalog_price( $rules );

		$this->cart_with_the_product();
		$charged = $this->cart_price( $rules );

		$this->assertSame( 11400.0, $charged, 'Cart charge must be what it has always been' );
		$this->assertLessThanOrEqual( $shown, $charged, "Catalog shows {$shown} but cart charges {$charged}" );
	}

	public function test_display_ceiling_ignores_the_live_cart() {
		// Unmet cart-total gate.
		$this->browsing_cart();
		$this->assertSame(
			1,
			$this->priority_resolver( array( $this->flagged_cart_total_rule() ) )->get_priority_ceiling( $this->product(), 'display' )
		);

		// Coupon gate.
		$this->browsing_cart( array( 'WELCOME' ) );
		$this->assertSame(
			1,
			$this->priority_resolver( array( $this->flagged_no_coupon_rule() ) )->get_priority_ceiling( $this->product(), 'display' )
		);

		// Display is the default for callers that pass no context (PDP tier
		// table, Store API quantity offer).
		$this->browsing_cart();
		$this->assertSame(
			1,
			$this->priority_resolver( array( $this->flagged_cart_total_rule() ) )->get_priority_ceiling( $this->product() )
		);
	}

	public function test_cart_ceiling_still_follows_the_cart_gates() {
		// Gate unmet in the cart → no ceiling (the lower-priority rule may win).
		$this->browsing_cart();
		$this->assertSame(
			PHP_INT_MAX,
			$this->priority_resolver( array( $this->flagged_cart_total_rule() ) )->get_priority_ceiling( $this->product(), 'cart' )
		);

		$this->cart_with_the_product( array( 'WELCOME' ) );
		$this->assertSame(
			PHP_INT_MAX,
			$this->priority_resolver( array( $this->flagged_no_coupon_rule() ) )->get_priority_ceiling( $this->product(), 'cart' )
		);

		// Gate met → ceiling.
		$this->cart_with_the_product();
		$this->assertSame(
			1,
			$this->priority_resolver( array( $this->flagged_cart_total_rule() ) )->get_priority_ceiling( $this->product(), 'cart' )
		);
	}

	public function test_ceiling_for_one_context_is_not_replayed_for_the_other() {
		$this->browsing_cart();
		$priority = $this->priority_resolver( array( $this->flagged_cart_total_rule() ) );

		$this->assertSame( 1, $priority->get_priority_ceiling( $this->product(), 'display' ) );
		$this->assertSame( PHP_INT_MAX, $priority->get_priority_ceiling( $this->product(), 'cart' ) );
		$this->assertSame( 1, $priority->get_priority_ceiling( $this->product(), 'display' ) );
	}

	public function test_cart_charge_is_unchanged_while_the_flagged_gate_is_unmet() {
		// A 4000 product alone: under the 10000 gate, so the flagged rule drops
		// out in the cart and the category rule's 20% applies — as before.
		$cheap                = new WC_Product( 202 );
		$cheap->regular_price = '4000';
		$cheap->price         = '4000';

		$cart                        = new \Fake_WC_Cart();
		$cart->cart_contents['line'] = array(
			'data'     => $cheap,
			'quantity' => 1,
		);
		$GLOBALS['__test_wc_cart']   = $cart;

		$charged = $this->resolver( array( $this->flagged_cart_total_rule(), $this->category_rule() ) )->resolve( $cheap, 1, 'cart', 'line' );

		$this->assertNotNull( $charged );
		$this->assertSame( 3200.0, $charged->unit_price );
		$this->assertSame( 2, (int) $charged->discount->id );
	}

	public function test_cheapest_bogo_pool_still_uses_the_cart_ceiling() {
		// Flagged rule's cart gate is unmet (4000 + 4000 < 10000), so in the
		// cart it imposes no ceiling and the priority-10 "2 for 1" still pools.
		$first                = new WC_Product( 301 );
		$first->regular_price = '4000';
		$first->price         = '4000';

		$cart                        = new \Fake_WC_Cart();
		$cart->cart_contents['line'] = array(
			'data'     => $first,
			'quantity' => 2,
		);
		$GLOBALS['__test_wc_cart']   = $cart;

		$bogo = $this->rule(
			array(
				'id'          => 3,
				'rule_type'   => 'bogo',
				'rule_config' => '{"mode":"cheapest","buy_quantity":1,"get_quantity":1,"discount":100}',
			)
		);

		$charged = $this->resolver( array( $this->flagged_cart_total_rule(), $bogo ) )->resolve( $first, 2, 'cart', 'line' );

		$this->assertNotNull( $charged );
		$this->assertSame( 'bogo_cheapest', $charged->kind );
		$this->assertSame( 2000.0, $charged->unit_price );
	}
}
