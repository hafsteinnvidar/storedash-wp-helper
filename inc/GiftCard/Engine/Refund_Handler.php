<?php
/**
 * Refunds and gift cards (contract E).
 *
 * `woocommerce_order_refunded` (every surface) has two independent,
 * idempotent effects:
 *
 * 1. Order PAID with gift cards: the card part goes back to the card(s),
 *    pro-rata. The refund amount is the gateway (cash) part, so the cards get
 *    refund × card_paid ÷ cash_total back (a full cash refund returns the
 *    cards in full). Orders paid entirely by card (cash total 0) use the value
 *    of the refunded lines instead (a line refunded by quantity with a zero
 *    amount counts at its paid unit price). `refund:{refund_id}:{card_id}`.
 * 2. Refund of a gift card PURCHASE line: the cards minted for that line lose
 *    the refunded share of their FACE value (coupons may have discounted the
 *    line) (never below 0; what was already spent is noted on the order for
 *    the merchant). `adjust` row, `refund_purchase:{refund_id}:{card_id}`. A
 *    full refund with no line items (order marked Refunded, amount-only full
 *    refund) takes back the face value not yet refunded on every purchase line.
 *    Refund amounts are cash, so a line partly paid by Rewards credit (a
 *    negative fee line) is measured against its cash part; with no cash part
 *    the refunded quantity counts. An order with nothing to refund in cash
 *    (Rewards credit, 100% coupon) that is marked Refunded by hand gets no
 *    WooCommerce refund: the status hook takes the face value back,
 *    `refund_purchase:order-{order}:{card_id}`.
 *    The cards only lose what the customer gets back: with the Rewards credit
 *    setting `refund_credit_as_credit` off, the credit-paid part of a purchase
 *    is never returned, so that share of the face value stays on the cards.
 *
 * Marking an order Refunded also returns whatever the cards still hold on it
 * (`refund:order-{order}:{card}:{n}`, n = spend count). That covers manual
 * status changes (WooCommerce creates no refund when the cash total is 0) and
 * every full refund. A card-only order has no cash to refund, so WooCommerce
 * marks it Refunded on ANY refund, before `woocommerce_order_refunded` fires;
 * when that refund leaves line-item quantity unrefunded, the sweep is skipped
 * and effect 1 returns the refunded lines' share instead.
 *
 * @package StoreDash\GiftCard\Engine
 * @since   1.24.0
 */

namespace StoreDash\GiftCard\Engine;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use StoreDash\Credit\Engine\Spend_Handler;
use StoreDash\Credit\Money;
use StoreDash\Credit\Payment_Fee_Pass;
use StoreDash\Credit\Settings as Credit_Settings;
use StoreDash\GiftCard\Card_Ledger;
use StoreDash\GiftCard\Gift_Card_Webhook;
use StoreDash\GiftCard\Product\Recipient_Fields;

/**
 * Refund flow.
 *
 * @since 1.24.0
 */
class Refund_Handler {

	/**
	 * Card store.
	 *
	 * @var Card_Ledger
	 */
	protected $ledger;

	/**
	 * Order id => refund id whose wc_create_refund() is flipping the order to
	 * Refunded right now (`woocommerce_order_fully_refunded` → status →
	 * `woocommerce_order_refunded`).
	 *
	 * @var array
	 */
	protected $refund_in_progress = array();

	/**
	 * Constructor.
	 *
	 * @param Card_Ledger|null $ledger Card store.
	 */
	public function __construct( $ledger = null ) {
		$this->ledger = $ledger ? $ledger : new Card_Ledger();
	}

	/**
	 * Register hooks.
	 */
	public function register_hooks(): void {
		add_action( 'woocommerce_order_fully_refunded', array( $this, 'on_fully_refunded' ), 10, 2 );
		add_action( 'woocommerce_order_refunded', array( $this, 'on_refund' ), 20, 2 );
		add_action( 'woocommerce_order_status_refunded', array( $this, 'on_status_refunded' ), 20, 1 );
	}

	// ── Pure math ─────────────────────────────────────────────────────────

