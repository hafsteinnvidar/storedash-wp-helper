<?php
/**
 * The cart gate exists twice and both copies must give the same answer.
 *
 * Discount_Resolver::is_eligible() (cart branch) decides whether a rule may
 * apply to a cart line. Discount_Priority_Resolver::eligible_at_cart_calc()
 * decides whether a `disable_lower_priority` rule may suppress the rules below
 * it. Each class carries its own cart_conditions_met() / cart_base_subtotal() /
 * cart_paid_quantity(). If one copy is changed and the other is not, a flagged
 * rule the cart refuses can still suppress the rule that should have won (the
 * shopper pays full price), or the other way round.
 *
 * These tests run both copies over the same rules and carts and fail the moment
 * they disagree. They pin today's behaviour; no production code depends on them.
 *
 * @package StoreDash\Tests\Discounts
 */

namespace StoreDash\Tests\Discounts;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use StoreDash\Discounts\Engine\Discount_Priority_Resolver;
use StoreDash\Discounts\Engine\Discount_Resolver;
use StoreDash_Helpers;
use WC_Product;

/**
 * @covers \StoreDash\Discounts\Engine\Discount_Resolver
 * @covers \StoreDash\Discounts\Engine\Discount_Priority_Resolver
 */
class Cart_Condition_Gate_ParityTest extends TestCase {

	/** @var Discount_Resolver */
	private $resolver;

	/** @var Discount_Priority_Resolver */
	private $priority;

	protected function setUp(): void {
		parent::setUp();
		StoreDash_Helpers::$logs = array();

		$resolver_ref   = new ReflectionClass( Discount_Resolver::class );
		$this->resolver = $resolver_ref->newInstanceWithoutConstructor();

		// is_eligible() asks the matcher first; every rule here matches.
		$matcher = $resolver_ref->getProperty( 'matcher' );
		if ( PHP_VERSION_ID < 80100 ) {
			$matcher->setAccessible( true );
		}
		$matcher->setValue(
			$this->resolver,
			new class() {
				public function discount_applies_to_product( $discount, $product ) {
					return true;
				}
			}
		);

		$this->priority = ( new ReflectionClass( Discount_Priority_Resolver::class ) )->newInstanceWithoutConstructor();
	}

	protected function tearDown(): void {
		$GLOBALS['__test_wc_cart'] = null;
		parent::tearDown();
	}

	/**
	 * Call a protected method.
	 *
	 * @param object $target Object.
	 * @param string $method Method name.
	 * @param array  $args   Arguments.
	 * @return mixed
	 */
	private function call( $target, $method, array $args ) {
		$ref = ( new ReflectionClass( $target ) )->getMethod( $method );
		if ( PHP_VERSION_ID < 80100 ) {
			$ref->setAccessible( true );
		}
		return $ref->invokeArgs( $target, $args );
	}

	/**
	 * A cart line.
	 *
	 * @param string $regular  Regular price.
	 * @param string $sale     Sale price ('' = none).
	 * @param int    $quantity Quantity.
	 * @param array  $extra    Extra line keys / 'sale_to' DateTime / 'price'.
	 * @return array
	 */
	private function line( $regular, $sale, $quantity, array $extra = array() ) {
		$product                = new WC_Product( 1 );
		$product->regular_price = $regular;
		$product->sale_price    = $sale;
		$product->price         = isset( $extra['price'] ) ? $extra['price'] : ( '' !== $sale ? $sale : $regular );
		if ( isset( $extra['sale_to'] ) ) {
			$product->date_on_sale_to = $extra['sale_to'];
		}
		unset( $extra['price'], $extra['sale_to'] );

		return array_merge(
			array(
				'quantity' => $quantity,
				'data'     => $product,
			),
			$extra
		);
	}

