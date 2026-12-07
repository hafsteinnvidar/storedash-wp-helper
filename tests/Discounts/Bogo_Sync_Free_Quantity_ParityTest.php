<?php
/**
 * Bogo_Discount_Rule::sync_free_item_quantity() must count free units the way
 * Discount_Resolver::compute_bogo() does.
 *
 * The resolver is the authority (the orchestrator re-applies its answer on the
 * next calculate_totals). The sync handler repeats the "buy X get Y" division
 * for the moment between a quantity change and that recalculation — and it
 * read `buy_quantity` / `get_quantity` without the resolver's `max( 1, … )`
 * clamp. A stored rule with `buy_quantity: 0` (the plugin's REST layer does not
 * validate rule_config) made a quantity change in the cart divide by zero: a
 * fatal on PHP 8.
 *
 * @package StoreDash\Tests\Discounts
 */

namespace StoreDash\Tests\Discounts;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use StoreDash\Discounts\Engine\Bogo_Discount_Rule;
use StoreDash\Discounts\Engine\Discount_Resolver;

require_once __DIR__ . '/../../inc/Discounts/Engine/Bogo_Discount_Rule.php';

/**
 * @covers \StoreDash\Discounts\Engine\Bogo_Discount_Rule::sync_free_item_quantity
 */
class Bogo_Sync_Free_Quantity_ParityTest extends TestCase {

	/**
	 * Free units the resolver grants for a paid quantity under a rule config
	 * (0 = the rule does not win the line).
	 *
	 * @param array $config   rule_config.
	 * @param int   $quantity Paid line quantity.
	 * @return int
	 */
	private function resolver_free_quantity( array $config, $quantity ) {
		$ref      = new ReflectionClass( Discount_Resolver::class );
		$resolver = $ref->newInstanceWithoutConstructor();
		$method   = $ref->getMethod( 'compute_bogo' );
		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}

		$result = $method->invoke( $resolver, (object) array( 'rule_config' => json_encode( $config ) ), $quantity, 100.0 );

		return $result ? (int) $result->bogo['free_quantity'] : 0;
	}

	/**
	 * Free units left on the cart's free line after the sync handler ran
	 * (0 = the free line was removed).
	 *
	 * @param array $config   rule_config.
	 * @param int   $quantity New paid line quantity.
	 * @return int
	 */
	private function synced_free_quantity( array $config, $quantity ) {
		$ref  = new ReflectionClass( Bogo_Discount_Rule::class );
		$rule = $ref->newInstanceWithoutConstructor();

		// Seed the rule lookup so the handler never touches the database.
		$cache = $ref->getProperty( 'discount_cache' );
		if ( PHP_VERSION_ID < 80100 ) {
			$cache->setAccessible( true );
		}
		$cache->setValue( $rule, array( 7 => (object) array( 'rule_config' => json_encode( $config ) ) ) );

		$cart                = new \Fake_WC_Cart();
		$cart->cart_contents = array(
			'free' => array(
				'quantity'               => 99,
				'storedash_is_free_item' => true,
				'storedash_bogo_parent'  => 'parent',
				'storedash_bogo_rule_id' => 7,
			),
		);

		$rule->sync_free_item_quantity( 'parent', $quantity, 1, $cart );

		return isset( $cart->cart_contents['free'] ) ? (int) $cart->cart_contents['free']['quantity'] : 0;
	}

	/**
	 * Every sane "buy X get Y" pair, over a spread of quantities: the two
	 * copies of the math have always agreed here and must keep agreeing.
	 */
	public function test_valid_rules_give_the_resolvers_free_quantity_for_every_quantity() {
		foreach ( array( 1, 2, 3, 5 ) as $buy ) {
			foreach ( array( 1, 2, 3 ) as $get ) {
				$config = array(
					'buy_quantity' => $buy,
					'get_quantity' => $get,
					'discount'     => 100,
				);
				for ( $quantity = 0; $quantity <= 12; $quantity++ ) {
					$this->assertSame(
						$this->resolver_free_quantity( $config, $quantity ),
						$this->synced_free_quantity( $config, $quantity ),
						"buy {$buy} get {$get}, quantity {$quantity}"
					);
				}
			}
		}
	}

	public function test_rule_without_quantities_defaults_to_buy_one_get_one_like_the_resolver() {
		$this->assertSame( 3, $this->resolver_free_quantity( array(), 3 ) );
		$this->assertSame( 3, $this->synced_free_quantity( array(), 3 ) );
	}

	/**
	 * @return array[]
	 */
	public function out_of_range_configs() {
		return array(
			'buy_quantity 0'        => array(
				array(
					'buy_quantity' => 0,
					'get_quantity' => 1,
				),
			),
			'buy_quantity negative' => array(
				array(
					'buy_quantity' => -2,
					'get_quantity' => 1,
				),
			),
			'get_quantity 0'        => array(
				array(
					'buy_quantity' => 2,
					'get_quantity' => 0,
				),
			),
			'get_quantity negative' => array(
				array(
					'buy_quantity' => 2,
					'get_quantity' => -1,
				),
			),
			'non-numeric strings'   => array(
				array(
					'buy_quantity' => 'two',
					'get_quantity' => '',
				),
			),
		);
	}

	/**
	 * @dataProvider out_of_range_configs
	 *
	 * @param array $config rule_config with an out-of-range quantity.
	 */
	public function test_out_of_range_quantities_are_clamped_like_the_resolver( array $config ) {
		foreach ( array( 1, 2, 4, 7 ) as $quantity ) {
			$this->assertSame(
				$this->resolver_free_quantity( $config, $quantity ),
				$this->synced_free_quantity( $config, $quantity ),
				"quantity {$quantity}"
			);
		}
	}
}