	/**
	 * Share of the card payment a refund returns (0..1).
	 *
	 * Pure function — unit tested.
	 *
	 * @param float $refund_amount Refund amount (cash).
	 * @param float $cash_total    Order total (cash paid).
	 * @param float $lines_value   Gross value of the refunded lines (card-only orders).
	 * @param float $order_gross   Gross order value before gift cards (card-only orders).
	 * @return float
	 */
	public static function share( float $refund_amount, float $cash_total, float $lines_value, float $order_gross ): float {
		if ( $cash_total > Money::EPSILON ) {
			return max( 0.0, min( 1.0, $refund_amount / $cash_total ) );
		}
		if ( $order_gross > Money::EPSILON ) {
			return max( 0.0, min( 1.0, $lines_value / $order_gross ) );
		}
		return 0.0;
	}

	/**
	 * Split an amount across cards pro-rata to their weights, capped per card.
	 *
	 * Pure function — unit tested. The last card with room absorbs rounding.
	 *
	 * @param float $amount   Amount to split.
	 * @param array $weights  card_id => weight (what the card paid).
	 * @param array $caps     card_id => max returnable.
	 * @param int   $decimals Price decimals.
	 * @return array card_id => amount (> 0 only)
	 */
	public static function distribute( float $amount, array $weights, array $caps, int $decimals ): array {
		$total_weight = array_sum( array_map( 'floatval', $weights ) );
		$amount       = round( min( $amount, array_sum( array_map( 'floatval', $caps ) ) ), $decimals );
		if ( $amount <= 0 || $total_weight <= 0 ) {
			return array();
		}

		$out  = array();
		$left = $amount;
		$ids  = array_keys( $weights );
		$last = end( $ids );
		foreach ( $weights as $card_id => $weight ) {
			$cap   = (float) ( $caps[ $card_id ] ?? 0.0 );
			$share = $card_id === $last ? $left : round( $amount * (float) $weight / $total_weight, $decimals );
			$take  = round( min( $share, $cap, $left ), $decimals );
			if ( $take > 0 ) {
				$out[ $card_id ] = $take;
				$left            = round( $left - $take, $decimals );
			}
		}

		// Rounding / caps left something over: give it to any card with room.
		foreach ( $weights as $card_id => $weight ) {
			if ( $left <= 0 ) {
				break;
			}
			$room = round( (float) ( $caps[ $card_id ] ?? 0.0 ) - ( $out[ $card_id ] ?? 0.0 ), $decimals );
			if ( $room > 0 ) {
				$take            = min( $room, $left );
				$out[ $card_id ] = round( ( $out[ $card_id ] ?? 0.0 ) + $take, $decimals );
				$left            = round( $left - $take, $decimals );
			}
		}

		return $out;
	}

	/**
	 * Card value to take back for a refunded gift card purchase line.
	 *
	 * Pure function — unit tested. Coupons may discount gift card lines, but a
	 * card is always worth its pre-coupon face value, so the refunded share of
	 * what was PAID maps to the same share of the face value (a 10k card bought
	 * for 8k and refunded 8k loses 10k). A line paid 0 (100% coupon) uses the
	 * refunded quantity.
	 *
	 * @param float $refunded_paid Refunded amount on the line (incl. tax).
	 * @param int   $refunded_qty  Refunded quantity.
	 * @param float $line_paid     Line total paid (incl. tax, after coupons).
	 * @param float $line_face     Line subtotal (pre-coupon) = total face value.
	 * @param int   $line_qty      Ordered quantity.
	 * @param int   $decimals      Price decimals.
	 * @return float
	 */
	public static function face_value_refunded( float $refunded_paid, int $refunded_qty, float $line_paid, float $line_face, int $line_qty, int $decimals ): float {
		if ( $line_face <= 0 ) {
			return 0.0;
		}
		if ( $line_paid > Money::EPSILON ) {
			$share = max( 0.0, min( 1.0, $refunded_paid / $line_paid ) );
			return round( $line_face * $share, $decimals );
		}
		if ( $line_qty > 0 && $refunded_qty > 0 ) {
			return round( $line_face * min( 1.0, $refunded_qty / $line_qty ), $decimals );
		}
		return 0.0;
	}

