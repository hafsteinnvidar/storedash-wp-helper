<?php
declare(strict_types=1);

/**
 * Store API Integration for WooCommerce Blocks
 *
 * Extends the Store API cart and product schemas to expose discount information
 * for WooCommerce Blocks cart, checkout, and product listings.
 *
 * @package StoreDash\Discounts\Blocks
 * @since   1.0.0
 */

namespace StoreDash\Discounts\Blocks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema;
use Automattic\WooCommerce\StoreApi\Schemas\V1\CartItemSchema;
use Automattic\WooCommerce\StoreApi\Schemas\V1\ProductSchema;
use StoreDash\Discounts\Engine\Discount_Matcher;
use StoreDash\Discounts\Engine\Discount_Priority_Resolver;
use StoreDash\Discounts\Engine\Trait_Sale_Check;
use StoreDash\Discounts\Sync\Discount_DB_Handler;

/**
 * Registers Store API endpoint data for discounts.
 *
 * @since 1.0.0
 */
class Store_API_Integration {

	use Trait_Sale_Check;

	/**
	 * Discount matcher instance.
	 *
	 * @since 2.0.0
	 * @var Discount_Matcher|null
	 */
	protected $matcher = null;

	/**
	 * Discount resolver instance.
	 *
	 * @since 3.2.0
	 * @var \StoreDash\Discounts\Engine\Discount_Resolver|null
	 */
	protected $resolver = null;

	/**
	 * Cache of discount names by ID.
	 *
	 * Prevents repeated DB queries when multiple cart items reference
	 * the same BOGO discount rule.
	 *
	 * @since 2.1.0
	 * @var array
	 */
	protected $discount_name_cache = array();

	/**
	 * DB handler (lazy) — reads the active quantity rules for offers.
	 *
	 * @since 1.22.0
	 * @var Discount_DB_Handler|null
	 */
	protected $db_handler = null;

	/**
	 * Priority resolver (lazy) — hides an offer a higher-priority
	 * disable_lower_priority rule would suppress.
	 *
	 * @since 1.22.0
	 * @var Discount_Priority_Resolver|null
	 */
	protected $priority_resolver = null;

	/**
	 * Free gift engine (lazy loaded).
	 *
	 * @since 1.39.0
	 * @var \StoreDash\Discounts\Engine\Gift_Discount_Rule|null
	 */
	protected $gift_engine = null;

	/**
	 * Re-entrancy guard for the price filters.
	 *
	 * Resolving a variable product reads its variation prices, which fires the
	 * same filters again.
	 *
	 * @since 1.9.1
	 * @var bool
	 */
	protected $is_pricing = false;

	/**
	 * Store API product-route callbacks currently running with the price
	 * filters attached. The filters go on at 0 → 1 and come off at 1 → 0, so a
	 * product request dispatched from inside another keeps them for the outer one.
	 *
	 * @var int
	 */
	protected $price_filter_depth = 0;

	/**
	 * Constructor - registers endpoint data on woocommerce_blocks_loaded.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		$this->register_endpoint_data();
		add_filter( 'rest_request_before_callbacks', array( $this, 'attach_product_price_filters' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( $this, 'detach_product_price_filters' ), 10, 3 );
	}

	/**
	 * Attach the discounted-price filters for Store API *product* requests only.
	 *
	 * Headless storefronts read catalog prices from `/wc/store/v1/products`, and
	 * the Store API reports whatever WooCommerce has stored — so a discounted
	 * product shows at full price no matter what the price-display filters do on
	 * the WordPress theme.
	 *
	 * Scope is deliberately narrow on three sides:
	 *
	 * - Product routes ONLY, never cart/checkout. Cart lines are priced by
	 *   Cart_Discount_Orchestrator with the full cart context (conditions,
	 *   disable_with_coupons, BOGO); a display-context filter layered on top
	 *   would overwrite a correct charge with the wrong number.
	 * - Store API ONLY, never wc/v3. storedash-sync reads products over wc/v3
	 *   and writes what it finds back to Supabase as the merchant's own price —
	 *   discounted values there would be re-imported as regular prices and
	 *   compound on the next discount.
	 * - Only while the matched route's own callback runs: attached on
	 *   `rest_request_before_callbacks`, removed again on
	 *   `rest_request_after_callbacks` (detach_product_price_filters). They used
	 *   to go on at `rest_pre_dispatch` and stay for the rest of the PHP request.
	 *   WordPress fires `rest_pre_dispatch` for every sub-request of a batch,
	 *   even one that matches no route, so a Store API batch of
	 *   `POST /wc/store/v1/products` + `/wc/store/v1/checkout` priced the cart
	 *   through these display filters (a "not with coupons" rule stacked on a
	 *   coupon). The before/after pair only fires for a matched handler.
	 *
	 * @since 1.9.1
	 *
	 * @param mixed            $response Response so far (null, or a WP_Error).
	 * @param array            $handler  Matched route handler.
	 * @param \WP_REST_Request $request  Request being dispatched.
	 * @return mixed Untouched $response — this filter is used as a routing hook.
	 */
	public function attach_product_price_filters( $response, $handler, $request ) {
		if ( ! $this->is_product_route( $request ) ) {
			return $response;
		}

		if ( 0 === $this->price_filter_depth ) {
			if ( ! $this->get_matcher()->has_active_discounts() ) {
				return $response;
			}

			add_filter( 'woocommerce_product_get_price', array( $this, 'filter_product_price' ), 100, 2 );
			add_filter( 'woocommerce_product_variation_get_price', array( $this, 'filter_product_price' ), 100, 2 );
			add_filter( 'woocommerce_variation_prices_price', array( $this, 'filter_variation_prices_price' ), 100, 2 );
			add_filter( 'woocommerce_get_variation_prices_hash', array( $this, 'filter_variation_prices_hash' ), 100 );
			add_filter( 'woocommerce_product_is_on_sale', array( $this, 'filter_product_is_on_sale' ), 100, 2 );
		}

		++$this->price_filter_depth;

		return $response;
	}

