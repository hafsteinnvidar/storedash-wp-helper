<?php
/**
 * Spend rewards credit at checkout.
 *
 * Credit is applied as a negative, non-taxable cart fee (`woocommerce_cart_calculate_fees`,
 * priority 20) — the one mechanism WooCommerce supports on classic checkout,
 * Cart/Checkout Blocks and the Store API alike. Payment_Fee_Pass keeps
 * WooCommerce from splitting VAT onto it, so the order's VAT stays on the full
 * goods value and the fee takes off exactly what the ledger consumes. The ledger is only touched once
 * the order exists (`woocommerce_checkout_order_processed` /
 * `woocommerce_store_api_checkout_order_processed`), inside a locked FIFO
 * transaction, and released again when the order is cancelled or fails.
 *
 * @package StoreDash\Credit\Engine
 * @since   1.17.0
 */

namespace StoreDash\Credit\Engine;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use StoreDash\Credit\Credit_Webhook;
use StoreDash\Credit\Ledger;
use StoreDash\Credit\Money;
use StoreDash\Credit\Payment_Fee_Pass;
use StoreDash\Credit\Settings;
use StoreDash\GiftCard\Engine\Reservation;

/**
 * Spend flow.
 *
 * @since 1.17.0
 */
class Spend_Handler {

	/**
	 * Cart fee id (stable across locales; the visible name is translated).
	 */
	const FEE_ID = 'storedash_credit';

	/**
	 * Order fee item meta marking our fee line.
	 */
	const FEE_ITEM_META = '_storedash_credit_fee';

	/**
	 * Order meta keys.
	 */
	const META_APPLIED  = '_storedash_credit_applied';
	const META_SPEND_ID = '_storedash_credit_spend_ledger_id';
	const META_RELEASED = '_storedash_credit_released';

	/**
	 * Credit already given back for returned items on a fully credit-paid
	 * order (sum of `release_refund:{refund_id}` rows).
	 */
	const META_RELEASED_PARTIAL = '_storedash_credit_released_partial';

	/**
	 * Statuses whose credit is held but not yet paid for (deleting such an
	 * order for good releases it).
	 */
	const UNPAID_STATUSES = array( 'pending', 'on-hold', 'checkout-draft' );

	/**
	 * Ledger.
	 *
	 * @var Ledger
	 */
	protected $ledger;

	/**
	 * Eligibility.
	 *
	 * @var Eligibility
	 */
	protected $eligibility;

	/**
	 * Re-entrancy guard for the fee hook.
	 *
	 * @var bool
	 */
	protected $is_processing = false;

	/**
	 * Re-entrancy guard for on_fees_adjusted.
	 *
	 * @var bool
	 */
	protected $is_resyncing = false;

	/**
	 * Constructor.
	 *
	 * @param Ledger|null      $ledger      Ledger.
	 * @param Eligibility|null $eligibility Eligibility.
	 */
	public function __construct( $ledger = null, $eligibility = null ) {
		$this->ledger      = $ledger ? $ledger : new Ledger();
		$this->eligibility = $eligibility ? $eligibility : new Eligibility();
	}

	/**
	 * Hooks: [ action|filter, hook, callback, priority, accepted args ].
	 *
	 * The shopper's "use my credit" choice lives until the cart is emptied
	 * (`woocommerce_cart_emptied`: thank-you page / wc_clear_cart_after_payment,
	 * zero-total orders, cheque/bacs/cod, Store API DELETE /cart/items) — NOT
	 * until the order is placed: the order-processed hooks fire before payment,
	 * so clearing there made the retry after a declined card skip the credit
	 * (audit 2026-12-02 MF-1).
	 *
	 * Order delete = permanent delete only (never trash: untrash restores the
	 * status with no transition, so the order would keep its credit fee with
	 * nothing held): HPOS + CPT data stores, and wp_delete_post() on a CPT
	 * order. Priority 5 = before WC_Post_Data removes the items (10).
	 *
	 * Merchant edits of the credit line: wp-admin item delete, wp-admin items
	 * save / Recalculate, and WC REST order updates (Storedash's order editor).
	 *
	 * @return array[]
	 */
	public function hooks(): array {
		return array(
			array( 'action', 'woocommerce_cart_calculate_fees', array( $this, 'apply_fee' ), 20, 1 ),
			array( 'filter', 'woocommerce_cart_needs_payment', array( $this, 'cart_needs_payment' ), 20, 2 ),
			array( 'action', 'woocommerce_checkout_create_order_fee_item', array( $this, 'mark_fee_item' ), 10, 4 ),
			array( 'action', 'woocommerce_checkout_order_processed', array( $this, 'on_classic_order_processed' ), 10, 3 ),
			array( 'action', 'woocommerce_store_api_checkout_order_processed', array( $this, 'on_store_api_order_processed' ), 10, 1 ),
			array( 'action', 'woocommerce_before_pay_action', array( $this, 'on_before_pay_action' ), 10, 1 ),
			array( 'action', 'woocommerce_order_status_changed', array( $this, 'on_status_changed' ), 10, 4 ),
			array( 'action', 'woocommerce_before_delete_order', array( $this, 'on_before_delete_order' ), 5, 2 ),
			array( 'action', 'before_delete_post', array( $this, 'on_before_delete_post' ), 5, 1 ),
			array( 'action', 'storedash_credit_fee_adjusted', array( $this, 'on_fees_adjusted' ), 10, 1 ),
			array( 'action', 'woocommerce_ajax_order_items_removed', array( $this, 'on_ajax_items_removed' ), 10, 4 ),
			array( 'action', 'woocommerce_saved_order_items', array( $this, 'on_saved_order_items' ), 10, 1 ),
			array( 'action', 'woocommerce_rest_insert_shop_order_object', array( $this, 'on_rest_order_saved' ), 10, 3 ),
			array( 'filter', 'wc_subscriptions_object_data', array( $this, 'drop_copied_spend_meta' ), 10, 1 ),
			array( 'action', 'storedash_gift_card_checkout_reserve_failed', array( $this, 'on_gift_card_checkout_failed' ), 10, 1 ),
			array( 'action', 'woocommerce_cart_emptied', array( Credit_Request::class, 'clear' ), 10, 0 ),
		);
	}