	/**
	 * Take a refunded purchase value off a line's cards, fullest card first.
	 *
	 * Pure function — unit tested.
	 *
	 * @param float $value    Refunded value.
	 * @param array $balances card_id => balance.
	 * @param int   $decimals Price decimals.
	 * @return array { take: card_id => amount, short: float (could not be reclaimed) }
	 */
	public static function reclaim( float $value, array $balances, int $decimals ): array {
		arsort( $balances );
		$left = round( max( 0.0, $value ), $decimals );
		$take = array();
		foreach ( $balances as $card_id => $balance ) {
			if ( $left <= 0 ) {
				break;
			}
			$amount = round( min( (float) $balance, $left ), $decimals );
			if ( $amount > 0 ) {
				$take[ $card_id ] = $amount;
				$left             = round( $left - $amount, $decimals );
			}
		}
		return array(
			'take'  => $take,
			'short' => max( 0.0, $left ),
		);
	}

	// ── Hooks ─────────────────────────────────────────────────────────────

	/**
	 * Refund handler.
	 *
	 * @param int $order_id  Order id.
	 * @param int $refund_id Refund id.
	 */
	public function on_refund( $order_id, $refund_id ): void {
		$order  = wc_get_order( $order_id );
		$refund = wc_get_order( $refund_id );
		if ( ! $order instanceof \WC_Order || ! $refund instanceof \WC_Order_Refund ) {
			return;
		}
		unset( $this->refund_in_progress[ $order->get_id() ] );
		try {
			$this->return_card_payment( $order, $refund );
			$this->reclaim_purchased_cards( $order, $refund );
		} catch ( \Throwable $e ) {
			\StoreDash_Helpers::log_message( 'Gift card refund handling failed: ' . $e->getMessage(), 'error', array( 'order_id' => $order->get_id() ) );
		}
	}

	/**
	 * wc_create_refund() is about to mark the order Refunded for this refund.
	 *
	 * @param int $order_id  Order id.
	 * @param int $refund_id Refund id.
	 */
	public function on_fully_refunded( $order_id, $refund_id ): void {
		$this->refund_in_progress[ (int) $order_id ] = (int) $refund_id;
	}

	/**
	 * Order marked Refunded: return whatever the cards still hold on it.
	 *
	 * @param int $order_id Order id.
	 */
	public function on_status_refunded( $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		// wc_create_refund flips the status (→ here) BEFORE woocommerce_order_refunded,
		// so the refund already exists: pass its id so the ledger row (and the mirror's
		// woo_refund_id) link to it. Manual status changes have no refund → null.
		$manual = ! isset( $this->refund_in_progress[ $order->get_id() ] );
		$refund = null;
		if ( isset( $this->refund_in_progress[ $order->get_id() ] ) ) {
			$refund = wc_get_order( $this->refund_in_progress[ $order->get_id() ] );
		}
		if ( ! $refund instanceof \WC_Order_Refund ) {
			$refunds = $order->get_refunds();
			$refund  = ! empty( $refunds ) && $refunds[0] instanceof \WC_Order_Refund ? $refunds[0] : null;
		} elseif ( $this->is_card_only_partial( $order, $refund ) ) {
			return; // on_refund returns the refunded lines' share.
		}
		$refund_id = $refund ? (int) $refund->get_id() : null;
		$changed   = false;
		foreach ( $this->ledger->order_summary( $order->get_id() ) as $card_id => $totals ) {
			if ( $totals['outstanding'] <= Money::EPSILON ) {
				continue;
			}
			$n   = max( 1, (int) $totals['spends'] );
			$key = 'refund:order-' . $order->get_id() . ':' . (int) $card_id;
			// Rows written before the `:n` suffix: their key is the first spend cycle's.
			if ( 1 === $n && $this->ledger->find_by_idem( $key ) ) {
				continue;
			}
			$changed = $this->refund_to_card( $order, (int) $card_id, (float) $totals['outstanding'], $key . ':' . $n, $refund_id ) || $changed;
		}
		// Manual status change on an order with nothing to refund in cash (paid by
		// Rewards credit or a 100% coupon): WooCommerce creates no refund, so
		// on_refund never runs — the cards the order BOUGHT are taken back here.
		// Item returns were settled per refund (same gate as Rewards credit's
		// release in Spend_Handler::on_status_changed).
		if ( $manual && (float) $order->get_total() <= Money::EPSILON && ! Spend_Handler::has_item_refunds( $order ) ) {
			$changed = $this->reclaim_all_purchases( $order, null, wc_get_price_decimals() ) || $changed;
		}
		if ( $changed ) {
			$order->save();
		}
	}