	/**
	 * Carts by label.
	 *
	 * @return array[]
	 */
	private function carts() {
		return array(
			'empty cart'                => array(),
			'one regular line'          => array( 'a' => $this->line( '100', '', 1 ) ),
			'two units'                 => array( 'a' => $this->line( '100', '', 2 ) ),
			'live sale line'            => array( 'a' => $this->line( '100', '60', 2 ) ),
			'ended sale line'           => array( 'a' => $this->line( '100', '60', 2, array( 'sale_to' => new \DateTime( '-1 day' ) ) ) ),
			'paid + BOGO free line'     => array(
				'a' => $this->line( '100', '', 2 ),
				'f' => $this->line( '100', '', 2, array( 'storedash_is_free_item' => true ) ),
			),
			'line without product data' => array(
				'a' => $this->line( '100', '', 1 ),
				'b' => array( 'quantity' => 3 ),
			),
			'no stored regular price'   => array( 'a' => $this->line( '', '', 3, array( 'price' => '40' ) ) ),
			'mixed basket'              => array(
				'a' => $this->line( '100', '', 1 ),
				'b' => $this->line( '250.50', '199.99', 3 ),
				'c' => $this->line( '10', '', 7 ),
			),
		);
	}

	/**
	 * `conditions` column values by label.
	 *
	 * @return array
	 */
	private function conditions() {
		$values = array(
			'null'               => null,
			'empty string'       => '',
			'whitespace'         => '   ',
			'empty object'       => '{}',
			'empty list'         => '[]',
			'corrupt text'       => 'not json',
			'truncated json'     => '{"min_cart_total":',
			'json string'        => '"100"',
			'json number'        => '100',
			'zero thresholds'    => '{"min_cart_total":0,"max_cart_total":"0","min_quantity":0,"max_quantity":""}',
			'min total + min qty' => '{"min_cart_total":150,"min_quantity":2}',
			'max total + max qty' => '{"max_cart_total":400,"max_quantity":3}',
			'string thresholds'  => '{"min_cart_total":"120.5","max_quantity":"4"}',
		);

		foreach ( array( 1, 40, 99.99, 100, 120, 200, 400, 1000 ) as $total ) {
			$values[ "min_cart_total {$total}" ] = json_encode( array( 'min_cart_total' => $total ) );
			$values[ "max_cart_total {$total}" ] = json_encode( array( 'max_cart_total' => $total ) );
		}
		foreach ( array( 1, 2, 3, 4, 11, 12 ) as $quantity ) {
			$values[ "min_quantity {$quantity}" ] = json_encode( array( 'min_quantity' => $quantity ) );
			$values[ "max_quantity {$quantity}" ] = json_encode( array( 'max_quantity' => $quantity ) );
		}

		return $values;
	}

	private function set_cart( array $contents, array $coupons = array() ) {
		$cart                      = new \Fake_WC_Cart();
		$cart->cart_contents       = $contents;
		$cart->applied_coupons     = $coupons;
		$GLOBALS['__test_wc_cart'] = $cart;

		return $cart;
	}

	public function test_both_copies_agree_on_the_cart_subtotal_and_paid_quantity() {
		foreach ( $this->carts() as $label => $contents ) {
			$cart = $this->set_cart( $contents );

			$this->assertSame(
				$this->call( $this->resolver, 'cart_base_subtotal', array( $cart ) ),
				$this->call( $this->priority, 'cart_base_subtotal', array( $cart ) ),
				"cart_base_subtotal: {$label}"
			);
			$this->assertSame(
				$this->call( $this->resolver, 'cart_paid_quantity', array( $cart ) ),
				$this->call( $this->priority, 'cart_paid_quantity', array( $cart ) ),
				"cart_paid_quantity: {$label}"
			);
		}
	}

	public function test_both_copies_agree_on_every_condition_for_every_cart() {
		$compared = 0;

		foreach ( $this->carts() as $cart_label => $contents ) {
			$this->set_cart( $contents );

			foreach ( $this->conditions() as $condition_label => $conditions ) {
				$discount = (object) array(
					'id'         => 9,
					'conditions' => $conditions,
				);

				$this->assertSame(
					$this->call( $this->resolver, 'cart_conditions_met', array( $discount ) ),
					$this->call( $this->priority, 'cart_conditions_met', array( $discount ) ),
					"cart_conditions_met: {$cart_label} / {$condition_label}"
				);
				++$compared;
			}
		}

		$this->assertGreaterThan( 300, $compared );
	}