	/**
	 * Register hooks.
	 */
	public function register_hooks(): void {
		Payment_Fee_Pass::instance();
		foreach ( $this->hooks() as $hook ) {
			if ( 'filter' === $hook[0] ) {
				add_filter( $hook[1], $hook[2], $hook[3], $hook[4] );
			} else {
				add_action( $hook[1], $hook[2], $hook[3], $hook[4] );
			}
		}
	}

	/**
	 * Visible fee name.
	 *
	 * @return string
	 */
	public static function fee_name(): string {
		return __( 'Rewards credit', 'storedash' );
	}

	// ── Cart ──────────────────────────────────────────────────────────────

	/**
	 * Add the credit fee to the cart.
	 *
	 * @param \WC_Cart $cart Cart.
	 */
	public function apply_fee( $cart ): void {
		if ( is_admin() && ! defined( 'DOING_AJAX' ) ) {
			return;
		}
		// WooCommerce Subscriptions' per-schedule clone: its fees are charged on
		// every renewal, but the credit is spent once, on the first order.
		if ( ! empty( $cart->recurring_cart_key ) ) {
			return;
		}
		if ( $this->is_processing ) {
			return;
		}
		$this->is_processing = true;

		try {
			$request = Credit_Request::get();
			if ( empty( $request['apply'] ) ) {
				return;
			}
			$state = $this->cart_state( $cart, $request );
			if ( $state['applied'] <= 0 ) {
				return;
			}

			$applied  = (float) $state['applied'];
			$decimals = wc_get_price_decimals();
			Payment_Fee_Pass::instance()->claim(
				self::FEE_ID,
				static function ( float $payable ) use ( $applied, $decimals ): float {
					return Money::round( min( $applied, $payable ), 'down', $decimals );
				}
			);

			$cart->fees_api()->add_fee(
				array(
					'id'        => self::FEE_ID,
					'name'      => self::fee_name(),
					'amount'    => -$state['applied'],
					'taxable'   => false,
					'tax_class' => '',
				)
			);
		} catch ( \Throwable $e ) {
			\StoreDash_Helpers::log_message( 'Rewards credit fee failed: ' . $e->getMessage(), 'error' );
		} finally {
			$this->is_processing = false;
		}
	}

	/**
	 * Full credit state for a cart (used by the fee hook, Store API and UIs).
	 *
	 * @param \WC_Cart|null $cart    Cart (defaults to WC()->cart).
	 * @param array|null    $request Credit request (defaults to the session).
	 * @return array {
	 *     enabled, logged_in, currency, balance, eligible, max_applicable, requested, applied, expiring_next
	 * }
	 */
	public function cart_state( $cart = null, $request = null ): array {
		$settings = Settings::get();
		$decimals = wc_get_price_decimals();
		$cart     = $cart ? $cart : ( function_exists( 'WC' ) ? WC()->cart : null );
		$request  = is_array( $request ) ? $request : Credit_Request::get();

		$state = array(
			'enabled'        => ! empty( $settings['enabled'] ),
			'logged_in'      => is_user_logged_in(),
			'currency'       => get_woocommerce_currency(),
			'balance'        => 0.0,
			'eligible'       => 0.0,
			'max_applicable' => 0.0,
			'requested'      => $request['amount'],
			'applied'        => 0.0,
			'expiring_next'  => null,
		);

		if ( ! $state['enabled'] || ! $state['logged_in'] || ! $cart ) {
			return $state;
		}

		// The account's own rows only (by user id, never by email).
		$user_id = Customer_Resolver::current_user_id();
		if ( $user_id <= 0 ) {
			return $state;
		}

		$summary          = $this->ledger->open_summary_for_user( $user_id ); // One read (CI-24).
		$state['balance'] = $summary['balance'];
		if ( $state['balance'] <= 0 ) {
			return $state;
		}
		$state['expiring_next'] = $summary['expiring_next'];

		$eligible = 0.0;
		$subtotal = 0.0;
		foreach ( $cart->get_cart() as $item ) {
			$line_total = self::line_gross( $item, $decimals );
			$subtotal  += $line_total;

			$product = $item['data'] ?? null;
			if ( ! $product || $this->eligibility->product_excluded( $product, $settings ) ) {
				continue;
			}
			if ( empty( $settings['spend_on_sale_items'] ) && $this->eligibility->is_on_sale( $product ) ) {
				continue;
			}
			if ( empty( $settings['spend_on_gift_cards'] ) && $this->eligibility->is_gift_card( $product ) ) {
				continue;
			}
			$eligible += $line_total;
		}

		if ( ! empty( $settings['spend_covers_shipping'] ) ) {
			$eligible += $this->chosen_shipping_total( $cart );
		}

		$state['eligible']       = round( $eligible, $decimals );
		$state['max_applicable'] = Fee_Calculator::max_applicable( $eligible, $subtotal, $state['balance'], $settings, $decimals );
		$state['applied']        = ! empty( $request['apply'] ) ? Fee_Calculator::applied( $state['max_applicable'], $request['amount'], $decimals ) : 0.0;

		return $state;
	}

