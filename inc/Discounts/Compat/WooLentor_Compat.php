<?php
/**
 * WooLentor (ShopLentor) Compat
 *
 * WooLentor's product widgets print their own sale badge. The percentage is
 * computed from `$product->get_price()` (woolentor_sale_flash()) or
 * `get_sale_price()` (the newer grid templates) against the regular price —
 * never from the price HTML — so a Storedash discount showed as "0%".
 *
 * @package StoreDash\Discounts\Compat
 * @since   1.35.0
 */

namespace StoreDash\Discounts\Compat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Gives WooLentor's product widgets the Storedash discount price.
 *
 * @since 1.35.0
 */
class WooLentor_Compat extends Elementor_Widget_Compat {

	/**
	 * WooLentor names its widgets `woolentor-*` or `wl-*`. The ones that render
	 * product cards all carry "product" in the name (universal-product,
	 * product-tab, product-archive-addons, wl-product-related, …).
	 *
	 * Anything touching the cart or checkout is excluded even when it mentions
	 * a product (wl-product-add-to-cart): those are priced by the cart engine.
	 *
	 * @since 1.35.0
	 *
	 * @param string $widget_name Elementor widget name.
	 * @return bool
	 */
	protected function supports_widget( $widget_name ) {
		if ( 0 !== strpos( $widget_name, 'woolentor-' ) && 0 !== strpos( $widget_name, 'wl-' ) ) {
			return false;
		}

		if ( preg_match( '/cart|checkout|order|account/', $widget_name ) ) {
			return false;
		}

		return false !== strpos( $widget_name, 'product' );
	}
}
