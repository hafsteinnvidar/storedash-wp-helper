<?php
declare(strict_types=1);
/**
 * Sale Check Trait
 *
 * Shared logic to detect merchant-set sale prices (not StoreDash discounts).
 *
 * @package StoreDash\Discounts\Engine
 * @since   2.3.0
 */

namespace StoreDash\Discounts\Engine;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Provides is_product_on_merchant_sale() and active_sale_price() to discount
 * engines — the single definition of "the merchant's sale is live now".
 *
 * @since 2.3.0
 */
trait Trait_Sale_Check {

	/**
	 * Check if product is on a merchant-set sale right now (not from our discounts).
	 *
	 * @since 2.3.0
	 *
	 * @param \WC_Product $product Product object.
	 * @return bool True if product has a live merchant sale price.
	 */
	protected function is_product_on_merchant_sale( \WC_Product $product ): bool {
		return $this->active_sale_price( $product ) > 0;
	}

	/**
	 * The merchant's sale price, but only while that sale is live.
	 *
	 * WooCommerce stores `_sale_price` before a scheduled sale starts and keeps
	 * it after the sale ends (only `_price` goes back to regular), so a stored
	 * sale price alone does not mean the shopper pays it. Outside the
	 * `date_on_sale_from` / `date_on_sale_to` window — the same window
	 * WC_Product::is_on_sale() checks — WooCommerce charges the regular price,
	 * and so must every "price without our discount" in this engine.
	 *
	 * The dates are read directly rather than through is_on_sale(): that method
	 * runs `woocommerce_product_is_on_sale`, which this plugin filters to flag
	 * its own discounts, so it would report one of our discounts as a merchant
	 * sale (and re-enter the resolver).
	 *
	 * @param \WC_Product $product Product object.
	 * @return float Live sale price, or 0.0 when there is none.
	 */
	protected function active_sale_price( $product ): float {
		$sale = $product->get_sale_price();
		if ( '' === (string) $sale || (float) $sale <= 0 ) {
			return 0.0;
		}

		$now  = time();
		$from = $product->get_date_on_sale_from( 'edit' );
		$to   = $product->get_date_on_sale_to( 'edit' );

		// Sale dates are absolute moments (WC_DateTime), so the comparison is
		// timezone-independent.
		if ( $from instanceof \DateTimeInterface && $from->getTimestamp() > $now ) {
			return 0.0; // Scheduled, not started yet.
		}
		if ( $to instanceof \DateTimeInterface && $to->getTimestamp() < $now ) {
			return 0.0; // Ended; WooCommerce left the old sale price behind.
		}

		return (float) $sale;
	}
}