	/**
	 * Gross (inc. tax) total of a cart line, rounded to the store's decimals.
	 *
	 * WooCommerce keeps line_total / line_tax unrounded (12 000 kr × 2 incl.
	 * 24% VAT = 19 354.84 + 4 645.16 → 23 999.99…); without rounding the floor in
	 * Fee_Calculator left the shopper 1 kr to pay.
	 *
	 * Pure function — unit tested.
	 *
	 * @param array $item     Cart item.
	 * @param int   $decimals Price decimals.
	 * @return float
	 */
	public static function line_gross( array $item, int $decimals ): float {
		return round( (float) ( $item['line_total'] ?? 0 ) + (float) ( $item['line_tax'] ?? 0 ), $decimals );
	}

	/**
	 * Cost (inc. tax) of the cart's shipping.
	 *
	 * WC_Cart_Totals calculates shipping BEFORE fees (since WC 3.2), so inside
	 * the fee hook the cart already holds this pass's shipping total — also on
	 * the very first render.
	 *
	 * @param \WC_Cart $cart Cart.
	 * @return float
	 */
	protected function chosen_shipping_total( $cart ): float {
		return Payment_Fee_Pass::shipping_gross( $cart );
	}

	/**
	 * Zero-total carts paid entirely with credit need no gateway. With a
	 * subscription in the cart WooCommerce Subscriptions has already answered
	 * (priority 10): renewals may still need a saved payment method.
	 *
	 * @param bool     $needs_payment WooCommerce's answer.
	 * @param \WC_Cart $cart          Cart.
	 * @return bool
	 */
	public function cart_needs_payment( $needs_payment, $cart ) {
		if ( ! $needs_payment || ! empty( $cart->recurring_carts ) ) {
			return $needs_payment;
		}
		if ( (float) $cart->get_total( 'edit' ) > 0 ) {
			return $needs_payment;
		}
		foreach ( $cart->get_fees() as $fee ) {
			if ( self::FEE_ID === $fee->id ) {
				return false;
			}
		}
		return $needs_payment;
	}

	// ── Order creation ────────────────────────────────────────────────────

	/**
	 * Tag our fee line on the order so it survives translation / renames.
	 *
	 * @param \WC_Order_Item_Fee $item    Fee item.
	 * @param string             $fee_key Cart fee id.
	 * @param object             $fee     Cart fee.
	 * @param \WC_Order          $order   Order.
	 */
	public function mark_fee_item( $item, $fee_key, $fee, $order ): void {
		if ( self::FEE_ID === $fee_key || ( isset( $fee->id ) && self::FEE_ID === $fee->id ) ) {
			$item->add_meta_data( self::FEE_ITEM_META, '1', true );
		}
	}

	/**
	 * WooCommerce Subscriptions copies order meta from the first order to the
	 * subscription and on to every renewal. The credit / gift card spend belongs
	 * to the first order alone; copied, a refund of a renewal would give back
	 * credit that renewal never spent.
	 *
	 * @param mixed $data Meta key => value about to be copied.
	 * @return mixed
	 */
	public function drop_copied_spend_meta( $data ) {
		if ( is_array( $data ) ) {
			unset(
				$data[ self::META_APPLIED ],
				$data[ self::META_SPEND_ID ],
				$data[ self::META_RELEASED ],
				$data[ self::META_RELEASED_PARTIAL ],
				$data[ Reservation::META_APPLIED ]
			);
		}
		return $data;
	}

	/**
	 * Whether an order fee line is the Rewards credit line (legacy lines have
	 * no meta and are matched by name).
	 *
	 * @param \WC_Order_Item_Fee $fee Fee item.
	 * @return bool
	 */
	private static function is_credit_fee( $fee ): bool {
		return '1' === (string) $fee->get_meta( self::FEE_ITEM_META, true ) || self::fee_name() === $fee->get_name();
	}

	/**
	 * Whether the order holds spent credit that has not been (fully) released.
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	private static function is_held( \WC_Order $order ): bool {
		return '' !== (string) $order->get_meta( self::META_SPEND_ID, true ) && '1' !== (string) $order->get_meta( self::META_RELEASED, true );
	}

	/**
	 * Credit amount carried by an order's fee line (positive), 0 when none.
	 *
	 * @param \WC_Order $order Order.
	 * @return float
	 */
	public static function fee_amount_on_order( \WC_Order $order ): float {
		foreach ( $order->get_items( 'fee' ) as $fee ) {
			if ( self::is_credit_fee( $fee ) ) {
				return abs( (float) $fee->get_total() );
			}
		}
		return 0.0;
	}

