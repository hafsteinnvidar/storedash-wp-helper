<?php
/**
 * Backorder Line Marker
 *
 * Records on each order line how many units were on backorder when the customer
 * placed the order, so Storedash can send the "Order with backorder" email.
 *
 * WooCommerce writes a similar mark itself, but only for products set to
 * "Allow, but notify customer", and under a translated name. This one covers
 * plain "Allow" too and has the same key in every language.
 *
 * Read by storedash-worker and the Storedash dashboard. Never rename META_KEY.
 *
 * @package StoreDash
 * @since   1.43.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class StoreDash_Backorder_Line_Marker {

	/**
	 * Line item meta key. The value is the backordered quantity (above zero).
	 *
	 * @var string
	 */
	const META_KEY = '_storedash_backordered';

	/**
	 * Single instance
	 *
	 * @var StoreDash_Backorder_Line_Marker|null
	 */
	private static $instance = null;

	/**
	 * Get singleton instance
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor — hooks into WooCommerce
	 */
	private function __construct() {
		// Fires for classic, block and Store API (headless) checkout, before
		// WooCommerce reduces the stock.
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'mark_line' ), 10, 4 );
		add_filter( 'woocommerce_hidden_order_itemmeta', array( $this, 'hide_in_admin' ) );
	}

	/**
	 * Store the backordered quantity on a new order line.
	 *
	 * Must never stop a checkout: any failure only means the line has no mark.
	 * The defaults are part of that: a plugin firing the hook with fewer arguments
	 * would otherwise cause a fatal error before the try block.
	 *
	 * @param WC_Order_Item_Product $item          Order line being created.
	 * @param string                $cart_item_key Cart item key.
	 * @param array                 $values        Cart item.
	 * @param WC_Order              $order         Order being created.
	 */
	public function mark_line( $item, $cart_item_key = '', $values = array(), $order = null ): void {
		try {
			// Subscriptions copy their line meta to every renewal, which would
			// report an old backorder as a new one.
			if ( ! is_object( $order ) || 'shop_order' !== $order->get_type() ) {
				return;
			}

			$product = isset( $values['data'] ) ? $values['data'] : null;
			if ( ! $product instanceof WC_Product ) {
				return;
			}

			$quantity = isset( $values['quantity'] ) ? (float) $values['quantity'] : 0.0;
			$marked   = self::backordered_quantity( $product, $quantity, $order );
			if ( $marked > 0 ) {
				$item->add_meta_data( self::META_KEY, $marked, true );
			}
		} catch ( \Throwable $e ) {
			StoreDash_Helpers::log_message( 'Backorder mark failed: ' . $e->getMessage(), 'error' );
		}
	}

	/**
	 * Units of this line that are not in stock.
	 *
	 * @param WC_Product $product  Product or variation on the line.
	 * @param float      $quantity Ordered quantity.
	 * @param WC_Order   $order    Order holding the lines created so far.
	 * @return float
	 */
	private static function backordered_quantity( $product, float $quantity, $order ): float {
		if ( $quantity <= 0 ) {
			return 0.0;
		}

		if ( ! $product->managing_stock() ) {
			return $product->is_on_backorder( $quantity ) ? $quantity : 0.0;
		}

		if ( ! $product->backorders_allowed() ) {
			return 0.0;
		}

		// Earlier lines of the same order take from the same stock.
		$taken     = self::quantity_on_earlier_lines( $product, $order );
		$available = max( 0.0, (float) $product->get_stock_quantity() - $taken );

		return max( 0.0, $quantity - $available );
	}

	/**
	 * Quantity already on the order that shares this product's stock
	 * (the same product twice, or variations with stock set on the parent).
	 *
	 * @param WC_Product $product Product or variation.
	 * @param WC_Order   $order   Order holding the lines created so far.
	 * @return float
	 */
	private static function quantity_on_earlier_lines( $product, $order ): float {
		$stock_id = $product->get_stock_managed_by_id();
		$parent   = $product->get_parent_id();
		$family   = $parent ? $parent : $product->get_id();
		$taken    = 0.0;

		foreach ( $order->get_items() as $line ) {
			if ( (int) $line->get_product_id() !== (int) $family ) {
				continue;
			}
			$other = $line->get_product();
			if ( $other && $other->get_stock_managed_by_id() === $stock_id ) {
				$taken += (float) $line->get_quantity();
			}
		}

		return $taken;
	}

	/**
	 * Keep the mark out of the order screen in wp-admin.
	 *
	 * @param string[] $keys Hidden meta keys.
	 * @return string[]
	 */
	public function hide_in_admin( $keys ) {
		$keys   = is_array( $keys ) ? $keys : array();
		$keys[] = self::META_KEY;
		return $keys;
	}
}