	/**
	 * Remove the discounted-price filters once a Store API product route's
	 * callback has returned, so nothing later in the same PHP request (another
	 * batch sub-request, a cart calculation, the rest of a page render) reads
	 * prices through them.
	 *
	 * @param mixed            $response Response from the route callback.
	 * @param array            $handler  Matched route handler.
	 * @param \WP_REST_Request $request  Request that was dispatched.
	 * @return mixed Untouched $response — this filter is used as a routing hook.
	 */
	public function detach_product_price_filters( $response, $handler, $request ) {
		if ( 0 === $this->price_filter_depth || ! $this->is_product_route( $request ) ) {
			return $response;
		}

		--$this->price_filter_depth;

		if ( 0 === $this->price_filter_depth ) {
			remove_filter( 'woocommerce_product_get_price', array( $this, 'filter_product_price' ), 100 );
			remove_filter( 'woocommerce_product_variation_get_price', array( $this, 'filter_product_price' ), 100 );
			remove_filter( 'woocommerce_variation_prices_price', array( $this, 'filter_variation_prices_price' ), 100 );
			remove_filter( 'woocommerce_get_variation_prices_hash', array( $this, 'filter_variation_prices_hash' ), 100 );
			remove_filter( 'woocommerce_product_is_on_sale', array( $this, 'filter_product_is_on_sale' ), 100 );
		}

		return $response;
	}

	/**
	 * Whether a REST request targets a Store API product route.
	 *
	 * @param mixed $request Request being dispatched.
	 * @return bool
	 */
	protected function is_product_route( $request ) {
		if ( ! is_object( $request ) || ! method_exists( $request, 'get_route' ) ) {
			return false;
		}

		// Matches /wc/store/v1/products, /products/<id> and /products/collection-data,
		// and excludes /wc/store/v1/cart*.
		return (bool) preg_match( '#^/wc/store/v\d+/products#', (string) $request->get_route() );
	}

	/**
	 * Whether WooCommerce is in the middle of calculating cart totals.
	 *
	 * Defence in depth for the price filters below (same guard as
	 * Compat\Display_Price_Scope): cart lines are priced by
	 * Cart_Discount_Orchestrator with the full cart context, and a
	 * display-context swap must never reach a charge — however the filters came
	 * to be attached.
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
	 * Report a discounted product as on sale in Store API responses.
	 *
	 * Storefronts decide whether to render a struck-through "was" price from
	 * `on_sale` together with `regular_price !== price`. Without this the price
	 * would drop but the comparison price would silently disappear, so the
	 * shopper sees a cheap product with no sign anything was discounted.
	 *
	 * Dynamic_Price_Display's own filter deliberately opts out of every REST
	 * request, which is what keeps wc/v3 honest; this re-enables the behaviour
	 * for the Store API product routes alone.
	 *
	 * @since 1.9.1
	 *
	 * @param bool        $on_sale Whether WooCommerce considers it on sale.
	 * @param \WC_Product $product Product object.
	 * @return bool
	 */
	public function filter_product_is_on_sale( $on_sale, $product ) {
		if ( $on_sale || $this->is_pricing || $this->cart_is_calculating() ) {
			return $on_sale;
		}

		$this->is_pricing = true;
		try {
			$result = $this->get_resolver()->resolve_for_display( $product );
		} finally {
			$this->is_pricing = false;
		}

		if ( $result && null !== $result->unit_price ) {
			return true;
		}

		return $this->variation_has_live_merchant_sale( $product );
	}