	/**
	 * Classic checkout: reserve credit once the order exists.
	 *
	 * @param int       $order_id Order id.
	 * @param array     $posted   Posted data.
	 * @param \WC_Order $order    Order.
	 * @throws \Exception When the balance no longer covers the fee (surfaces as a checkout notice).
	 */
	public function on_classic_order_processed( $order_id, $posted, $order ): void {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( $order_id );
		if ( $order instanceof \WC_Order ) {
			// WC_Checkout resumes a failed order without a status change. Mirror the
			// Store API (update_status('pending') first) so the failed → pending
			// re-reserve runs and a later decline is a real change that releases.
			if ( $order->has_status( 'failed' ) && self::fee_amount_on_order( $order ) > 0 ) {
				$order->update_status( 'pending' );
			}
			$this->reserve( $order, 'spend:' . $order->get_id(), false, false, true );
		}
	}

	/**
	 * Store API (blocks + headless): reserve credit once the order exists.
	 *
	 * @param \WC_Order $order Order.
	 * @throws \Exception When the balance no longer covers the fee.
	 */
	public function on_store_api_order_processed( $order ): void {
		if ( $order instanceof \WC_Order ) {
			$this->reserve( $order, 'spend:' . $order->get_id(), true, false, true );
		}
	}

	/**
	 * Re-validate and consume credit for an order's fee line.
	 *
	 * @param \WC_Order $order                Order.
	 * @param string    $idem_key             Idempotency key.
	 * @param bool      $store_api            Throw a Store API RouteException (400) instead of a plain Exception.
	 * @param bool      $net_of_refund_credit Reopen after cancel/fail: spend only the fee minus
	 *                                        what refunds / item returns already gave back (CI-12).
	 * @param bool      $checkout             At checkout: on failure also take the credit fee line
	 *                                        off the order before throwing. Other callers: note only.
	 * @throws \Exception When the balance no longer covers the fee.
	 */
	protected function reserve( \WC_Order $order, string $idem_key, bool $store_api = false, bool $net_of_refund_credit = false, bool $checkout = false ): void {
		$fee = self::fee_amount_on_order( $order );
		if ( $fee <= 0 ) {
			return;
		}
		if ( self::is_held( $order ) ) {
			return; // Already reserved.
		}
		$amount = $fee;
		if ( $net_of_refund_credit ) {
			$amount = round( $fee - $this->given_back_total( $order ), 4 );
			if ( $amount <= Money::EPSILON ) {
				$order->add_order_note( __( 'Order reopened: its rewards credit was already returned to the customer via refund, so no credit is taken again.', 'storedash' ) );
				$order->save();
				return;
			}
		}
		if ( '' !== (string) $order->get_meta( self::META_SPEND_ID, true ) ) {
			// Released earlier. Credit that expired while this order held it never
			// came back, but it did pay for the order: take only the rest, never
			// the customer's other credit for that part again.
			$expired = $this->expired_while_held( $order );
			if ( $expired > Money::EPSILON ) {
				$amount = round( $amount - $expired, 4 );
				if ( $amount <= Money::EPSILON ) {
					$order->update_meta_data( self::META_APPLIED, wc_format_decimal( $fee, wc_get_price_decimals() ) );
					$order->add_order_note( __( 'The rewards credit this order was paid with expired while the order held it, so no credit is taken again.', 'storedash' ) );
					$order->save();
					return;
				}
			}

			// Never replay a used key (consume() would return the released row
			// with created=false and spend nothing).
			$idem_key = 'spend:' . $order->get_id() . ':' . ( $this->spend_attempts( $order ) + 1 );
		}

		// The order's account spends its own rows (by user id); the account
		// email only labels the spend row. Guest orders have nothing to spend.
		$user_id      = (int) $order->get_customer_id();
		$customer_key = $user_id > 0 ? Customer_Resolver::key_for_user( $user_id ) : '';

		$result = '' === $customer_key
			? new \WP_Error( 'storedash_credit_insufficient', 'Insufficient rewards credit' )
			: $this->ledger->consume_for_user(
				$user_id,
				$customer_key,
				$amount,
				array(
					'idem_key' => $idem_key,
					'type'     => Ledger::TYPE_SPEND,
					'order_id' => $order->get_id(),
				)
			);

		if ( is_wp_error( $result ) ) {
			$message = 'storedash_credit_insufficient' === $result->get_error_code()
				? __( 'Your rewards credit balance no longer covers the amount applied. Please refresh the page and try again.', 'storedash' )
				: __( 'Rewards credit could not be applied. Please try again.', 'storedash' );

			\StoreDash_Helpers::log_message( 'Rewards credit reserve failed: ' . $result->get_error_message(), 'error', array( 'order_id' => $order->get_id() ) );
			$note = sprintf( '%s (%s)', __( 'Rewards credit could not be reserved', 'storedash' ), $result->get_error_message() );
			// Checkout saved the order as pending before this hook ran. Left alone it
			// keeps a discount no credit is held for and can still be paid (order-pay).
			if ( $checkout && $this->strip_credit_fee( $order ) ) {
				$note .= ' ' . __( 'The rewards credit was removed from this order.', 'storedash' );
			}
			$order->add_order_note( $note );
			if ( $checkout ) {
				$this->checkout_reserve_failed( $order );
			}

			if ( $store_api && class_exists( '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException' ) ) {
				throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'storedash_credit_insufficient', esc_html( $message ), 400 );
			}
			throw new \Exception( esc_html( $message ) );
		}

