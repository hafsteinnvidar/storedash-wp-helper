<?php
/**
 * Free gift with purchase.
 *
 * A `gift` discount adds a free product to the cart while the cart qualifies
 * (enough qualifying items, or enough spent on them) AND the gift is in stock.
 * The moment either stops being true the gift line leaves the cart and every
 * shopper-facing text about the promotion disappears — a sold-out gift turns
 * the promotion off by itself, and it comes back if the gift is restocked
 * while the rule is still active.
 *
 * The gift line carries the BOGO free-item marker (`storedash_is_free_item`,
 * 100% off), so it inherits all free-line handling: price 0, no quantity box,
 * no remove link, excluded from every cart count/subtotal, and reported as a
 * free line by the Store API (headless storefronts already show those). The
 * extra `storedash_gift_rule_id` marks it as owned by this engine, so the BOGO
 * clean-up in Cart_Discount_Orchestrator leaves it alone.
 *
 * Shopper-facing texts (all set per rule in Storedash):
 * - cart line label ("Free gift") next to the gift's name,
 * - "unlocked" banner in cart / mini-cart / checkout once the gift is in,
 * - "progress" banner ("Add {remaining} more to get {gift} free") before,
 * - an optional promo box on qualifying product pages, in one of four spots.
 *
 * @package StoreDash\Discounts\Engine
 * @since   1.39.0
 */

namespace StoreDash\Discounts\Engine;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use StoreDash\Discounts\Sync\Discount_DB_Handler;

/**
 * Cart, stock and page integration for free gift rules.
 *
 * @since 1.39.0
 */
class Gift_Discount_Rule {

	/**
	 * DB handler.
	 *
	 * @var Discount_DB_Handler
	 */
	protected $db_handler;

	/**
	 * Product matcher (shared scope rules with BOGO / quantity).
	 *
	 * @var Discount_Matcher
	 */
	protected $matcher;

	/**
	 * Re-entrancy guard: add_to_cart() inside the totals hook re-fires it.
	 *
	 * @var bool
	 */
	protected $is_processing = false;

	/**
	 * Product-page spots already filled this request (classic hook + block
	 * render can both reach the same spot).
	 *
	 * @var array<string,bool>
	 */
	protected $rendered_positions = array();

	/**
	 * Banners already printed this request, per place.
	 *
	 * @var array<string,bool>
	 */
	protected $rendered_banners = array();

	/**
	 * Constructor with test-friendly injection.
	 *
	 * @param Discount_DB_Handler|null $db_handler Optional DB handler.
	 * @param Discount_Matcher|null    $matcher    Optional matcher.
	 */
	public function __construct( $db_handler = null, $matcher = null ) {
		$this->db_handler = ( null !== $db_handler ) ? $db_handler : new Discount_DB_Handler();
		$this->matcher    = ( null !== $matcher ) ? $matcher : new Discount_Matcher();
	}