	public function test_both_gates_agree_including_the_coupon_switch() {
		$product = new WC_Product( 1 );

		foreach ( $this->carts() as $cart_label => $contents ) {
			foreach ( array( array(), array( 'summer10' ) ) as $coupons ) {
				$this->set_cart( $contents, $coupons );

				foreach ( $this->conditions() as $condition_label => $conditions ) {
					foreach ( array( '0', '1' ) as $disable_with_coupons ) {
						$discount = (object) array(
							'id'                   => 9,
							'conditions'           => $conditions,
							'disable_with_coupons' => $disable_with_coupons,
						);

						$this->assertSame(
							$this->call( $this->resolver, 'is_eligible', array( $discount, $product, 'cart' ) ),
							$this->call( $this->priority, 'eligible_at_cart_calc', array( $discount ) ),
							"{$cart_label} / {$condition_label} / coupons=" . count( $coupons ) . " / disable_with_coupons={$disable_with_coupons}"
						);
					}
				}
			}
		}
	}

	public function test_a_rule_without_a_conditions_column_passes_both() {
		$this->set_cart( array( 'a' => $this->line( '100', '', 1 ) ) );
		$discount = (object) array( 'id' => 9 );

		$this->assertTrue( $this->call( $this->resolver, 'cart_conditions_met', array( $discount ) ) );
		$this->assertTrue( $this->call( $this->priority, 'cart_conditions_met', array( $discount ) ) );
	}

	/**
	 * Anchors, so "both agree" cannot be satisfied by both being wrong the same
	 * way on the basics.
	 */
	public function test_known_answers() {
		// 2 × 60 (live sale) = 120.
		$cart = $this->set_cart( array( 'a' => $this->line( '100', '60', 2 ) ) );
		$this->assertSame( 120.0, $this->call( $this->resolver, 'cart_base_subtotal', array( $cart ) ) );
		$this->assertSame( 120.0, $this->call( $this->priority, 'cart_base_subtotal', array( $cart ) ) );

		$below = (object) array(
			'id'         => 9,
			'conditions' => '{"min_cart_total":121}',
		);
		$met   = (object) array(
			'id'         => 9,
			'conditions' => '{"min_cart_total":120}',
		);
		foreach ( array( $this->resolver, $this->priority ) as $gate ) {
			$this->assertFalse( $this->call( $gate, 'cart_conditions_met', array( $below ) ) );
			$this->assertTrue( $this->call( $gate, 'cart_conditions_met', array( $met ) ) );
		}

		// Free lines do not count toward quantity gates: 2 paid + 2 free = 2.
		$cart = $this->set_cart(
			array(
				'a' => $this->line( '100', '', 2 ),
				'f' => $this->line( '100', '', 2, array( 'storedash_is_free_item' => true ) ),
			)
		);
		$this->assertSame( 2, $this->call( $this->resolver, 'cart_paid_quantity', array( $cart ) ) );
		$this->assertSame( 2, $this->call( $this->priority, 'cart_paid_quantity', array( $cart ) ) );

		// A corrupt conditions value fails closed in both, and both log it.
		StoreDash_Helpers::$logs = array();
		$corrupt                 = (object) array(
			'id'         => 9,
			'conditions' => 'not json',
		);
		$this->assertFalse( $this->call( $this->resolver, 'cart_conditions_met', array( $corrupt ) ) );
		$this->assertFalse( $this->call( $this->priority, 'cart_conditions_met', array( $corrupt ) ) );
		$this->assertCount( 2, StoreDash_Helpers::$logs );
		$this->assertSame( StoreDash_Helpers::$logs[0], StoreDash_Helpers::$logs[1] );
	}
}