		$row      = $result['row'];
		$decimals = wc_get_price_decimals();
		$order->update_meta_data( self::META_APPLIED, wc_format_decimal( $fee, $decimals ) );
		$order->update_meta_data( self::META_SPEND_ID, (int) $row->id );
		$order->update_meta_data( self::META_RELEASED, '0' );
		if ( ! empty( $result['created'] ) ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: credit amount */
					__( 'Paid %s with rewards credit.', 'storedash' ),
					wp_strip_all_tags( wc_price( $amount, array( 'currency' => $order->get_currency() ) ) )
				)
			);
		}
		$order->save();

		// No Credit_Request::clear() here: payment has not happened yet (MF-1).

		if ( ! empty( $result['created'] ) ) {
			Credit_Webhook::send( 'spent', $row, $result['affected'] );
		}
	}

	/**
	 * Remove the credit fee line(s) and recompute totals (no tax recalculation:
	 * the fee carries no tax). Gift card fee lines are left alone.
	 *
	 * @param \WC_Order $order Order.
	 * @return bool Whether the order no longer carries a credit fee line.
	 */
	protected function strip_credit_fee( \WC_Order $order ): bool {
		try {
			foreach ( $order->get_items( 'fee' ) as $item_id => $fee ) {
				if ( self::is_credit_fee( $fee ) ) {
					$order->remove_item( $item_id );
				}
			}
			// A resumed order may still say what an earlier, released attempt applied.
			if ( '' !== (string) $order->get_meta( self::META_APPLIED, true ) ) {
				$order->update_meta_data( self::META_APPLIED, wc_format_decimal( 0, wc_get_price_decimals() ) );
			}
			$order->calculate_totals( false );
			$order->save();
			return true;
		} catch ( \Throwable $e ) {
			\StoreDash_Helpers::log_message( 'Rewards credit fee strip failed: ' . $e->getMessage(), 'error', array( 'order_id' => $order->get_id() ) );
			return false;
		}
	}

	/**
	 * Checkout is about to fail on the credit. The throw stops the
	 * order-processed action, so the gift card listener on it
	 * (`Reservation::sync`, registered later) never reserves its lines: let it
	 * take them off now (`Reservation::on_credit_checkout_failed`).
	 *
	 * @param \WC_Order $order Order.
	 */
	protected function checkout_reserve_failed( \WC_Order $order ): void {
		if ( function_exists( 'do_action' ) ) {
			do_action( 'storedash_credit_checkout_reserve_failed', $order );
		}
	}

	/**
	 * A gift card could not be reserved at checkout, after this handler already
	 * held the credit on the same action. Give the credit back (`release()`:
	 * `release:{id}[:n]`, `_storedash_credit_released` = 1, so a retry on the
	 * same order spends `spend:{id}:{n+1}`) and take the credit line off, so the
	 * pending order is left at full price with nothing held. The shopper sees
	 * the gift card's message. Never throws.
	 *
	 * @param mixed $order Order.
	 */
	public function on_gift_card_checkout_failed( $order ): void {
		if ( ! $order instanceof \WC_Order || $order instanceof \WC_Order_Refund ) {
			return;
		}
		try {
			$held = self::is_held( $order );
			if ( ! $held && self::fee_amount_on_order( $order ) <= 0 ) {
				return; // No credit on this order.
			}
			if ( $held ) {
				$this->release( $order );
				if ( '1' !== (string) $order->get_meta( self::META_RELEASED, true ) ) {
					// Still held (ledger error): keep the line it pays for; cancel releases it.
					\StoreDash_Helpers::log_message( 'Rewards credit release after a gift card failure failed', 'error', array( 'order_id' => $order->get_id() ) );
					return;
				}
			}
			if ( $this->strip_credit_fee( $order ) ) {
				$order->add_order_note( __( 'Gift card could not be reserved, so checkout failed and the rewards credit was removed from this order.', 'storedash' ) );
			}
		} catch ( \Throwable $e ) {
			// Never replace the gift card error the shopper is about to see.
			\StoreDash_Helpers::log_message( 'Rewards credit removal after a gift card failure failed: ' . $e->getMessage(), 'error', array( 'order_id' => $order->get_id() ) );
		}
	}

	// ── Release / re-reserve ──────────────────────────────────────────────

	/**
	 * Classic pay-for-order (`WC_Form_Handler::pay_action`): when an earlier
	 * decline / cancel released the order's credit, hold it again BEFORE the
	 * gateway is charged. Credit gone → error notice, which makes core skip
	 * process_payment (fail-closed); the order itself is left as it is. The
	 * re-reserve in on_status_changed stays for status changes made elsewhere
	 * (merchant, gateway webhook), where payment can no longer be stopped.
	 *
	 * @param mixed $order Order.
	 */
	public function on_before_pay_action( $order ): void {
		if ( ! $order instanceof \WC_Order || $order instanceof \WC_Order_Refund ) {
			return;
		}
		if ( self::fee_amount_on_order( $order ) <= 0 || '1' !== (string) $order->get_meta( self::META_RELEASED, true ) ) {
			return; // No credit on the order, or it is still held.
		}

		try {
			$this->reserve( $order, 'spend:' . $order->get_id(), false, true );
		} catch ( \Throwable $e ) {
			// Never throw: pay_action catches nothing from this hook.
			if ( ! $e instanceof \Exception ) {
				\StoreDash_Helpers::log_message( 'Rewards credit reserve before payment failed: ' . $e->getMessage(), 'error', array( 'order_id' => $order->get_id() ) );
			}
			wc_add_notice( __( 'The rewards credit used on this order is no longer available, so the order cannot be paid right now. Please try again later or place a new order.', 'storedash' ), 'error' );
			return;
		}

		// Held again: make a second decline a real change (pending → failed) that
		// releases. The failed → pending change itself finds the credit held and
		// reserves nothing more.
		if ( $order->has_status( 'failed' ) && '1' !== (string) $order->get_meta( self::META_RELEASED, true ) ) {
			$order->update_status( 'pending' );
		}
	}

	/**
	 * Release credit when an order is cancelled or fails; re-reserve when a
	 * failed order is later paid.
	 *
	 * @param int       $order_id Order id.
	 * @param string    $from     Old status.
	 * @param string    $to       New status.
	 * @param \WC_Order $order    Order.
	 */
	public function on_status_changed( $order_id, $from, $to, $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			$order = wc_get_order( $order_id );
		}
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		if ( in_array( $to, array( 'cancelled', 'failed' ), true ) ) {
			$this->release( $order );
			return;
		}

		// A fully credit-paid order (total 0) can only be refunded for 0, so the
		// money side of Refund_Handler never runs. WooCommerce marks ANY 0-amount
		// refund of such an order as a full refund — also one returning 1 of 3
		// items — and sets Refunded before `woocommerce_order_refunded`. So:
		// refunds with returned items are released per refund by
		// Refund_Handler (item share, release_share()); only a Refunded status
		// with no item refunds (manual whole-order flip) releases what is still
		// held here (audit 2026-12-02 MF-7). Positive totals are left to
		// Refund_Handler::refund_as_credit.
		if ( 'refunded' === $to && (float) $order->get_total() <= 0 ) {
			$settings = Settings::get();
			if ( ! empty( $settings['refund_credit_as_credit'] ) && ! self::has_item_refunds( $order ) ) {
				$this->release( $order );
			}
			return;
		}

		if ( in_array( $from, array( 'cancelled', 'failed' ), true )
			&& in_array( $to, array( 'pending', 'on-hold', 'processing', 'completed' ), true )
			&& '1' === (string) $order->get_meta( self::META_RELEASED, true ) ) {
			$attempt = $this->spend_attempts( $order ) + 1;
			try {
				$this->reserve( $order, 'spend:' . $order->get_id() . ':' . $attempt, false, true );
			} catch ( \Exception $e ) {
				// Re-reserve after a payment retry cannot block the transition; the
				// order note + log tell the merchant to sort it out by hand.
				\StoreDash_Helpers::log_message( 'Rewards credit re-reserve failed after payment retry: ' . $e->getMessage(), 'error', array( 'order_id' => $order->get_id() ) );
			}
		}
	}

	/**
	 * wp-admin: order items were deleted (`WC_AJAX::remove_order_item`).
	 *
	 * @param mixed $item_id       Last removed item id.
	 * @param mixed $item          Last removed item.
	 * @param mixed $changed_stock Stock change result.
	 * @param mixed $order         Order, reloaded and recalculated.
	 */
	public function on_ajax_items_removed( $item_id, $item, $changed_stock, $order ): void {
		$this->resync_after_merchant_edit( $order );
	}

	/**
	 * wp-admin: order items were saved (`wc_save_order_items`; also runs first
	 * on Recalculate).
	 *
	 * @param int $order_id Order id.
	 */
	public function on_saved_order_items( $order_id ): void {
		$this->resync_after_merchant_edit( wc_get_order( $order_id ) );
	}

	/**
	 * WC REST order update that sent fee lines (Storedash's order editor
	 * removes the credit line this way).
	 *
	 * @param mixed                   $order    Order, reloaded after the save.
	 * @param \WP_REST_Request|array $request  Request.
	 * @param bool                    $creating Whether the order was just created.
	 */
	public function on_rest_order_saved( $order, $request, $creating ): void {
		if ( $creating || ! isset( $request['fee_lines'] ) ) {
			return;
		}
		$this->resync_after_merchant_edit( $order );
	}

	/**
	 * A merchant deleted or lowered the credit line: give back what the order no
	 * longer uses. Payment_Fee_Pass cannot see it (no line left, or already the
	 * new amount before totals). A raised line is ignored: an edit never takes
	 * more of the customer's credit. Several of the hooks above can fire for one
	 * edit; after the first, applied == fee line and nothing more is written.
	 *
	 * @param mixed $order Order.
	 */
	protected function resync_after_merchant_edit( $order ): void {
		if ( ! $order instanceof \WC_Order || $order instanceof \WC_Order_Refund || ! self::is_held( $order ) ) {
			return;
		}
		if ( self::fee_amount_on_order( $order ) < (float) $order->get_meta( self::META_APPLIED, true ) - Money::EPSILON ) {
			$this->on_fees_adjusted( $order );
		}
	}

	/**
	 * The credit fee line shrank (Recalculate via Payment_Fee_Pass, or a merchant
	 * edit): release the old spend and re-reserve the new amount so the ledger
	 * matches the fee line.
	 *
	 * @param object $order WC_Order (or WC_Order_Refund — ignored).
	 */
	public function on_fees_adjusted( $order ): void {
		if ( ! $order instanceof \WC_Order || $order instanceof \WC_Order_Refund || $this->is_resyncing ) {
			return;
		}
		if ( ! self::is_held( $order ) ) {
			return; // Nothing held: checkout spends the new amount.
		}
		$target = self::fee_amount_on_order( $order );
		if ( abs( $target - (float) $order->get_meta( self::META_APPLIED, true ) ) <= Money::EPSILON ) {
			return;
		}
		if ( $this->ledger->refunded_as_credit_total( $order->get_id() ) > Money::EPSILON ) {
			return; // Refund credit is tied to the old spend; a re-spend would double-count it.
		}
		if ( (float) $order->get_meta( self::META_RELEASED_PARTIAL, true ) > Money::EPSILON ) {
			return; // Items already returned against the old spend (MF-7): same reason.
		}

		$this->is_resyncing = true;
		try {
			$this->release( $order );
			if ( $target > 0 && '1' === (string) $order->get_meta( self::META_RELEASED, true ) ) {
				$this->reserve( $order, 'spend:' . $order->get_id() . ':' . ( $this->spend_attempts( $order ) + 1 ) );
			} elseif ( $target <= 0 && '1' === (string) $order->get_meta( self::META_RELEASED, true ) ) {
				// No credit pays for this order any more, so none comes off the earn
				// basis. 0, not deleted: storedash-sync puts a missing key back.
				$order->update_meta_data( self::META_APPLIED, wc_format_decimal( 0, wc_get_price_decimals() ) );
				$order->save();
			}
		} catch ( \Exception $e ) {
			\StoreDash_Helpers::log_message( 'Rewards credit re-sync after recalculation failed: ' . $e->getMessage(), 'error', array( 'order_id' => $order->get_id() ) );
		} finally {
			$this->is_resyncing = false;
		}
	}

	/**
	 * HPOS / CPT data store permanent delete.
	 *
	 * @param int         $order_id Order id.
	 * @param object|null $order    Order.
	 */
	public function on_before_delete_order( $order_id, $order = null ): void {
		if ( ! $order instanceof \WC_Order ) {
			$order = wc_get_order( $order_id );
		}
		$this->release_deleted( $order );
	}

	/**
	 * `wp_delete_post()` on a CPT order.
	 *
	 * @param int $post_id Post id.
	 */
	public function on_before_delete_post( $post_id ): void {
		if ( ! function_exists( 'get_post_type' ) || 'shop_order' !== get_post_type( $post_id ) ) {
			return;
		}
		$this->release_deleted( wc_get_order( $post_id ) );
	}

	/**
	 * Release what an unpaid order holds before it is deleted for good. A trashed
	 * order is judged by its status before trash. Both delete hooks can fire for
	 * one order; the second finds the spend already released.
	 *
	 * @param mixed $order Order.
	 */
	protected function release_deleted( $order ): void {
		if ( ! $order instanceof \WC_Order || $order instanceof \WC_Order_Refund ) {
			return;
		}
		$status = (string) $order->get_status();
		if ( 'trash' === $status ) {
			$status = (string) $order->get_meta( '_wp_trash_meta_status', true );
			if ( '' === $status && function_exists( 'get_post_meta' ) ) {
				$status = (string) get_post_meta( $order->get_id(), '_wp_trash_meta_status', true );
			}
			$status = 0 === strpos( $status, 'wc-' ) ? substr( $status, 3 ) : $status;
		}
		if ( ! in_array( $status, self::UNPAID_STATUSES, true ) ) {
			return;
		}
		try {
			$this->release( $order );
		} catch ( \Throwable $e ) {
			\StoreDash_Helpers::log_message( 'Rewards credit release on order delete failed: ' . $e->getMessage(), 'error', array( 'order_id' => $order->get_id() ) );
		}
	}

	/**
	 * Release the credit reserved by an order.
	 *
	 * @param \WC_Order $order Order.
	 */
	protected function release( \WC_Order $order ): void {
		if ( '' === (string) $order->get_meta( self::META_SPEND_ID, true ) ) {
			return;
		}
		if ( '1' === (string) $order->get_meta( self::META_RELEASED, true ) ) {
			return;
		}

		// Part (or all) of the spend may already be back as refund credit
		// (Refund_Handler::refund_as_credit): return at most applied minus that.
		$applied = (float) $order->get_meta( self::META_APPLIED, true );
		$already = $this->ledger->refunded_as_credit_total( $order->get_id() );
		$cap     = null;
		if ( $already > Money::EPSILON ) {
			if ( $already >= $applied - Money::EPSILON ) {
				$order->update_meta_data( self::META_RELEASED, '1' );
				$order->add_order_note( __( 'Rewards credit was already returned to the customer via refund; nothing more to release.', 'storedash' ) );
				$order->save();
				return;
			}
			$cap = $applied - $already;
		}

		$attempt = $this->spend_attempts( $order );
		$idem    = 'release:' . $order->get_id() . ( $attempt > 1 ? ':' . $attempt : '' );
		$result  = $this->ledger->release_order( $order->get_id(), $idem, array( 'user_id' => $order->get_customer_id() ? (int) $order->get_customer_id() : null ), $cap );

		if ( null === $result ) {
			return;
		}
		if ( is_wp_error( $result ) ) {
			\StoreDash_Helpers::log_message( 'Rewards credit release failed: ' . $result->get_error_message(), 'error', array( 'order_id' => $order->get_id() ) );
			return;
		}

		$order->update_meta_data( self::META_RELEASED, '1' );
		$order->add_order_note(
			sprintf(
				/* translators: %s: credit amount */
				__( 'Released %s rewards credit back to the customer.', 'storedash' ),
				wp_strip_all_tags( wc_price( (float) $result['row']->amount, array( 'currency' => $order->get_currency() ) ) )
			)
		);
		$order->save();

		if ( ! empty( $result['created'] ) ) {
			Credit_Webhook::send( 'released', $result['row'], $result['affected'] );
		}
	}

	/**
	 * Give back part of an order's held credit for returned items (fully
	 * credit-paid order, 0-amount refund with line items). Restores at most
	 * what the spend took and has not been given back yet; the spend counts
	 * as released once all of it is back.
	 *
	 * @param \WC_Order $order    Order.
	 * @param float     $amount   Credit to give back (applied × returned item share).
	 * @param string    $idem_key Idempotency key (`release_refund:{refund_id}`).
	 * @return array|null Ledger result, or null when nothing was released.
	 */
	public function release_share( \WC_Order $order, float $amount, string $idem_key ) {
		if ( ! self::is_held( $order ) ) {
			return null;
		}
		$amount = round( $amount, 4 );
		if ( $amount <= Money::EPSILON ) {
			return null;
		}

		$result = $this->ledger->release_order(
			$order->get_id(),
			$idem_key,
			array( 'user_id' => $order->get_customer_id() ? (int) $order->get_customer_id() : null ),
			$amount,
			true
		);
		if ( null === $result ) {
			return null;
		}
		if ( is_wp_error( $result ) ) {
			\StoreDash_Helpers::log_message( 'Rewards credit item-return release failed: ' . $result->get_error_message(), 'error', array( 'order_id' => $order->get_id() ) );
			return null;
		}
		if ( empty( $result['created'] ) ) {
			return $result; // Replay of the same refund: already applied.
		}

		$row      = $result['row'];
		$row_meta = json_decode( (string) $row->meta, true );
		$decimals = wc_get_price_decimals();
		$order->update_meta_data(
			self::META_RELEASED_PARTIAL,
			wc_format_decimal( (float) $order->get_meta( self::META_RELEASED_PARTIAL, true ) + (float) $row->amount, $decimals )
		);
		if ( is_array( $row_meta ) && ! empty( $row_meta['final'] ) ) {
			$order->update_meta_data( self::META_RELEASED, '1' );
		}
		$order->add_order_note(
			sprintf(
				/* translators: %s: credit amount */
				__( 'Released %s rewards credit back to the customer for returned items.', 'storedash' ),
				wp_strip_all_tags( wc_price( (float) $row->amount, array( 'currency' => $order->get_currency() ) ) )
			)
		);
		$order->save();

		Credit_Webhook::send( 'released', $row, $result['affected'] );
		return $result;
	}

	/**
	 * Credit the order's refunds already gave back against its spend: refund
	 * credit (`refund_credit:*`) plus item returns on a fully credit-paid order
	 * (`release_refund:*`, the requested share = the row's meta `cap`).
	 *
	 * @param \WC_Order $order Order.
	 * @return float
	 */
	protected function given_back_total( \WC_Order $order ): float {
		$total = $this->ledger->refunded_as_credit_total( $order->get_id() );
		foreach ( (array) $order->get_refunds() as $refund ) {
			if ( ! is_object( $refund ) ) {
				continue;
			}
			$row = $this->ledger->find_by_idem( 'release_refund:' . $refund->get_id() );
			if ( ! $row ) {
				continue;
			}
			$meta   = json_decode( (string) $row->meta, true );
			$total += is_array( $meta ) && isset( $meta['cap'] ) ? (float) $meta['cap'] : (float) $row->amount;
		}
		return round( $total, 4 );
	}

	/**
	 * Credit this order spent that expired while the order held it, so its
	 * releases could not give it back (`expired_skipped` on the release rows
	 * `release:{order_id}[:n]`, summed over every spend attempt).
	 *
	 * @param \WC_Order $order Order.
	 * @return float
	 */
	protected function expired_while_held( \WC_Order $order ): float {
		$total    = 0.0;
		$attempts = $this->spend_attempts( $order );
		for ( $i = 1; $i <= $attempts; $i++ ) {
			$row = $this->ledger->find_by_idem( 'release:' . $order->get_id() . ( $i > 1 ? ':' . $i : '' ) );
			if ( ! $row ) {
				continue;
			}
			$meta = json_decode( (string) $row->meta, true );
			if ( is_array( $meta ) && isset( $meta['expired_skipped'] ) ) {
				$total += (float) $meta['expired_skipped'];
			}
		}
		return round( $total, 4 );
	}

	/**
	 * Whether any refund of the order returns line items (qty ≠ 0).
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	public static function has_item_refunds( \WC_Order $order ): bool {
		foreach ( (array) $order->get_refunds() as $refund ) {
			if ( ! is_object( $refund ) ) {
				continue;
			}
			foreach ( (array) $refund->get_items( 'line_item' ) as $item ) {
				if ( abs( (float) $item->get_quantity() ) > 0 ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Number of spend attempts recorded for an order (from the idempotency keys).
	 *
	 * @param \WC_Order $order Order.
	 * @return int
	 */
	protected function spend_attempts( \WC_Order $order ): int {
		$n = 0;
		for ( $i = 1; $i <= 20; $i++ ) {
			$key = 'spend:' . $order->get_id() . ( $i > 1 ? ':' . $i : '' );
			if ( ! $this->ledger->find_by_idem( $key ) ) {
				break;
			}
			$n = $i;
		}
		return $n;
	}
}