	/**
	 * Whether a variable product WooCommerce just reported as "not on sale"
	 * still has a variation on a live merchant sale.
	 *
	 * WC_Product_Variable::is_on_sale() is
	 * `regular_price !== sale_price && sale_price === price` over the variation
	 * price lists. filter_variation_prices_price() lowers `price` for every
	 * variation a rule discounts, and WooCommerce then resets that variation's
	 * `sale_price` to its regular price — so the second half fails for the
	 * whole product and a real merchant sale on a sibling variation stops
	 * counting. The cheapest-variation check above does not see it when that
	 * variation carries no rule.
	 *
	 * The variations are only loaded when that second half is what failed. A
	 * product no price filter touched keeps WooCommerce's own answer, so a
	 * product listing pays nothing extra for it.
	 *
	 * @param mixed $product Product from `woocommerce_product_is_on_sale`.
	 * @return bool
	 */
	protected function variation_has_live_merchant_sale( $product ) {
		if ( ! $product instanceof \WC_Product || ! $product->is_type( 'variable' ) || ! function_exists( 'wc_get_product' ) ) {
			return false;
		}

		$prices = $product->get_variation_prices();
		if ( ! isset( $prices['price'], $prices['sale_price'] ) || $prices['sale_price'] === $prices['price'] ) {
			return false;
		}

		foreach ( $product->get_visible_children() as $child_id ) {
			$child = wc_get_product( $child_id );
			if ( $child instanceof \WC_Product && $this->is_product_on_merchant_sale( $child ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Replace a product's price with the resolved discount price.
	 *
	 * @since 1.9.1
	 *
	 * @param string|float $price   Stored price.
	 * @param \WC_Product  $product Product object.
	 * @return string|float Discounted price, or the original when nothing applies.
	 */
	public function filter_product_price( $price, $product ) {
		if ( $this->is_pricing || $this->cart_is_calculating() ) {
			return $price;
		}

		$this->is_pricing = true;
		try {
			// Never raises a price: the stored value wins if it is already lower.
			return $this->get_resolver()->display_price( $product, $price );
		} finally {
			$this->is_pricing = false;
		}
	}

	/**
	 * Discount a single variation inside a variable product's price range.
	 *
	 * @since 1.9.1
	 *
	 * @param string|float $price     Variation price.
	 * @param \WC_Product  $variation Variation object.
	 * @return string|float Discounted price, or the original when nothing applies.
	 */
	public function filter_variation_prices_price( $price, $variation ) {
		if ( $this->is_pricing || $this->cart_is_calculating() ) {
			return $price;
		}

		$this->is_pricing = true;
		try {
			$result = $this->get_resolver()->resolve( $variation, 1, 'display' );
		} finally {
			$this->is_pricing = false;
		}

		if ( ! $result || null === $result->unit_price ) {
			return $price;
		}

		if ( '' !== (string) $price && (float) $price <= (float) $result->unit_price ) {
			return $price;
		}

		return $result->unit_price;
	}

	/**
	 * Fold the active-discount signature into WooCommerce's variation-price
	 * cache key.
	 *
	 * WooCommerce caches computed variation prices in a transient. Without this,
	 * editing or expiring a discount would keep serving the prices calculated
	 * under the previous rules until something else invalidated the product's
	 * transients.
	 *
	 * @since 1.9.1
	 *
	 * @param array $price_hash Hash components.
	 * @return array
	 */
	public function filter_variation_prices_hash( $price_hash ) {
		if ( ! is_array( $price_hash ) ) {
			return $price_hash;
		}

		$price_hash['storedash_discounts'] = $this->get_resolver()->get_discount_signature();

		return $price_hash;
	}

	/**
	 * Get discount matcher instance (lazy loaded).
	 *
	 * @since 2.0.0
	 * @return Discount_Matcher
	 */
	protected function get_matcher() {
		if ( $this->matcher === null ) {
			$this->matcher = new Discount_Matcher();
		}
		return $this->matcher;
	}

	/**
	 * Get discount resolver instance (lazy loaded).
	 *
	 * @since 3.2.0
	 * @return \StoreDash\Discounts\Engine\Discount_Resolver
	 */
	protected function get_resolver() {
		if ( null === $this->resolver ) {
			$this->resolver = new \StoreDash\Discounts\Engine\Discount_Resolver();
		}
		return $this->resolver;
	}

	/**
	 * Register endpoint data for cart, cart items, and products.
	 *
	 * @since 1.0.0
	 */
	public function register_endpoint_data() {
		if ( ! function_exists( '\woocommerce_store_api_register_endpoint_data' ) ) {
			return;
		}

		// Extend Cart schema with discount summary
		\woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => CartSchema::IDENTIFIER,
				'namespace'       => 'storedash_discounts',
				'data_callback'   => array( $this, 'cart_data_callback' ),
				'schema_callback' => array( $this, 'cart_schema_callback' ),
				'schema_type'     => ARRAY_A,
			)
		);

		// Extend Cart Item schema with applied discount info
		\woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => CartItemSchema::IDENTIFIER,
				'namespace'       => 'storedash_discounts',
				'data_callback'   => array( $this, 'cart_item_data_callback' ),
				'schema_callback' => array( $this, 'cart_item_schema_callback' ),
				'schema_type'     => ARRAY_A,
			)
		);

		// Extend Product schema with dynamic discount info (for WooCommerce Blocks product grids)
		\woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => ProductSchema::IDENTIFIER,
				'namespace'       => 'storedash_discounts',
				'data_callback'   => array( $this, 'product_data_callback' ),
				'schema_callback' => array( $this, 'product_schema_callback' ),
				'schema_type'     => ARRAY_A,
			)
		);
	}

	/**
	 * Cart-level discount data callback.
	 *
	 * @since 1.0.0
	 * @return array
	 */
	public function cart_data_callback() {
		$applied_discounts = $this->get_applied_discounts_summary();
		$total_savings     = $this->calculate_total_savings();

		return array(
			'applied_discounts'       => $applied_discounts,
			'total_savings'           => $total_savings,
			'total_savings_formatted' => \wc_price( $total_savings ),
			'has_discounts'           => ! empty( $applied_discounts ),
			'quantity_offers'         => $this->get_cart_quantity_offers(),
			'gift_offers'             => $this->get_gift_engine()->cart_offers(),
		);
	}

	/**
	 * Cart-level schema callback.
	 *
	 * @since 1.0.0
	 * @return array
	 */
	public function cart_schema_callback() {
		return array(
			'applied_discounts'       => array(
				'description' => __( 'List of applied Storedash discounts.', 'storedash' ),
				'type'        => 'array',
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
				'items'       => array(
					'type'       => 'object',
					'properties' => array(
						'id'   => array( 'type' => 'integer' ),
						'name' => array( 'type' => 'string' ),
						'type' => array( 'type' => 'string' ),
					),
				),
			),
			'total_savings'           => array(
				'description' => __( 'Total savings from Storedash discounts.', 'storedash' ),
				'type'        => 'number',
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'total_savings_formatted' => array(
				'description' => __( 'Formatted total savings.', 'storedash' ),
				'type'        => 'string',
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'has_discounts'           => array(
				'description' => __( 'Whether any Storedash discounts are applied.', 'storedash' ),
				'type'        => 'boolean',
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'quantity_offers'         => array(
				'description' => __( 'Mix-and-match quantity offers with qualifying items in the cart: count, current and next tier.', 'storedash' ),
				'type'        => 'array',
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
				'items'       => array( 'type' => 'object' ),
			),
			'gift_offers'             => array(
				'description' => __( 'Free gift promotions the cart sees: status (unlocked | progress), the merchant\'s message, what is still missing, colours and the gift. Sold-out gifts are left out.', 'storedash' ),
				'type'        => 'array',
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
				'items'       => array( 'type' => 'object' ),
			),
		);
	}

	/**
	 * Cart item-level discount data callback.
	 *
	 * @since 1.0.0
	 * @param array $cart_item Cart item data.
	 * @return array
	 */
	public function cart_item_data_callback( $cart_item ) {
		$data = array(
			'is_bogo_free_item'  => false,
			'bogo_discount_pct'  => null,
			'bogo_parent_key'    => null,
			'quantity_discount'  => null,
			'price_discount'     => null,
			'discount_rule_id'   => null,
			'discount_rule_name' => null,
			'savings'            => 0,
			'savings_formatted'  => '',
			'is_free_gift'       => false,
			'free_gift_label'    => null,
		);

		// Free gift line (also a free item, so the BOGO branch below fills
		// price/savings the same way).
		if ( isset( $cart_item['storedash_gift_rule_id'] ) ) {
			$data['is_free_gift']    = true;
			$data['free_gift_label'] = ( isset( $cart_item['storedash_gift_label'] ) && '' !== $cart_item['storedash_gift_label'] )
				? (string) $cart_item['storedash_gift_label']
				: __( 'Free gift', 'storedash' );
		}

		// BOGO free item info
		if ( ! empty( $cart_item['storedash_is_free_item'] ) ) {
			$data['is_bogo_free_item'] = true;
			$data['bogo_discount_pct'] = isset( $cart_item['storedash_discount_percent'] )
				? (float) $cart_item['storedash_discount_percent']
				: 100;
			$data['bogo_parent_key']   = $cart_item['storedash_bogo_parent'] ?? null;
			$data['discount_rule_id']  = $cart_item['storedash_bogo_rule_id'] ?? null;

			// Calculate savings for BOGO item
			if ( isset( $cart_item['data'] ) ) {
				$savings                   = $this->bogo_free_line_savings( $cart_item );
				$data['savings']           = $savings;
				$data['savings_formatted'] = \wc_price( $savings );
			}
		}

		// Price-rule discount info (store_wide/product/category/tag/brand →
		// kind 'price'). The orchestrator writes storedash_discount_applied for
		// EVERY non-BOGO winner and mirrors it into storedash_quantity_discount
		// for quantity kinds, so this branch skips quantity to avoid
		// double-reporting — the quantity branch below owns that kind.
		if ( ! empty( $cart_item['storedash_discount_applied'] )
			&& 'quantity' !== ( $cart_item['storedash_discount_applied']['kind'] ?? '' ) ) {
			$applied = $cart_item['storedash_discount_applied'];

			$data['price_discount']     = array(
				'original_price'   => $applied['original_price'] ?? 0,
				'discounted_price' => $applied['discounted_price'] ?? 0,
				'kind'             => $applied['kind'] ?? 'price',
				// "Cheapest in cart" BOGO: units of this line that are the
				// discounted ones, and the % taken off each of them.
				'free_units'       => isset( $applied['free_units'] ) ? (int) $applied['free_units'] : 0,
				'discount_percent' => isset( $applied['discount_percent'] ) ? $applied['discount_percent'] : null,
			);
			$data['discount_rule_id']   = $applied['discount_id'] ?? null;
			$data['discount_rule_name'] = $applied['discount_name'] ?? null;
			$data['savings']            = $applied['savings'] ?? 0;
			$data['savings_formatted']  = \wc_price( $data['savings'] );
		}

		// Quantity discount info
		if ( ! empty( $cart_item['storedash_quantity_discount'] ) ) {
			$qty_discount = $cart_item['storedash_quantity_discount'];

			$data['quantity_discount']  = array(
				'original_price'   => $qty_discount['original_price'] ?? 0,
				'discounted_price' => $qty_discount['discounted_price'] ?? 0,
				'tier'             => $qty_discount['tier'] ?? null,
			);
			$data['discount_rule_id']   = $qty_discount['discount_id'] ?? null;
			$data['discount_rule_name'] = $qty_discount['discount_name'] ?? null;
			$data['savings']            = $qty_discount['savings'] ?? 0;
			$data['savings_formatted']  = \wc_price( $data['savings'] );
		}

		return $data;
	}

	/**
	 * Cart item-level schema callback.
	 *
	 * @since 1.0.0
	 * @return array
	 */
	public function cart_item_schema_callback() {
		return array(
			'is_bogo_free_item'  => array(
				'description' => __( 'Whether this is a BOGO free item.', 'storedash' ),
				'type'        => 'boolean',
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'bogo_discount_pct'  => array(
				'description' => __( 'BOGO discount percentage.', 'storedash' ),
				'type'        => array( 'number', 'null' ),
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'bogo_parent_key'    => array(
				'description' => __( 'Parent cart item key for BOGO items.', 'storedash' ),
				'type'        => array( 'string', 'null' ),
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'quantity_discount'  => array(
				'description' => __( 'Quantity discount details.', 'storedash' ),
				'type'        => array( 'object', 'null' ),
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'price_discount'     => array(
				'description' => __( 'Price-rule discount details (store-wide/product/category/tag/brand, or a "cheapest in cart" BOGO: kind bogo_cheapest with free_units + discount_percent).', 'storedash' ),
				'type'        => array( 'object', 'null' ),
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'discount_rule_id'   => array(
				'description' => __( 'Applied discount rule ID.', 'storedash' ),
				'type'        => array( 'integer', 'null' ),
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'discount_rule_name' => array(
				'description' => __( 'Applied discount rule name.', 'storedash' ),
				'type'        => array( 'string', 'null' ),
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'savings'            => array(
				'description' => __( 'Total savings for this item.', 'storedash' ),
				'type'        => 'number',
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'savings_formatted'  => array(
				'description' => __( 'Formatted savings for this item.', 'storedash' ),
				'type'        => 'string',
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'is_free_gift'       => array(
				'description' => __( 'Whether this line is a free gift added by a gift-with-purchase rule.', 'storedash' ),
				'type'        => 'boolean',
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'free_gift_label'    => array(
				'description' => __( 'Merchant label for the free gift line.', 'storedash' ),
				'type'        => array( 'string', 'null' ),
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
		);
	}

	/**
	 * Product-level discount data callback.
	 *
	 * Provides dynamic discount information for WooCommerce Blocks product grids.
	 *
	 * @since 2.0.0
	 * @param \WC_Product $product Product object.
	 * @return array
	 */
	public function product_data_callback( $product ) {
		$data = array(
			'has_discount'        => false,
			'discount_id'         => null,
			'discount_name'       => null,
			'discount_type'       => null,
			'discount_amount'     => null,
			'original_price'      => null,
			'discounted_price'    => null,
			'discount_percentage' => null,
			'savings'             => null,
			'savings_formatted'   => null,
			'quantity_offer'      => $this->get_quantity_offer( $product ),
			'gift_offer'          => $this->get_gift_engine()->product_offer( $product ),
		);

		// resolve_for_display(), not resolve(): a variable product has no price
		// of its own, so asking the parent reported has_discount=false for every
		// variable product in the catalog.
		$result = $this->get_resolver()->resolve_for_display( $product );

		if ( ! $result || null === $result->unit_price || $result->base_price <= 0 ) {
			return $data;
		}

		$original_price   = \StoreDash\Discounts\Engine\Dynamic_Price_Display::display_base( $result );
		$discounted_price = $result->unit_price;
		$savings          = $original_price - $discounted_price;
		$percentage       = round( ( $savings / $original_price ) * 100 );

		return array(
			'has_discount'        => true,
			'discount_id'         => (int) $result->discount->id,
			'discount_name'       => $result->discount->name,
			'discount_type'       => $result->discount->discount_type,
			'discount_amount'     => (float) $result->discount->amount,
			'original_price'      => $original_price,
			'discounted_price'    => $discounted_price,
			'discount_percentage' => $percentage,
			'savings'             => $savings,
			'savings_formatted'   => \wc_price( $savings ),
			'quantity_offer'      => $data['quantity_offer'],
			'gift_offer'          => $data['gift_offer'],
		);
	}

	/**
	 * Product-level schema callback.
	 *
	 * @since 2.0.0
	 * @return array
	 */
	public function product_schema_callback() {
		return array(
			'has_discount'        => array(
				'description' => __( 'Whether the product has a Storedash discount.', 'storedash' ),
				'type'        => 'boolean',
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'discount_id'         => array(
				'description' => __( 'Applied discount rule ID.', 'storedash' ),
				'type'        => array( 'integer', 'null' ),
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'discount_name'       => array(
				'description' => __( 'Applied discount rule name.', 'storedash' ),
				'type'        => array( 'string', 'null' ),
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'discount_type'       => array(
				'description' => __( 'Discount type (percentage, fixed_amount, fixed_price).', 'storedash' ),
				'type'        => array( 'string', 'null' ),
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'discount_amount'     => array(
				'description' => __( 'Discount amount value.', 'storedash' ),
				'type'        => array( 'number', 'null' ),
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'original_price'      => array(
				'description' => __( 'Original regular price.', 'storedash' ),
				'type'        => array( 'number', 'null' ),
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'discounted_price'    => array(
				'description' => __( 'Calculated discounted price.', 'storedash' ),
				'type'        => array( 'number', 'null' ),
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'discount_percentage' => array(
				'description' => __( 'Discount percentage (0-100).', 'storedash' ),
				'type'        => array( 'integer', 'null' ),
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'savings'             => array(
				'description' => __( 'Savings amount (original - discounted).', 'storedash' ),
				'type'        => array( 'number', 'null' ),
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'savings_formatted'   => array(
				'description' => __( 'Formatted savings amount.', 'storedash' ),
				'type'        => array( 'string', 'null' ),
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'quantity_offer'      => array(
				'description' => __( 'Quantity (tiered) discount this product qualifies for: tiers, counting mode and storefront texts.', 'storedash' ),
				'type'        => array( 'object', 'null' ),
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'gift_offer'          => array(
				'description' => __( 'Free gift promo box for this product: text, position, colours and the gift. Null when none applies or the gift is sold out.', 'storedash' ),
				'type'        => array( 'object', 'null' ),
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
		);
	}

	/**
	 * The quantity (tiered) offer a product qualifies for, for the storefront
	 * product page.
	 *
	 * Same pick as the WP theme's tier table (Quantity_Discount_Rule): active
	 * quantity rules in priority order, skipping any suppressed by a
	 * higher-priority disable_lower_priority rule, first one whose targeting,
	 * exclusions and disable_on_sale match. Cart conditions and coupons are
	 * cart-time gates and are not judged here.
	 *
	 * @since 1.22.0
	 *
	 * @param \WC_Product $product Product object.
	 * @return array|null Offer, or null when none applies.
	 */
	public function get_quantity_offer( $product ) {
		if ( ! $product instanceof \WC_Product ) {
			return null;
		}

		$discounts = $this->get_db_handler()->get_active_discounts( 'quantity' );
		if ( empty( $discounts ) ) {
			return null;
		}

		$ceiling = $this->get_priority_resolver()->get_priority_ceiling( $product );

		foreach ( $discounts as $discount ) {
			if ( $this->get_priority_resolver()->is_suppressed( $discount, $ceiling ) ) {
				continue;
			}
			if ( ! $this->get_matcher()->discount_applies_to_product( $discount, $product ) ) {
				continue;
			}

			$offer = $this->build_quantity_offer( $discount );
			if ( null !== $offer ) {
				return $offer;
			}
		}

		return null;
	}

	/**
	 * Mix-and-match offers that have qualifying lines in the current cart,
	 * with how far the cart has got: the qualifying count, the tier reached
	 * and the next tier. Per-product offers are left out — their progress is
	 * per cart line, which the item-level data already carries.
	 *
	 * The count is the engine's own (Discount_Resolver::combined_quantity), so
	 * what the storefront says always matches what the cart charges.
	 *
	 * @since 1.22.0
	 *
	 * @return array List of offers.
	 */
	public function get_cart_quantity_offers() {
		if ( ! function_exists( 'WC' ) || ! \WC()->cart ) {
			return array();
		}

		$offers = array();

		foreach ( $this->get_db_handler()->get_active_discounts( 'quantity' ) as $discount ) {
			$offer = $this->build_quantity_offer( $discount );
			if ( null === $offer || 'combined' !== $offer['count_mode'] ) {
				continue;
			}

			$count = (int) $this->get_resolver()->combined_quantity( $discount );
			if ( $count <= 0 ) {
				continue;
			}

			$offers[] = array_merge( $offer, $this->offer_progress( $offer['tiers'], $count ) );
		}

		return $offers;
	}

	/**
	 * Shape a quantity rule row into the storefront offer.
	 *
	 * @since 1.22.0
	 *
	 * @param object $discount Discount row.
	 * @return array|null Null when the rule has no usable tiers.
	 */
	public function build_quantity_offer( $discount ) {
		$config = json_decode( $discount->rule_config ?? '', true );
		if ( ! is_array( $config ) || empty( $config['tiers'] ) || ! is_array( $config['tiers'] ) ) {
			return null;
		}

		$tiers = array();
		foreach ( $config['tiers'] as $tier ) {
			if ( ! is_array( $tier ) || empty( $tier['discount'] ) ) {
				continue;
			}
			$type    = isset( $tier['discount_type'] ) ? (string) $tier['discount_type'] : (string) $discount->discount_type;
			$tiers[] = array(
				'min_quantity'  => isset( $tier['min_quantity'] ) ? max( 1, (int) $tier['min_quantity'] ) : 1,
				'max_quantity'  => ( isset( $tier['max_quantity'] ) && '' !== $tier['max_quantity'] ) ? (int) $tier['max_quantity'] : null,
				'discount'      => (float) $tier['discount'],
				'discount_type' => in_array( $type, array( 'percentage', 'fixed_amount', 'fixed_price' ), true ) ? $type : 'percentage',
			);
		}
		if ( empty( $tiers ) ) {
			return null;
		}
		usort(
			$tiers,
			function ( $a, $b ) {
				return $a['min_quantity'] - $b['min_quantity'];
			}
		);

		$categories = array();
		if ( ! empty( $config['target_category_ids'] ) && is_array( $config['target_category_ids'] ) && function_exists( 'get_term' ) ) {
			foreach ( $config['target_category_ids'] as $term_id ) {
				$term = get_term( (int) $term_id, 'product_cat' );
				if ( $term && ! is_wp_error( $term ) ) {
					$categories[] = array(
						'id'   => (int) $term->term_id,
						'slug' => (string) $term->slug,
						'name' => wp_strip_all_tags( (string) $term->name ),
					);
				}
			}
		}

		return array(
			'id'                  => (int) $discount->id,
			'count_mode'          => ( isset( $config['count_mode'] ) && 'combined' === $config['count_mode'] ) ? 'combined' : 'per_product',
			'tiers'               => $tiers,
			'subtitle'            => $this->offer_text( $config, 'storefront_subtitle' ),
			'note'                => $this->offer_text( $config, 'storefront_note' ),
			'apply_to_sale_price' => ! empty( $discount->apply_to_sale_price ),
			'categories'          => $categories,
		);
	}

	/**
	 * Tier reached and next tier for a qualifying count.
	 *
	 * @since 1.22.0
	 *
	 * @param array $tiers Offer tiers, sorted by min_quantity.
	 * @param int   $count Qualifying quantity.
	 * @return array {count, current_tier, next_tier}
	 */
	public function offer_progress( array $tiers, $count ) {
		$current = null;
		$next    = null;

		foreach ( $tiers as $tier ) {
			$max = ( null === $tier['max_quantity'] ) ? PHP_INT_MAX : $tier['max_quantity'];
			if ( $count >= $tier['min_quantity'] && $count <= $max ) {
				$current = $tier;
			} elseif ( null === $next && $tier['min_quantity'] > $count ) {
				$next = $tier;
			}
		}

		return array(
			'count'        => (int) $count,
			'current_tier' => $current,
			'next_tier'    => $next,
		);
	}

	/**
	 * A merchant-written storefront text from rule_config, plain text only.
	 *
	 * @param array  $config Decoded rule_config.
	 * @param string $key    Config key.
	 * @return string Empty when unset.
	 */
	protected function offer_text( array $config, $key ) {
		if ( empty( $config[ $key ] ) || ! is_string( $config[ $key ] ) ) {
			return '';
		}
		return trim( wp_strip_all_tags( $config[ $key ] ) );
	}

	/**
	 * Get DB handler instance (lazy loaded).
	 *
	 * @since 1.22.0
	 * @return Discount_DB_Handler
	 */
	protected function get_db_handler() {
		if ( null === $this->db_handler ) {
			$this->db_handler = new Discount_DB_Handler();
		}
		return $this->db_handler;
	}

	/**
	 * Free gift engine (lazy loaded; shares this integration's DB handler).
	 *
	 * @since 1.39.0
	 * @return \StoreDash\Discounts\Engine\Gift_Discount_Rule
	 */
	protected function get_gift_engine() {
		if ( null === $this->gift_engine ) {
			$this->gift_engine = new \StoreDash\Discounts\Engine\Gift_Discount_Rule( $this->get_db_handler(), $this->get_matcher() );
		}
		return $this->gift_engine;
	}

	/**
	 * Get priority resolver instance (lazy loaded).
	 *
	 * @since 1.22.0
	 * @return Discount_Priority_Resolver
	 */
	protected function get_priority_resolver() {
		if ( null === $this->priority_resolver ) {
			$this->priority_resolver = new Discount_Priority_Resolver( $this->get_matcher(), $this->get_db_handler() );
		}
		return $this->priority_resolver;
	}

	/**
	 * Get summary of applied discounts from cart.
	 *
	 * @since 1.0.0
	 * @return array
	 */
	protected function get_applied_discounts_summary() {
		$discounts = array();
		$seen_ids  = array();

		if ( ! \WC()->cart ) {
			return $discounts;
		}

		foreach ( \WC()->cart->get_cart() as $cart_item ) {
			// BOGO discounts
			if ( ! empty( $cart_item['storedash_bogo_rule_id'] ) ) {
				$rule_id = $cart_item['storedash_bogo_rule_id'];
				if ( ! in_array( $rule_id, $seen_ids, true ) ) {
					$seen_ids[]  = $rule_id;
					$discounts[] = array(
						'id'   => $rule_id,
						'name' => $this->get_discount_name( $rule_id ),
						'type' => 'bogo',
					);
				}
			}

			// Price-rule + quantity discounts (canonical key). Quantity winners
			// also carry the legacy storedash_quantity_discount mirror with the
			// same discount_id, so $seen_ids dedupes across both keys.
			if ( ! empty( $cart_item['storedash_discount_applied']['discount_id'] ) ) {
				$rule_id = (int) $cart_item['storedash_discount_applied']['discount_id'];
				if ( ! in_array( $rule_id, $seen_ids, true ) ) {
					$seen_ids[]  = $rule_id;
					$discounts[] = array(
						'id'   => $rule_id,
						'name' => $cart_item['storedash_discount_applied']['discount_name'] ?? '',
						'type' => $cart_item['storedash_discount_applied']['kind'] ?? 'price',
					);
				}
			}

			// Quantity discounts (legacy mirror — kept for carts persisted
			// before storedash_discount_applied existed).
			if ( ! empty( $cart_item['storedash_quantity_discount']['discount_id'] ) ) {
				$rule_id = (int) $cart_item['storedash_quantity_discount']['discount_id'];
				if ( ! in_array( $rule_id, $seen_ids, true ) ) {
					$seen_ids[]  = $rule_id;
					$discounts[] = array(
						'id'   => $rule_id,
						'name' => $cart_item['storedash_quantity_discount']['discount_name'] ?? '',
						'type' => 'quantity',
					);
				}
			}
		}

		return $discounts;
	}

	/**
	 * Calculate total savings from all discounts in cart.
	 *
	 * @since 1.0.0
	 * @return float
	 */
	protected function calculate_total_savings() {
		$total = 0;

		if ( ! \WC()->cart ) {
			return $total;
		}

		foreach ( \WC()->cart->get_cart() as $cart_item ) {
			// BOGO savings
			if ( ! empty( $cart_item['storedash_is_free_item'] ) && isset( $cart_item['data'] ) ) {
				$total += $this->bogo_free_line_savings( $cart_item );
			}

			// Price-rule / quantity savings. Quantity winners write BOTH the
			// canonical storedash_discount_applied key and the legacy quantity
			// mirror with identical payloads — count the canonical key once and
			// only fall back to the mirror when the canonical key is absent,
			// otherwise savings double-count.
			if ( ! empty( $cart_item['storedash_discount_applied']['savings'] ) ) {
				$total += $cart_item['storedash_discount_applied']['savings'];
			} elseif ( ! empty( $cart_item['storedash_quantity_discount']['savings'] ) ) {
				$total += $cart_item['storedash_quantity_discount']['savings'];
			}
		}

		return $total;
	}

	/**
	 * What a "same product" BOGO rule took off one free cart line.
	 *
	 * Measured from the same no-discount price Bogo_Discount_Rule::set_free_item_price()
	 * starts from — the merchant's live sale price, else the regular price —
	 * so the reported saving is what the rule really removed, not the gap to a
	 * regular price the shopper would not have paid anyway.
	 *
	 * @param array $cart_item Free cart line (with its `data` product).
	 * @return float Saving for the whole line, never negative.
	 */
	protected function bogo_free_line_savings( $cart_item ) {
		$product = $cart_item['data'];
		$sale    = $this->active_sale_price( $product );
		$base    = ( $sale > 0 ) ? $sale : (float) $product->get_regular_price();

		return max( 0.0, $base - (float) $product->get_price() ) * (int) $cart_item['quantity'];
	}

	/**
	 * Get discount name by ID.
	 *
	 * @since 1.0.0
	 * @param int $discount_id Discount ID.
	 * @return string
	 */
	protected function get_discount_name( $discount_id ) {
		if ( isset( $this->discount_name_cache[ $discount_id ] ) ) {
			return $this->discount_name_cache[ $discount_id ];
		}

		global $wpdb;
		$table = $wpdb->prefix . 'storedash_discounts';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is safe ($wpdb->prefix + constant)
		$name = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT name FROM {$table} WHERE id = %d",
				$discount_id
			)
		);

		$this->discount_name_cache[ $discount_id ] = $name ?: '';

		return $this->discount_name_cache[ $discount_id ];
	}
}
