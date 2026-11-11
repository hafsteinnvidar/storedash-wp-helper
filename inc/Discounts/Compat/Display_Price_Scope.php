<?php
/**
 * Display Price Scope
 *
 * A Storedash discount is never written to the product: the engine rewrites
 * the price HTML and the on-sale flag, and the stored price stays the
 * merchant's own. Third-party code that ignores the price HTML and does its
 * own arithmetic on `$product->get_price()` / `get_sale_price()` — typically a
 * page builder's "-20%" badge — therefore sees an on-sale product whose price
 * equals its regular price, and prints "0%".
 *
 * This class is the narrow fix. While a scope is open, the product getters
 * those badges read return the resolved discount price; the moment it closes
 * they are back to the merchant's stored values. An adapter (see
 * Elementor_Widget_Compat) decides WHEN a scope is open — only around the
 * third-party markup that needs it — so nothing else on the page, and nothing
 * in the cart, ever sees a swapped price.
 *
 * Why not swap the price site-wide? Feeds, pixels, catalog syncs and the cart
 * all read the same getters; a global swap would leak the discount into places
 * that either re-import it as the merchant's price or charge it twice.
 *
 * @package StoreDash\Discounts\Compat
 * @since   1.35.0
 */

namespace StoreDash\Discounts\Compat;

use StoreDash\Discounts\Engine\Discount_Resolver;
use WC_Product;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Temporarily makes product price getters report the discounted price.
 *
 * @since 1.35.0
 */
class Display_Price_Scope {

	/**
	 * Price reads swapped while a scope is open. Badges compute a percentage
	 * in one of three ways, and all three have to agree:
	 *
	 *  - `get_price()` vs regular (WooLentor's woolentor_sale_flash());
	 *  - `get_sale_price()` vs regular (newer grid templates) — unswapped, an
	 *    empty sale price reads as "100% off";
	 *  - for variable products, the per-variation price table from
	 *    `get_variation_prices()` — the parent has no regular price of its
	 *    own, so this is the only place a percentage can come from.
	 *
	 * Every hook passes ( $value, $product ) first, so one callback serves all.
	 *
	 * @since 1.35.0
	 * @var string[]
	 */
	const HOOKS = array(
		'woocommerce_product_get_price',
		'woocommerce_product_variation_get_price',
		'woocommerce_product_get_sale_price',
		'woocommerce_product_variation_get_sale_price',
		'woocommerce_variation_prices_price',
		'woocommerce_variation_prices_sale_price',
	);

	/**
	 * WooCommerce caches the variation price table in a transient. Its cache
	 * key already differs while our callbacks are attached; this folds the
	 * active-discount signature in as well, so editing or expiring a rule
	 * cannot keep serving the table computed under the previous rules.
	 *
	 * @since 1.35.0
	 * @var string
	 */
	const HASH_HOOK = 'woocommerce_get_variation_prices_hash';

	/**
	 * Late, so the swap wins over other plugins' price filters — matching the
	 * priority the Store API product filters use.
	 *
	 * @since 1.35.0
	 * @var int
	 */
	const PRIORITY = 100;

	/**
	 * Discount resolver (single decision-maker).
	 *
	 * @since 1.35.0
	 * @var Discount_Resolver
	 */
	protected $resolver;

	/**
	 * Open scopes. Filters are attached on 0 → 1 and detached on 1 → 0, so
	 * nested adapters share one set of filters.
	 *
	 * @since 1.35.0
	 * @var int
	 */
	protected $depth = 0;

	/**
	 * Constructor.
	 *
	 * @since 1.35.0
	 *
	 * @param Discount_Resolver|null $resolver Shared resolver, or null to build one.
	 */
	public function __construct( $resolver = null ) {
		$this->resolver = ( $resolver instanceof Discount_Resolver ) ? $resolver : new Discount_Resolver();
	}

	/**
	 * Open a scope. Every enter() must be paired with a leave().
	 *
	 * @since 1.35.0
	 */
	public function enter() {
		if ( 0 === $this->depth ) {
			foreach ( self::HOOKS as $hook ) {
				$this->attach( $hook, 'filter_price', 2 );
			}
			$this->attach( self::HASH_HOOK, 'filter_variation_prices_hash', 1 );
		}
		++$this->depth;
	}

	/**
	 * Close a scope. A stray leave() with nothing open is ignored.
	 *
	 * @since 1.35.0
	 */
	public function leave() {
		if ( 0 === $this->depth ) {
			return;
		}

		--$this->depth;
		if ( 0 === $this->depth ) {
			foreach ( self::HOOKS as $hook ) {
				$this->detach( $hook, 'filter_price' );
			}
			$this->detach( self::HASH_HOOK, 'filter_variation_prices_hash' );
		}
	}

	/**
	 * Whether a scope is currently open.
	 *
	 * @since 1.35.0
	 *
	 * @return bool
	 */
	public function is_open() {
		return $this->depth > 0;
	}

	/**
	 * Swap a stored price / sale price for the resolved discount price.
	 *
	 * Serves every hook in HOOKS: the rule is the same for each — show the
	 * discounted unit price unless the stored value is already lower.
	 *
	 * @since 1.35.0
	 *
	 * @param string|float $stored  Stored price or sale price ('' when unset).
	 * @param WC_Product   $product Product object.
	 * @return string|float Discounted price, or $stored when nothing applies.
	 */
	public function filter_price( $stored, $product ) {
		if ( ! $product instanceof WC_Product ) {
			return $stored;
		}

		// The engine is reading the merchant's own prices to price a rule —
		// hand back the real ones or the discount compounds on itself.
		if ( Discount_Resolver::is_resolving() ) {
			return $stored;
		}

		// Cart lines are priced by Cart_Discount_Orchestrator with the full
		// cart context; a display-context swap must never reach a charge.
		if ( $this->cart_is_calculating() ) {
			return $stored;
		}

		if ( ! $this->resolver->get_matcher()->has_active_discounts() ) {
			return $stored;
		}

		return $this->resolver->display_price( $product, $stored );
	}

	/**
	 * Key the cached variation price table by the active discounts.
	 *
	 * @since 1.35.0
	 *
	 * @param array $price_hash Hash components.
	 * @return array
	 */
	public function filter_variation_prices_hash( $price_hash ) {
		if ( ! is_array( $price_hash ) ) {
			return $price_hash;
		}

		$price_hash['storedash_discount_scope'] = $this->resolver->get_discount_signature();

		return $price_hash;
	}

	/**
	 * Whether WooCommerce is in the middle of calculating cart totals.
	 *
	 * @since 1.35.0
	 *
	 * @return bool
	 */
	protected function cart_is_calculating() {
		if ( ! function_exists( 'did_action' ) ) {
			return false;
		}

		return did_action( 'woocommerce_before_calculate_totals' ) > did_action( 'woocommerce_after_calculate_totals' );
	}

	/**
	 * Attach one of this object's callbacks to a filter.
	 *
	 * @since 1.35.0
	 *
	 * @param string $hook   Filter name.
	 * @param string $method Callback method on this object.
	 * @param int    $args   Number of arguments the callback takes.
	 */
	protected function attach( $hook, $method, $args ) {
		add_filter( $hook, array( $this, $method ), self::PRIORITY, $args );
	}

	/**
	 * Detach one of this object's callbacks from a filter.
	 *
	 * @since 1.35.0
	 *
	 * @param string $hook   Filter name.
	 * @param string $method Callback method on this object.
	 */
	protected function detach( $hook, $method ) {
		remove_filter( $hook, array( $this, $method ), self::PRIORITY );
	}
}
