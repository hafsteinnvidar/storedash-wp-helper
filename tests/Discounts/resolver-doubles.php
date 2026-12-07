<?php
/**
 * Matcher + DB-handler doubles shared by the Discount_Resolver suites
 * (Discount_ResolverTest, Discount_Resolver_CheapestBogoTest).
 *
 * Kept in their own file so each suite can be run on its own.
 *
 * @package StoreDash\Tests\Discounts
 */

namespace StoreDash\Tests\Discounts;

/**
 * Matcher double for the resolver: applicability keyed by discount id
 * (missing key = applies).
 */
final class Resolver_Fake_Matcher {

	/** @var array<int,bool> */
	public $applies_map = array();

	public function discount_applies_to_product( $discount, $product ) {
		$id = isset( $discount->id ) ? (int) $discount->id : 0;
		return array_key_exists( $id, $this->applies_map ) ? $this->applies_map[ $id ] : true;
	}
}

/**
 * DB-handler double returning a fixed active-discount list.
 */
final class Resolver_Fake_DB {

	/** @var array */
	public $discounts = array();

	public function get_active_discounts( $rule_type = null ) {
		return $this->discounts;
	}
}