	/**
	 * Card-only order (no cash) whose refund leaves line-item quantity unrefunded.
	 *
	 * Only such refunds are partial: a full-quantity refund, an amount-only
	 * refund and a manual status change all keep the sweep.
	 *
	 * @param \WC_Order        $order  Order.
	 * @param \WC_Order_Refund $refund The refund being created.
	 * @return bool
	 */
	protected function is_card_only_partial( \WC_Order $order, \WC_Order_Refund $refund ): bool {
		if ( (float) $order->get_total() > Money::EPSILON || empty( $refund->get_items( 'line_item' ) ) ) {
			return false;
		}
		return $this->line_qty_left( $order, $refund ) > 0;
	}

	/**
	 * Line-item quantity not refunded yet, counting $refund once (it may or may
	 * not be in the order's cached refund list yet).
	 *
	 * @param \WC_Order        $order  Order.
	 * @param \WC_Order_Refund $refund Refund.
	 * @return int
	 */
	protected function line_qty_left( \WC_Order $order, \WC_Order_Refund $refund ): int {
		$left = 0;
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$left += (int) $item->get_quantity();
		}
		$refunds = array( $refund );
		foreach ( $order->get_refunds() as $earlier ) {
			if ( $earlier instanceof \WC_Order_Refund && (int) $earlier->get_id() !== (int) $refund->get_id() ) {
				$refunds[] = $earlier;
			}
		}
		foreach ( $refunds as $each ) {
			foreach ( $each->get_items( 'line_item' ) as $refunded ) {
				$left -= abs( (int) $refunded->get_quantity() );
			}
		}
		return max( 0, $left );
	}

	/**
	 * Effect 1: give the card part back.
	 *
	 * @param \WC_Order        $order  Order.
	 * @param \WC_Order_Refund $refund Refund.
	 */
	protected function return_card_payment( \WC_Order $order, \WC_Order_Refund $refund ): void {
		$summary = $this->ledger->order_summary( $order->get_id() );
		$weights = array();
		$caps    = array();
		foreach ( $summary as $card_id => $totals ) {
			$paid = round( $totals['spent'] - $totals['released'], 4 );
			if ( $paid > Money::EPSILON ) {
				$weights[ $card_id ] = $paid;
				$caps[ $card_id ]    = $totals['outstanding'];
			}
		}
		if ( empty( $weights ) ) {
			return;
		}

		$decimals   = wc_get_price_decimals();
		$card_paid  = array_sum( $weights );
		$cash_total = (float) $order->get_total();
		$share      = self::share(
			abs( (float) $refund->get_amount() ),
			$cash_total,
			$cash_total > Money::EPSILON ? 0.0 : $this->refunded_lines_value( $order, $refund ),
			$cash_total > Money::EPSILON ? 0.0 : $cash_total + $card_paid + $this->other_fee_reductions( $order )
		);
		if ( $cash_total <= Money::EPSILON && ! empty( $refund->get_items( 'line_item' ) ) && 0 === $this->line_qty_left( $order, $refund ) ) {
			$share = 1.0; // Last line quantity refunded: whatever is still held, no rounding left over.
		}
		$amount = round( $card_paid * $share, $decimals );
		$split  = self::distribute( $amount, $weights, $caps, $decimals );

		$changed = false;
		foreach ( $split as $card_id => $card_amount ) {
			$changed = $this->refund_to_card( $order, (int) $card_id, (float) $card_amount, 'refund:' . $refund->get_id() . ':' . (int) $card_id, $refund->get_id() ) || $changed;
		}
		if ( $changed ) {
			$order->save();
		}
	}

	/**
	 * Write one `refund` row.
	 *
	 * @param \WC_Order $order     Order.
	 * @param int       $card_id   Card id.
	 * @param float     $amount    Amount.
	 * @param string    $idem_key  Key.
	 * @param int|null  $refund_id Refund id.
	 * @return bool Whether a row was written.
	 */
	protected function refund_to_card( \WC_Order $order, int $card_id, float $amount, string $idem_key, $refund_id ): bool {
		$result = $this->ledger->move(
			$card_id,
			$amount,
			Card_Ledger::TYPE_REFUND,
			$idem_key,
			array(
				'order_id'  => $order->get_id(),
				'refund_id' => $refund_id,
			)
		);
		if ( null === $result ) {
			return false;
		}
		if ( is_wp_error( $result ) ) {
			\StoreDash_Helpers::log_message( 'Gift card refund failed: ' . $result->get_error_message(), 'error', array( 'order_id' => $order->get_id() ) );
			return false;
		}
		if ( empty( $result['created'] ) ) {
			return false;
		}

		$order->add_order_note(
			sprintf(
				/* translators: 1: amount, 2: last 4 characters of the gift card code */
				__( 'Refunded %1$s to gift card ····%2$s.', 'storedash' ),
				wp_strip_all_tags( wc_price( (float) $result['row']->amount, array( 'currency' => $order->get_currency() ) ) ),
				$result['card']->code_last4
			)
		);
		Gift_Card_Webhook::send( 'refunded', $result['card'], $result['row'] );
		return true;
	}

	/**
	 * What reduced a card-only order's total besides the gift cards: Rewards
	 * credit and any other negative (discount) fee line, as positive amounts.
	 *
	 * The gross order value before gift cards is cash + card payment + this, so
	 * the cards only get back their part of a refunded line's share. 0 for an
	 * order with no such fee line.
	 *
	 * @param \WC_Order $order Order.
	 * @return float
	 */
	protected function other_fee_reductions( \WC_Order $order ): float {
		$sum = 0.0;
		foreach ( $order->get_items( 'fee' ) as $fee ) {
			if ( (int) $fee->get_meta( Redemption::FEE_ITEM_META, true ) > 0 ) {
				continue; // Gift card fee: counted as the card payment.
			}
			$gross = (float) $fee->get_total() + (float) $fee->get_total_tax();
			if ( $gross < 0 ) {
				$sum += abs( $gross );
			}
		}
		return $sum;
	}

	/**
	 * Gross value of a refund's lines, excluding gift card / Rewards credit fee
	 * lines and refunds of any other negative (discount) fee line.
	 *
	 * A line refunded by quantity with a zero amount (the only line refund
	 * wp-admin allows on a card-only order when taxes are on) counts at the
	 * original line's paid unit price.
	 *
	 * @param \WC_Order        $order  Order.
	 * @param \WC_Order_Refund $refund Refund.
	 * @return float
	 */
	protected function refunded_lines_value( \WC_Order $order, \WC_Order_Refund $refund ): float {
		$value = 0.0;
		foreach ( $refund->get_items( array( 'line_item', 'shipping', 'fee' ) ) as $item ) {
			if ( Payment_Fee_Pass::is_payment_fee_item( $item ) || $this->refunds_negative_fee( $order, $item ) ) {
				continue;
			}
			$line = abs( (float) $item->get_total() ) + abs( (float) $item->get_total_tax() );
			$qty  = is_callable( array( $item, 'get_quantity' ) ) ? abs( (int) $item->get_quantity() ) : 0;
			if ( $line <= Money::EPSILON && $qty > 0 ) {
				$original = $order->get_item( (int) $item->get_meta( '_refunded_item_id', true ) );
				if ( $original && (int) $original->get_quantity() > 0 ) {
					$line = ( (float) $original->get_total() + (float) $original->get_total_tax() ) / (int) $original->get_quantity() * min( $qty, (int) $original->get_quantity() );
				}
			}
			$value += $line;
		}
		return $value;
	}

	/**
	 * Whether a refund item is the refund of a negative fee line of the order
	 * (a payment or discount, not goods). The refund row itself may carry no
	 * meta of ours, so the parent line (`_refunded_item_id`) decides.
	 *
	 * @param \WC_Order $order Order.
	 * @param object    $item  Refund item.
	 * @return bool
	 */
	protected function refunds_negative_fee( \WC_Order $order, $item ): bool {
		$parent_id = (int) $item->get_meta( '_refunded_item_id', true );
		$parent    = $parent_id > 0 ? $order->get_item( $parent_id ) : null;
		if ( ! $parent || ! is_callable( array( $parent, 'get_total' ) ) ) {
			return false;
		}
		if ( is_callable( array( $parent, 'is_type' ) ) && ! $parent->is_type( 'fee' ) ) {
			return false;
		}
		return (float) $parent->get_total() < 0;
	}

	/**
	 * Effect 2: refund of a gift card purchase line.
	 *
	 * @param \WC_Order        $order  Order.
	 * @param \WC_Order_Refund $refund Refund.
	 */
	protected function reclaim_purchased_cards( \WC_Order $order, \WC_Order_Refund $refund ): void {
		$decimals  = wc_get_price_decimals();
		$handled   = false;
		$has_cards = false;

		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( '' !== (string) $item->get_meta( Recipient_Fields::META_CARD_IDS, true ) ) {
				$has_cards = true;
				break;
			}
		}
		if ( ! $has_cards ) {
			return;
		}

		foreach ( $refund->get_items( 'line_item' ) as $refund_item ) {
			$original_id = (int) $refund_item->get_meta( '_refunded_item_id', true );
			$original    = $original_id ? $order->get_item( $original_id ) : null;
			if ( ! $original ) {
				continue;
			}
			$card_ids = json_decode( (string) $original->get_meta( Recipient_Fields::META_CARD_IDS, true ), true );
			if ( empty( $card_ids ) || ! is_array( $card_ids ) ) {
				continue;
			}
			$value = self::face_value_refunded(
				abs( (float) $refund_item->get_total() ) + abs( (float) $refund_item->get_total_tax() ),
				abs( (int) $refund_item->get_quantity() ),
				$this->line_cash_paid( $order, (float) $original->get_total() + (float) $original->get_total_tax() ),
				(float) $original->get_subtotal(),
				(int) $original->get_quantity(),
				$decimals
			);
			if ( $value <= 0 ) {
				continue;
			}
			$handled = true;

			$this->apply_reclaim( $order, $refund, self::reclaim( $value, $this->card_balances( $card_ids ), $decimals ) );
		}

		if ( ! $handled && empty( $refund->get_items( 'line_item' ) ) && $this->is_fully_refunded( $order ) ) {
			$handled = $this->reclaim_all_purchases( $order, $refund, $decimals );
		}

		if ( $handled ) {
			$order->save();
			return;
		}

		if ( abs( (float) $refund->get_amount() ) > 0 ) {
			$order->add_order_note( __( 'This order contains gift cards, but the refund did not include the gift card lines, so no gift card balance was changed. Adjust the cards in Storedash if needed.', 'storedash' ) );
			$order->save();
		}
	}

	/**
	 * Whether nothing is left to refund on the order.
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	protected function is_fully_refunded( \WC_Order $order ): bool {
		return $order->has_status( 'refunded' ) || (float) $order->get_remaining_refund_amount() <= Money::EPSILON;
	}

	/**
	 * Full refund without line items: every purchase line loses the face value
	 * its earlier line refunds did not already take.
	 *
	 * @param \WC_Order             $order    Order.
	 * @param \WC_Order_Refund|null $refund   Refund (null = order marked Refunded with no refund: every refund is an earlier one).
	 * @param int                   $decimals Price decimals.
	 * @return bool Whether any purchase line had value left to take.
	 */
	protected function reclaim_all_purchases( \WC_Order $order, ?\WC_Order_Refund $refund, int $decimals ): bool {
		$earlier = array();
		foreach ( $order->get_refunds() as $each ) {
			if ( $each instanceof \WC_Order_Refund && ( null === $refund || (int) $each->get_id() !== (int) $refund->get_id() ) ) {
				$earlier[] = $each;
			}
		}

		$handled = false;
		foreach ( $order->get_items( 'line_item' ) as $item_id => $item ) {
			$card_ids = json_decode( (string) $item->get_meta( Recipient_Fields::META_CARD_IDS, true ), true );
			if ( empty( $card_ids ) || ! is_array( $card_ids ) ) {
				continue;
			}
			$face  = (float) $item->get_subtotal();
			$taken = 0.0;
			foreach ( $earlier as $each ) {
				foreach ( $each->get_items( 'line_item' ) as $refund_item ) {
					if ( (int) $refund_item->get_meta( '_refunded_item_id', true ) !== (int) $item_id ) {
						continue;
					}
					$taken += self::face_value_refunded(
						abs( (float) $refund_item->get_total() ) + abs( (float) $refund_item->get_total_tax() ),
						abs( (int) $refund_item->get_quantity() ),
						$this->line_cash_paid( $order, (float) $item->get_total() + (float) $item->get_total_tax() ),
						$face,
						(int) $item->get_quantity(),
						$decimals
					);
				}
			}
			// Never more than the share the customer can get back (credit kept
			// by the store when refund_credit_as_credit is off stays on the card).
			$value = round( $face * ( 1 - $this->kept_payment_share( $order ) ) - $taken, $decimals );
			if ( $value <= 0 ) {
				continue;
			}
			$handled = true;
			$this->apply_reclaim( $order, $refund, self::reclaim( $value, $this->card_balances( $card_ids ), $decimals ) );
		}
		return $handled;
	}

	/**
	 * The part of a purchase line's gross a cash refund is measured against.
	 *
	 * Rewards credit (and gift cards) pay through negative fee lines, so the line
	 * keeps its full total while WooCommerce only refunds cash. When those
	 * payments come back with the cash (gift cards always; Rewards credit with
	 * `refund_credit_as_credit`), a refund is measured against the line's share
	 * of the cash, so refunding all the cash takes the whole face value (0 when
	 * there is no cash → the refunded quantity counts). A payment the customer
	 * never gets back is left out: the refund then only maps to the share it
	 * returns. No such fee line → the gross itself.
	 *
	 * @param \WC_Order $order      Order.
	 * @param float     $line_gross Line total incl. tax, after coupons.
	 * @return float
	 */
	protected function line_cash_paid( \WC_Order $order, float $line_gross ): float {
		$fees = $this->payment_fees( $order );
		if ( $fees['returned'] <= Money::EPSILON ) {
			return $line_gross;
		}
		$cash = max( 0.0, (float) $order->get_total() );
		return $line_gross * $cash / ( $cash + $fees['returned'] );
	}

	/**
	 * Share of the order paid in a way the customer never gets back on a
	 * refund: Rewards credit while `refund_credit_as_credit` is off. 0 otherwise.
	 *
	 * @param \WC_Order $order Order.
	 * @return float 0–1.
	 */
	protected function kept_payment_share( \WC_Order $order ): float {
		$fees = $this->payment_fees( $order );
		if ( $fees['kept'] <= Money::EPSILON ) {
			return 0.0;
		}
		$paid = max( 0.0, (float) $order->get_total() ) + $fees['returned'] + $fees['kept'];
		return $paid > Money::EPSILON ? min( 1.0, $fees['kept'] / $paid ) : 0.0;
	}

	/**
	 * Order payments made through our negative fee lines, as positive amounts:
	 * `returned` comes back on a refund (gift cards; Rewards credit when
	 * `refund_credit_as_credit` is on), `kept` does not.
	 *
	 * @param \WC_Order $order Order.
	 * @return array{returned: float, kept: float}
	 */
	protected function payment_fees( \WC_Order $order ): array {
		$out = array(
			'returned' => 0.0,
			'kept'     => 0.0,
		);
		foreach ( $order->get_items( 'fee' ) as $fee ) {
			if ( ! Payment_Fee_Pass::is_payment_fee_item( $fee ) || (float) $fee->get_total() >= 0 ) {
				continue;
			}
			$is_credit       = '1' === (string) $fee->get_meta( '_storedash_credit_fee', true );
			$bucket          = $is_credit && ! $this->credit_returned_on_refund() ? 'kept' : 'returned';
			$out[ $bucket ] += abs( (float) $fee->get_total() );
		}
		return $out;
	}

	/**
	 * Whether a refund gives the Rewards credit it covers back to the customer.
	 *
	 * @return bool
	 */
	protected function credit_returned_on_refund(): bool {
		$settings = Credit_Settings::get();
		return ! empty( $settings['refund_credit_as_credit'] );
	}

	/**
	 * Current balances of a purchase line's cards.
	 *
	 * @param array $card_ids Card ids.
	 * @return array card_id => balance
	 */
	protected function card_balances( array $card_ids ): array {
		$balances = array();
		foreach ( $card_ids as $card_id ) {
			$card = $this->ledger->get_card( (int) $card_id );
			if ( $card ) {
				$balances[ (int) $card_id ] = (float) $card->balance;
			}
		}
		return $balances;
	}

	/**
	 * Write a reclaim plan (`refund_purchase:{refund_id}:{card_id}`, or
	 * `refund_purchase:order-{order}:{card_id}` when there is no refund) and
	 * note any shortfall.
	 *
	 * @param \WC_Order             $order  Order.
	 * @param \WC_Order_Refund|null $refund Refund (null = order marked Refunded with no refund).
	 * @param array                 $plan   Refund_Handler::reclaim() result.
	 */
	protected function apply_reclaim( \WC_Order $order, ?\WC_Order_Refund $refund, array $plan ): void {
		if ( $refund ) {
			$key_prefix = 'refund_purchase:' . $refund->get_id() . ':';
			$refund_id  = $refund->get_id();
			/* translators: %d: refund id */
			$note = sprintf( __( 'Gift card purchase refunded (refund #%d).', 'storedash' ), $refund->get_id() );
		} else {
			$key_prefix = 'refund_purchase:order-' . $order->get_id() . ':';
			$refund_id  = null;
			$note       = __( 'Gift card purchase refunded (order marked Refunded).', 'storedash' );
		}

		foreach ( $plan['take'] as $card_id => $amount ) {
			$result = $this->ledger->move(
				(int) $card_id,
				-$amount,
				Card_Ledger::TYPE_ADJUST,
				$key_prefix . (int) $card_id,
				array(
					'order_id'  => $order->get_id(),
					'refund_id' => $refund_id,
					'note'      => $note,
				)
			);
			if ( is_array( $result ) && ! empty( $result['created'] ) ) {
				$order->add_order_note(
					sprintf(
						/* translators: 1: amount, 2: last 4 characters of the gift card code */
						__( 'Removed %1$s from gift card ····%2$s after refund.', 'storedash' ),
						wp_strip_all_tags( wc_price( $amount, array( 'currency' => $order->get_currency() ) ) ),
						$result['card']->code_last4
					)
				);
				Gift_Card_Webhook::send( 'adjusted', $result['card'], $result['row'] );
			} elseif ( is_wp_error( $result ) ) {
				\StoreDash_Helpers::log_message( 'Gift card purchase refund failed: ' . $result->get_error_message(), 'error', array( 'order_id' => $order->get_id() ) );
			}
		}

		if ( $plan['short'] > Money::EPSILON ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: amount */
					__( 'Gift card refund: %s had already been spent from the refunded gift card(s) and could not be taken back. Please check this refund.', 'storedash' ),
					wp_strip_all_tags( wc_price( $plan['short'], array( 'currency' => $order->get_currency() ) ) )
				)
			);
		}
	}
}