	/**
	 * Register hooks.
	 */
	public function register_hooks() {
		// After the orchestrator (102) and BOGO free-line pricing (103), so
		// qualifying lines already carry their discounted price.
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'sync_gifts' ), 104 );

		add_filter( 'woocommerce_store_api_product_quantity_editable', array( $this, 'gift_quantity_editable' ), 10, 3 );
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'tag_order_line' ), 10, 3 );

		// Cart banners (classic templates; blocks get them via the Store API).
		add_action( 'woocommerce_before_cart', array( $this, 'render_cart_banner' ) );
		add_action( 'woocommerce_before_checkout_form', array( $this, 'render_checkout_banner' ), 5 );
		add_action( 'woocommerce_before_mini_cart', array( $this, 'render_mini_cart_banner' ) );

		// Product-page promo box, classic templates.
		add_action( 'woocommerce_before_add_to_cart_form', array( $this, 'render_before_add_to_cart' ) );
		add_action( 'woocommerce_single_product_summary', array( $this, 'render_after_price' ), 11 );
		add_action( 'woocommerce_single_product_summary', array( $this, 'render_after_short_description' ), 21 );
		add_filter( 'the_content', array( $this, 'append_to_description' ), 20 );

		// Product-page promo box, block themes.
		add_filter( 'render_block', array( $this, 'render_block_notice' ), 10, 3 );

		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_blocks_script' ), 20 );
	}

	// ---------------------------------------------------------------------
	// Rules
	// ---------------------------------------------------------------------

	/**
	 * Active gift rules with their normalized config, priority order.
	 *
	 * @return array<int,array{discount:object,config:array}>
	 */
	public function active_rules() {
		$rules = array();
		foreach ( $this->db_handler->get_active_discounts( 'gift' ) as $discount ) {
			$config = Gift_Promotion::config( $discount );
			if ( $config['gift_product_id'] <= 0 ) {
				continue;
			}
			$rules[] = array(
				'discount' => $discount,
				'config'   => $config,
			);
		}
		return $rules;
	}

	/**
	 * The gift product when it can be given right now, else null.
	 *
	 * "In stock" is strict: a gift on backorder counts as gone. With managed
	 * stock there must be enough for the gift PLUS any paid units of the same
	 * product already in the cart, or WooCommerce would refuse the checkout.
	 *
	 * @param array         $config Normalized config.
	 * @param \WC_Cart|null $cart   Cart to count paid units in, if any.
	 * @return \WC_Product|null
	 */
	public function available_gift( array $config, $cart = null ) {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return null;
		}
		$product = wc_get_product( $config['gift_product_id'] );
		if ( ! $product || ! $product->exists() ) {
			return null;
		}
		// A variable product needs a chosen option; the dashboard only lets
		// merchants pick products without options.
		if ( $product->is_type( 'variable' ) || $product->is_type( 'grouped' ) || $product->is_type( 'external' ) ) {
			return null;
		}
		if ( ! in_array( $product->get_status(), array( 'publish', 'private' ), true ) ) {
			return null;
		}
		if ( 'instock' !== $product->get_stock_status() ) {
			return null;
		}

		if ( $product->managing_stock() ) {
			$needed = (int) $config['gift_quantity'] + $this->paid_units_of( $product, $cart );
			if ( (float) $product->get_stock_quantity() < $needed ) {
				return null;
			}
		}

		return $product;
	}

	/**
	 * Paid (non-free) units of a product already in the cart.
	 *
	 * @param \WC_Product   $product Product.
	 * @param \WC_Cart|null $cart    Cart.
	 * @return int
	 */
	protected function paid_units_of( $product, $cart ) {
		if ( ! $cart ) {
			return 0;
		}
		$units = 0;
		$id    = $product->get_id();
		foreach ( $cart->get_cart() as $cart_item ) {
			if ( isset( $cart_item['storedash_is_free_item'] ) ) {
				continue;
			}
			$line_id = ! empty( $cart_item['variation_id'] ) ? (int) $cart_item['variation_id'] : (int) $cart_item['product_id'];
			if ( $line_id === $id ) {
				$units += (int) $cart_item['quantity'];
			}
		}
		return $units;
	}

	/**
	 * How much of the rule the cart has: qualifying item count, or spend on
	 * qualifying items at their current (already discounted) cart price.
	 *
	 * @param \WC_Cart $cart     Cart.
	 * @param object   $discount Discount row.
	 * @param array    $config   Normalized config.
	 * @return float
	 */
	public function cart_metric( $cart, $discount, array $config ) {
		$count = 0;
		$spend = 0.0;

		foreach ( $cart->get_cart() as $cart_item ) {
			if ( isset( $cart_item['storedash_is_free_item'] ) || empty( $cart_item['data'] ) ) {
				continue;
			}
			$product = $cart_item['data'];
			if ( ! $this->matcher->discount_applies_to_product( $discount, $product ) ) {
				continue;
			}
			$quantity = (int) $cart_item['quantity'];
			$count   += $quantity;
			$spend   += (float) $product->get_price() * $quantity;
		}

		return 'spend' === $config['trigger'] ? $spend : (float) $count;
	}

	/**
	 * Whether a coupon in the cart switches this rule off.
	 *
	 * @param object   $discount Discount row.
	 * @param \WC_Cart $cart     Cart.
	 * @return bool
	 */
	protected function blocked_by_coupons( $discount, $cart ) {
		return ! empty( $discount->disable_with_coupons ) && count( $cart->get_applied_coupons() ) > 0;
	}

	// ---------------------------------------------------------------------
	// Cart
	// ---------------------------------------------------------------------

	/**
	 * Add, keep or remove gift lines so the cart matches the active rules.
	 *
	 * @param \WC_Cart $cart Cart object.
	 */
	public function sync_gifts( $cart ) {
		if ( is_admin() && ! defined( 'DOING_AJAX' ) ) {
			return;
		}
		if ( $this->is_processing || ! $cart ) {
			return;
		}
		$this->is_processing = true;

		try {
			$wanted = array();
			foreach ( $this->active_rules() as $rule ) {
				$discount = $rule['discount'];
				$config   = $rule['config'];
				if ( $this->blocked_by_coupons( $discount, $cart ) ) {
					continue;
				}
				$result = Gift_Promotion::evaluate( $config, $this->cart_metric( $cart, $discount, $config ) );
				if ( ! $result['qualifies'] ) {
					continue;
				}
				$gift = $this->available_gift( $config, $cart );
				if ( ! $gift ) {
					continue;
				}
				$wanted[ (int) $discount->id ] = array(
					'product' => $gift,
					'config'  => $config,
				);
			}

			// Keep one line per still-wanted rule; drop the rest.
			$present = array();
			foreach ( $cart->get_cart() as $cart_item_key => $cart_item ) {
				if ( ! isset( $cart_item['storedash_gift_rule_id'] ) ) {
					continue;
				}
				$rule_id = (int) $cart_item['storedash_gift_rule_id'];
				if ( ! isset( $wanted[ $rule_id ] ) || isset( $present[ $rule_id ] ) ) {
					$cart->remove_cart_item( $cart_item_key );
					continue;
				}
				$present[ $rule_id ] = true;

				$config = $wanted[ $rule_id ]['config'];
				if ( (int) $cart_item['quantity'] !== (int) $config['gift_quantity'] ) {
					$cart->set_quantity( $cart_item_key, (int) $config['gift_quantity'], false );
				}
				if ( isset( $cart->cart_contents[ $cart_item_key ] ) ) {
					$cart->cart_contents[ $cart_item_key ]['storedash_gift_label'] = $this->cart_label( $config );
					$cart->cart_contents[ $cart_item_key ]['data']->set_price( 0 );
				}
			}

			foreach ( $wanted as $rule_id => $want ) {
				if ( isset( $present[ $rule_id ] ) ) {
					continue;
				}
				$this->add_gift_line( $cart, $rule_id, $want['product'], $want['config'] );
			}
		} finally {
			$this->is_processing = false;
		}
	}

	/**
	 * Put one rule's gift in the cart at price 0.
	 *
	 * @param \WC_Cart    $cart    Cart.
	 * @param int         $rule_id WP rule id.
	 * @param \WC_Product $gift    Gift product.
	 * @param array       $config  Normalized config.
	 */
	protected function add_gift_line( $cart, $rule_id, $gift, array $config ) {
		$gift_id = $gift->get_id();

		// A merchant's dedicated "gift" product often has no price, which
		// WooCommerce treats as not for sale. Allow it for this one add; once
		// the line is priced 0 it counts as purchasable from then on.
		$allow = static function ( $purchasable, $product ) use ( $gift_id ) {
			return ( $product && $product->get_id() === $gift_id ) ? true : $purchasable;
		};
		add_filter( 'woocommerce_is_purchasable', $allow, 99, 2 );

		$key = false;
		try {
			$parent_id    = $gift->get_parent_id();
			$product_id   = $parent_id ? $parent_id : $gift_id;
			$variation_id = $parent_id ? $gift_id : 0;
			$variation    = ( $parent_id && method_exists( $gift, 'get_variation_attributes' ) ) ? $gift->get_variation_attributes() : array();

			$key = $cart->add_to_cart(
				$product_id,
				(int) $config['gift_quantity'],
				$variation_id,
				$variation,
				array(
					'storedash_is_free_item'     => true,
					'storedash_discount_percent' => 100,
					'storedash_gift_rule_id'     => (int) $rule_id,
					'storedash_gift_label'       => $this->cart_label( $config ),
				)
			);
		} catch ( \Exception $e ) {
			$key = false;
		} finally {
			remove_filter( 'woocommerce_is_purchasable', $allow, 99 );
		}

		if ( ! $key || ! isset( $cart->cart_contents[ $key ] ) ) {
			return;
		}
		$cart->cart_contents[ $key ]['data']->set_price( 0 );

		// Classic pages show a one-off notice; the Store API carries the
		// banner itself (gift_offers) for block carts and headless shops.
		$is_rest = defined( 'REST_REQUEST' ) && REST_REQUEST;
		if ( ! $is_rest && function_exists( 'wc_add_notice' ) ) {
			$message = $this->unlocked_text( $config, $gift );
			if ( '' !== $message && ( ! function_exists( 'wc_has_notice' ) || ! wc_has_notice( $message, 'success' ) ) ) {
				wc_add_notice( esc_html( $message ), 'success' );
			}
		}
	}

	/**
	 * Gift lines' quantity can't be changed in the block cart.
	 *
	 * @param bool        $editable  Current value.
	 * @param \WC_Product $product   Product.
	 * @param array       $cart_item Cart line.
	 * @return bool
	 */
	public function gift_quantity_editable( $editable, $product = null, $cart_item = null ) {
		if ( is_array( $cart_item ) && isset( $cart_item['storedash_gift_rule_id'] ) ) {
			return false;
		}
		return $editable;
	}

	/**
	 * Mark the order line so reports can tell gifts apart.
	 *
	 * @param \WC_Order_Item_Product $item          Order line.
	 * @param string                 $cart_item_key Cart key.
	 * @param array                  $values        Cart line.
	 */
	public function tag_order_line( $item, $cart_item_key = '', $values = array() ) {
		if ( isset( $values['storedash_gift_rule_id'] ) && is_object( $item ) && method_exists( $item, 'add_meta_data' ) ) {
			$item->add_meta_data( '_storedash_gift_rule_id', (int) $values['storedash_gift_rule_id'], true );
		}
	}

	// ---------------------------------------------------------------------
	// Shopper texts
	// ---------------------------------------------------------------------

	/**
	 * Cart line label.
	 *
	 * @param array $config Normalized config.
	 * @return string
	 */
	public function cart_label( array $config ) {
		return '' !== $config['cart_label'] ? $config['cart_label'] : __( 'Free gift', 'storedash' );
	}

	/**
	 * "Gift added" text.
	 *
	 * @param array       $config Normalized config.
	 * @param \WC_Product $gift   Gift product.
	 * @return string
	 */
	protected function unlocked_text( array $config, $gift ) {
		/* translators: {gift} is the gift product's name; keep the braces. */
		$template = '' !== $config['unlocked_message'] ? $config['unlocked_message'] : __( '{gift} was added to your cart for free!', 'storedash' );
		return Gift_Promotion::fill( $template, $this->vars( $config, $gift, 0.0 ) );
	}

	/**
	 * "Almost there" text.
	 *
	 * @param array       $config    Normalized config.
	 * @param \WC_Product $gift      Gift product.
	 * @param float       $remaining What is missing.
	 * @return string
	 */
	protected function progress_text( array $config, $gift, $remaining ) {
		/* translators: {remaining} and {gift} are filled in; keep the braces. */
		$template = '' !== $config['progress_message'] ? $config['progress_message'] : __( 'Add {remaining} more to get {gift} for free!', 'storedash' );
		return Gift_Promotion::fill( $template, $this->vars( $config, $gift, $remaining ) );
	}

	/**
	 * Placeholder values, plain text.
	 *
	 * @param array       $config    Normalized config.
	 * @param \WC_Product $gift      Gift product.
	 * @param float       $remaining What is missing.
	 * @return array
	 */
	protected function vars( array $config, $gift, $remaining ) {
		$amount = function ( $value ) use ( $config ) {
			if ( 'spend' !== $config['trigger'] ) {
				return (string) (int) round( $value );
			}
			return $this->plain_price( $value );
		};

		return array(
			'gift'      => $gift ? $gift->get_name() : '',
			'remaining' => $amount( $remaining ),
			'threshold' => $amount( $config['threshold'] ),
		);
	}

	/**
	 * A price as plain text ("1.990 kr."), no HTML.
	 *
	 * @param float $value Amount.
	 * @return string
	 */
	protected function plain_price( $value ) {
		if ( ! function_exists( 'wc_price' ) ) {
			return (string) $value;
		}
		$text = wp_strip_all_tags( wc_price( $value ) );
		$text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
		return trim( str_replace( "\xC2\xA0", ' ', $text ) );
	}

	/**
	 * The promotions a cart can see right now: unlocked ones, and (when the
	 * merchant shows progress) ones the cart has started on. Sold-out gifts and
	 * coupon-blocked rules are left out entirely.
	 *
	 * @param \WC_Cart|null $cart Cart (defaults to WC()->cart).
	 * @return array<int,array>
	 */
	public function cart_offers( $cart = null ) {
		if ( null === $cart && function_exists( 'WC' ) && WC() ) {
			$cart = WC()->cart;
		}
		if ( ! $cart || 0 === count( $cart->get_cart() ) ) {
			return array();
		}

		$offers = array();
		foreach ( $this->active_rules() as $rule ) {
			$discount = $rule['discount'];
			$config   = $rule['config'];
			if ( $this->blocked_by_coupons( $discount, $cart ) ) {
				continue;
			}
			$gift = $this->available_gift( $config, $cart );
			if ( ! $gift && ! $this->has_gift_line( $cart, (int) $discount->id ) ) {
				continue;
			}
			if ( ! $gift ) {
				// The line is in the cart, so the stock check counted it.
				$gift = function_exists( 'wc_get_product' ) ? wc_get_product( $config['gift_product_id'] ) : null;
			}

			$metric = $this->cart_metric( $cart, $discount, $config );
			$result = Gift_Promotion::evaluate( $config, $metric );

			if ( $result['qualifies'] ) {
				$status  = 'unlocked';
				$message = $this->unlocked_text( $config, $gift );
			} elseif ( $config['show_progress'] && $metric > 0 ) {
				$status  = 'progress';
				$message = $this->progress_text( $config, $gift, $result['remaining'] );
			} else {
				continue;
			}

			$offers[] = array(
				'rule_id'             => (int) $discount->id,
				'status'              => $status,
				'message'             => $message,
				'trigger'             => $config['trigger'],
				'threshold'           => (float) $config['threshold'],
				'remaining'           => (float) $result['remaining'],
				'remaining_formatted' => $this->vars( $config, $gift, $result['remaining'] )['remaining'],
				'background'          => $config['notice_background'],
				'text_color'          => $config['notice_text_color'],
				'gift'                => $this->gift_summary( $gift ),
			);
		}

		return $offers;
	}

	/**
	 * Whether the cart holds this rule's gift line.
	 *
	 * @param \WC_Cart $cart    Cart.
	 * @param int      $rule_id Rule id.
	 * @return bool
	 */
	protected function has_gift_line( $cart, $rule_id ) {
		foreach ( $cart->get_cart() as $cart_item ) {
			if ( isset( $cart_item['storedash_gift_rule_id'] ) && (int) $cart_item['storedash_gift_rule_id'] === $rule_id ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The product-page promo for a product: first active rule (priority order)
	 * that has the box switched on, counts this product, and whose gift is in
	 * stock. Null otherwise.
	 *
	 * @param \WC_Product $product Product being viewed.
	 * @return array|null
	 */
	public function product_offer( $product ) {
		if ( ! $product instanceof \WC_Product ) {
			return null;
		}

		foreach ( $this->active_rules() as $rule ) {
			$config = $rule['config'];
			if ( ! $config['notice_enabled'] || '' === $config['notice_text'] ) {
				continue;
			}
			if ( ! $this->matcher->discount_applies_to_product( $rule['discount'], $product ) ) {
				continue;
			}
			$gift = $this->available_gift( $config );
			if ( ! $gift ) {
				continue;
			}

			return array(
				'rule_id'    => (int) $rule['discount']->id,
				'text'       => Gift_Promotion::fill( $config['notice_text'], $this->vars( $config, $gift, (float) $config['threshold'] ) ),
				'position'   => $config['notice_position'],
				'background' => $config['notice_background'],
				'text_color' => $config['notice_text_color'],
				'gift'       => $this->gift_summary( $gift ),
			);
		}

		return null;
	}

	/**
	 * Gift id / name / image for API consumers.
	 *
	 * @param \WC_Product|null $gift Gift product.
	 * @return array|null
	 */
	protected function gift_summary( $gift ) {
		if ( ! $gift ) {
			return null;
		}
		$image = '';
		if ( function_exists( 'wp_get_attachment_image_url' ) && $gift->get_image_id() ) {
			$image = (string) wp_get_attachment_image_url( $gift->get_image_id(), 'woocommerce_thumbnail' );
		}
		return array(
			'id'    => $gift->get_id(),
			'name'  => $gift->get_name(),
			'image' => $image,
		);
	}

	/**
	 * Promo box / banner markup. Text is escaped; line breaks kept.
	 *
	 * @param string $text       Plain text.
	 * @param string $background Validated colour.
	 * @param string $color      Validated colour.
	 * @param string $modifier   Extra class suffix.
	 * @return string
	 */
	protected function box_html( $text, $background, $color, $modifier ) {
		return sprintf(
			'<div class="storedash-gift-notice storedash-gift-notice--%1$s" style="background:%2$s;color:%3$s;padding:12px 14px;border-radius:8px;margin:12px 0;line-height:1.45;">%4$s</div>',
			esc_attr( $modifier ),
			esc_attr( Gift_Promotion::color( $background, Gift_Promotion::DEFAULT_BACKGROUND ) ),
			esc_attr( Gift_Promotion::color( $color, Gift_Promotion::DEFAULT_TEXT_COLOR ) ),
			nl2br( esc_html( $text ) )
		);
	}

	// ---------------------------------------------------------------------
	// Classic cart banners
	// ---------------------------------------------------------------------

	/**
	 * Cart page banner.
	 */
	public function render_cart_banner() {
		$this->render_banners( 'cart' );
	}

	/**
	 * Checkout page banner.
	 */
	public function render_checkout_banner() {
		$this->render_banners( 'checkout' );
	}

	/**
	 * Mini-cart banner (refreshed with the cart fragments).
	 */
	public function render_mini_cart_banner() {
		$this->render_banners( 'mini-cart', true );
	}

	/**
	 * Print each offer once per place.
	 *
	 * @param string $place      cart | checkout | mini-cart.
	 * @param bool   $repeatable Mini-cart can render more than once per page.
	 */
	protected function render_banners( $place, $repeatable = false ) {
		if ( ! $repeatable && isset( $this->rendered_banners[ $place ] ) ) {
			return;
		}
		$this->rendered_banners[ $place ] = true;

		foreach ( $this->cart_offers() as $offer ) {
			if ( '' === $offer['message'] ) {
				continue;
			}
			echo $this->box_html( $offer['message'], $offer['background'], $offer['text_color'], $offer['status'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in box_html()
		}
	}

	// ---------------------------------------------------------------------
	// Product page promo box
	// ---------------------------------------------------------------------

	/**
	 * Classic: above the add-to-cart form.
	 */
	public function render_before_add_to_cart() {
		echo $this->notice_for_position( 'before_add_to_cart' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in box_html()
	}

	/**
	 * Classic: right after the price (price sits at priority 10).
	 */
	public function render_after_price() {
		echo $this->notice_for_position( 'after_price' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in box_html()
	}

	/**
	 * Classic: right after the short description (priority 20).
	 */
	public function render_after_short_description() {
		echo $this->notice_for_position( 'after_short_description' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in box_html()
	}

	/**
	 * Classic + most themes: after the main description (description tab).
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public function append_to_description( $content ) {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return $content;
		}
		if ( (int) get_the_ID() !== (int) get_queried_object_id() ) {
			return $content;
		}
		return $content . $this->notice_for_position( 'after_description' );
	}

	/**
	 * Block themes: the same four spots via the single-product blocks.
	 *
	 * @param string $block_content Rendered block.
	 * @param array  $block         Parsed block.
	 * @param object $instance      WP_Block instance (has context).
	 * @return string
	 */
	public function render_block_notice( $block_content, $block, $instance = null ) {
		$name = isset( $block['blockName'] ) ? $block['blockName'] : '';
		$map  = array(
			'woocommerce/add-to-cart-form'    => array( 'before_add_to_cart', 'before' ),
			'woocommerce/product-price'       => array( 'after_price', 'after' ),
			'core/post-excerpt'               => array( 'after_short_description', 'after' ),
			'woocommerce/product-summary'     => array( 'after_short_description', 'after' ),
			// Newer blockified templates nest the description in its own block
			// inside product-details; it renders first, so it wins the spot.
			'woocommerce/product-description' => array( 'after_description', 'after' ),
			'woocommerce/product-details'     => array( 'after_description', 'after' ),
		);
		if ( ! isset( $map[ $name ] ) || ! function_exists( 'is_product' ) || ! is_product() ) {
			return $block_content;
		}

		// Only the main product's blocks, never a related-products card.
		$post_id = ( is_object( $instance ) && isset( $instance->context['postId'] ) ) ? (int) $instance->context['postId'] : 0;
		if ( $post_id && $post_id !== (int) get_queried_object_id() ) {
			return $block_content;
		}

		list( $position, $where ) = $map[ $name ];
		$html                     = $this->notice_for_position( $position );
		if ( '' === $html ) {
			return $block_content;
		}
		return 'before' === $where ? $html . $block_content : $block_content . $html;
	}

	/**
	 * Promo box HTML for the viewed product at one spot, at most once.
	 *
	 * @param string $position Spot.
	 * @return string
	 */
	protected function notice_for_position( $position ) {
		if ( isset( $this->rendered_positions[ $position ] ) ) {
			return '';
		}
		if ( ! function_exists( 'is_product' ) || ! is_product() || ! function_exists( 'wc_get_product' ) ) {
			return '';
		}
		$product = wc_get_product( get_queried_object_id() );
		$offer   = $product ? $this->product_offer( $product ) : null;
		if ( ! $offer || $offer['position'] !== $position || '' === $offer['text'] ) {
			return '';
		}

		$this->rendered_positions[ $position ] = true;
		return $this->box_html( $offer['text'], $offer['background'], $offer['text_color'], 'product' );
	}

	// ---------------------------------------------------------------------
	// Block cart / checkout
	// ---------------------------------------------------------------------

	/**
	 * Gift label + banners in the Cart / Checkout blocks, only while a gift
	 * rule is live.
	 */
	public function enqueue_blocks_script() {
		if ( ! function_exists( 'has_block' ) || ! defined( 'STOREDASH_URL' ) ) {
			return;
		}
		$post_id = get_queried_object_id();
		if ( ! $post_id || ! ( has_block( 'woocommerce/checkout', $post_id ) || has_block( 'woocommerce/cart', $post_id ) ) ) {
			return;
		}
		if ( empty( $this->active_rules() ) ) {
			return;
		}

		wp_enqueue_script(
			'storedash-free-gift-blocks',
			STOREDASH_URL . 'assets/js/free-gift-blocks.js',
			array( 'wp-plugins', 'wp-element', 'wc-blocks-checkout' ),
			defined( 'STOREDASH_VERSION' ) ? STOREDASH_VERSION : false,
			true
		);
	}
}
