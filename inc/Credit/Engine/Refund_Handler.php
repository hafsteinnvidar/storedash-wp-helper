<?php
/**
 * Claw back earned credit and return spent credit on refunds.
 *
 * `woocommerce_order_refunded` fires for full and partial refunds from every
 * surface (admin, wc/v3, Storedash). Two independent, idempotent effects:
 *
 * 1. Earned credit is reversed pro-rata (refund ÷ order total × earned), capped
 *    at what is still unspent on the earn row.   idem `reverse:{refund_id}`
 * 2. If the order was (partly) paid with credit and `refund_credit_as_credit`
 *    is on, the credit-covered share of the refund comes back as a new
 *    credit-holding row (type `reverse`, positive, original expiry), minus
 *    credit whose earning order was itself refunded or cancelled meanwhile.
 *                                                idem `refund_credit:{refund_id}`
 *
 * An order that earned credit and is then cancelled or fails (a lost payment
 * dispute) has what is still unspent on its earn row reversed
 * (`woocommerce_order_status_{cancelled|failed}`). idem `reverse_cancel:{order_id}:{n}`
 *
 * A fully credit-paid order (total 0) can only get 0-amount refunds. When such
 * a refund returns line items and `refund_credit_as_credit` is on, the
 * returned items' share of the spent credit goes back (Spend_Handler::release_share).
 *                                                idem `release_refund:{refund_id}`
 *
 * Deleting a refund undoes none of this: the order gets a warning note.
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
use StoreDash\Credit\Settings;

/**
 * Refund flow.
 *
 * @since 1.17.0
 */
class Refund_Handler {

	/**
	 * Ledger.
	 *
	 * @var Ledger
	 */
	protected $ledger;

	/**
	 * Spend handler (releases credit for returned items).
	 *
	 * @var Spend_Handler|null
	 */
	protected $spend;

	/**
	 * Constructor.
	 *
	 * @param Ledger|null        $ledger Ledger.
	 * @param Spend_Handler|null $spend  Spend handler (lazily created when null).
	 */
	public function __construct( $ledger = null, $spend = null ) {
		$this->ledger = $ledger ? $ledger : new Ledger();
		$this->spend  = $spend;
	}

	/**
	 * Spend handler.
	 *
	 * @return Spend_Handler
	 */
	protected function spend(): Spend_Handler {
		if ( ! $this->spend ) {
			$this->spend = new Spend_Handler( $this->ledger, new Eligibility() );
		}
		return $this->spend;
	}

	/**
	 * Register hooks.
	 */
	public function register_hooks(): void {
		add_action( 'woocommerce_order_refunded', array( $this, 'on_refund' ), 20, 2 );
		add_action( 'woocommerce_order_status_cancelled', array( $this, 'on_cancelled' ), 20, 1 );
		// A paid order can fail later (a lost dispute). A declined checkout never
		// earned, so the handler leaves it alone.
		add_action( 'woocommerce_order_status_failed', array( $this, 'on_cancelled' ), 20, 1 );
		add_action( 'woocommerce_order_status_refunded', array( $this, 'on_status_refunded' ), 20, 1 );
		// Refund deleted in wp-admin / through wc/v3: each fires only its own hook.
		add_action( 'woocommerce_refund_deleted', array( $this, 'on_refund_deleted' ), 20, 2 );
		add_action( 'woocommerce_rest_delete_shop_order_refund_object', array( $this, 'on_rest_refund_deleted' ), 20, 3 );
	}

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

		$settings    = Settings::get();
		$decimals    = wc_get_price_decimals();
		$refund_amt  = abs( (float) $refund->get_amount() );
		$order_total = (float) $order->get_total();
		if ( $refund_amt <= 0 ) {
			// Fully credit-paid order: the returned items' share of the earned
			// credit is reversed (CI-5) and, with refund_credit_as_credit, their
			// share of the spent credit comes back (MF-7) — per refund.
			if ( $order_total <= 0 ) {
				$share = self::item_share( $order, $refund );
				if ( $share > 0 ) {
					$this->reverse_earned_share( $order, $refund, $share, $decimals );
				}
				if ( ! empty( $settings['refund_credit_as_credit'] ) ) {
					$this->release_returned_items( $order, $refund, $decimals );
				}
			}
			return;
		}

		$share = self::share( $refund_amt, $order_total );

		$this->reverse_earned( $order, $refund, $share, $decimals );

		if ( ! empty( $settings['refund_credit_as_credit'] ) ) {
			$this->refund_as_credit( $order, $refund, $share, $decimals );
		}
	}

	/**
	 * Release the returned items' share of the credit a fully credit-paid order spent.
	 *
	 * @param \WC_Order        $order    Order (total 0).
	 * @param \WC_Order_Refund $refund   0-amount refund.
	 * @param int              $decimals Price decimals.
	 */
	protected function release_returned_items( \WC_Order $order, \WC_Order_Refund $refund, int $decimals ): void {
		$applied = (float) $order->get_meta( Spend_Handler::META_APPLIED, true );
		if ( $applied <= 0 || '' === (string) $order->get_meta( Spend_Handler::META_SPEND_ID, true ) ) {
			return;
		}
		$share = self::item_share( $order, $refund );
		if ( $share <= 0 ) {
			return;
		}
		// Round the running total, not each refund on its own, so the parts add up
		// to exactly what was applied once everything is back (CI-23).
		$before = 0.0;
		foreach ( (array) $order->get_refunds() as $other ) {
			if ( is_object( $other ) && (int) $other->get_id() < (int) $refund->get_id() ) {
				$before += self::item_share( $order, $other );
			}
		}
		$until  = Money::round( $applied * min( 1.0, round( $before + $share, 8 ) ), 'nearest', $decimals );
		$amount = $until - Money::round( $applied * min( 1.0, round( $before, 8 ) ), 'nearest', $decimals );
		$this->spend()->release_share( $order, $amount, 'release_refund:' . $refund->get_id() );
	}

	/**
	 * Share of the order's goods a refund returns (0..1): Σ(|qty| × parent line
	 * subtotal ÷ parent qty) ÷ Σ line subtotals. Only line items count
	 * (shipping / fee lines are ignored); the parent line is the refund item's
	 * `_refunded_item_id`.
	 *
	 * @param \WC_Order        $order  Order.
	 * @param \WC_Order_Refund $refund Refund.
	 * @return float
	 */
	public static function item_share( $order, $refund ): float {
		$total = 0.0;
		foreach ( (array) $order->get_items( 'line_item' ) as $line ) {
			$total += max( 0.0, (float) $line->get_subtotal() );
		}
		if ( $total <= 0 ) {
			return 0.0;
		}

		$returned = 0.0;
		foreach ( (array) $refund->get_items( 'line_item' ) as $item ) {
			$qty = abs( (float) $item->get_quantity() );
			if ( $qty <= 0 ) {
				continue;
			}
			$parent = $order->get_item( (int) $item->get_meta( '_refunded_item_id', true ) );
			if ( ! $parent ) {
				continue;
			}
			$parent_qty = abs( (float) $parent->get_quantity() );
			if ( $parent_qty <= 0 ) {
				continue;
			}
			$returned += min( $qty, $parent_qty ) * max( 0.0, (float) $parent->get_subtotal() ) / $parent_qty;
		}

		return max( 0.0, min( 1.0, $returned / $total ) );
	}

	/**
	 * Proportion of the order a refund represents (0..1).
	 *
	 * Pure function — unit tested.
	 *
	 * @param float $refund_amount Refund amount.
	 * @param float $order_total   Order total (cash paid).
	 * @return float
	 */
	public static function share( float $refund_amount, float $order_total ): float {
		if ( $order_total <= 0 ) {
			return 1.0;
		}
		return max( 0.0, min( 1.0, $refund_amount / $order_total ) );
	}

	/**
	 * Claw back the pro-rata part of the credit earned on the order.
	 *
	 * @param \WC_Order        $order    Order.
	 * @param \WC_Order_Refund $refund   Refund.
	 * @param float            $share    Refund share (0..1).
	 * @param int              $decimals Price decimals.
	 */
	protected function reverse_earned( \WC_Order $order, \WC_Order_Refund $refund, float $share, int $decimals ): void {
		$earned  = (float) $order->get_meta( Earn_Handler::META_EARNED, true );
		$earn_id = (int) $order->get_meta( Earn_Handler::META_EARNED_ID, true );
		if ( $earned <= 0 || $earn_id <= 0 ) {
			return;
		}

		// Refunds made before the earn were already left out of its basis, so
		// pro-rate against what was still unrefunded then. No meta (earned
		// before this was recorded) → base = order total → $share, as before.
		$base       = (float) $order->get_total() - (float) $order->get_meta( Earn_Handler::META_EARNED_REFUNDED_BASE, true );
		$earn_share = $base > 0 ? self::share( abs( (float) $refund->get_amount() ), $base ) : $share;

		$this->write_reverse( $order, $earn_id, Money::round( $earned * $earn_share, 'nearest', $decimals ), 'reverse:' . $refund->get_id(), $refund->get_id() );
	}

	/**
	 * Fully credit-paid order (total 0), 0-amount refund returning items:
	 * reverse the returned items' share of the earned credit. Same idem as a
	 * money refund (`reverse:{refund_id}`), so cancel accounting counts it.
	 *
	 * @param \WC_Order        $order    Order (total 0).
	 * @param \WC_Order_Refund $refund   Refund.
	 * @param float            $share    Returned item share (0..1).
	 * @param int              $decimals Price decimals.
	 */
	protected function reverse_earned_share( \WC_Order $order, \WC_Order_Refund $refund, float $share, int $decimals ): void {
		$earned  = (float) $order->get_meta( Earn_Handler::META_EARNED, true );
		$earn_id = (int) $order->get_meta( Earn_Handler::META_EARNED_ID, true );
		if ( $earned <= 0 || $earn_id <= 0 ) {
			return;
		}
		// Items returned before the earn were already left out of it, so measure
		// this return against the goods that did earn. No meta → all of them.
		$kept = 1 - (float) $order->get_meta( Earn_Handler::META_EARNED_RETURNED_SHARE, true );
		if ( $kept > 0 ) {
			$share = min( 1.0, $share / $kept );
		}
		$this->write_reverse( $order, $earn_id, Money::round( $earned * $share, 'nearest', $decimals ), 'reverse:' . $refund->get_id(), $refund->get_id() );
	}

	/**
	 * Refunded status on a fully credit-paid order (total 0). WooCommerce never
	 * fires a money refund for it, so with no item refunds (manual whole-order
	 * flip) the earned credit is reversed here — what is still unspent on the
	 * earn row (audit 2026-12-02 CI-5). Item returns are handled per refund in
	 * on_refund. Runs whatever `refund_credit_as_credit` says, like on_refund.
	 *
	 * @param int $order_id Order id.
	 */
	public function on_status_refunded( $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || (float) $order->get_total() > 0 ) {
			return;
		}
		$earned  = (float) $order->get_meta( Earn_Handler::META_EARNED, true );
		$earn_id = (int) $order->get_meta( Earn_Handler::META_EARNED_ID, true );
		if ( $earned <= 0 || $earn_id <= 0 || Spend_Handler::has_item_refunds( $order ) ) {
			return;
		}
		$this->write_reverse( $order, $earn_id, $earned, 'reverse_refunded:' . $order->get_id(), null );
	}

	/**
	 * Write an earn reversal (capped by the ledger at what is unspent), with
	 * an order note and the `credit.reversed` webhook when created.
	 *
	 * @param \WC_Order $order     Order.
	 * @param int       $earn_id   Earn row id.
	 * @param float     $amount    Amount to reverse.
	 * @param string    $idem_key  Idempotency key.
	 * @param int|null  $refund_id Refund id (null = status change).
	 */
	protected function write_reverse( \WC_Order $order, int $earn_id, float $amount, string $idem_key, ?int $refund_id ): void {
		if ( $amount <= 0 ) {
			return;
		}
		$args = array(
			'order_id' => $order->get_id(),
			'user_id'  => $order->get_customer_id() ? (int) $order->get_customer_id() : null,
		);
		if ( null !== $refund_id ) {
			$args = array( 'refund_id' => $refund_id ) + $args;
		}

		$result = $this->ledger->reverse_earn( $earn_id, $amount, $idem_key, $args );
		if ( null === $result ) {
			return;
		}
		if ( is_wp_error( $result ) ) {
			\StoreDash_Helpers::log_message( 'Rewards credit reverse failed: ' . $result->get_error_message(), 'error', array( 'order_id' => $order->get_id() ) );
			return;
		}

		if ( ! empty( $result['created'] ) ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: credit amount */
					__( 'Reversed %s rewards credit after refund.', 'storedash' ),
					wp_strip_all_tags( wc_price( abs( (float) $result['row']->amount ), array( 'currency' => $order->get_currency() ) ) )
				)
			);
			Credit_Webhook::send( 'reversed', $result['row'], $result['affected'] );
		}
	}

	/**
	 * Cancel / fail handler: reverse the credit the order earned (what is still
	 * unspent on the earn row; refunds may already have reversed part of it).
	 * Both statuses share the key counter, so failed → cancelled takes nothing twice.
	 *
	 * When nothing the customer kept is left over (no part was spent), the earn
	 * meta is cleared so reopening the order earns again, once, with idem
	 * `earn:{order_id}:{n+1}`. Otherwise the meta stays and a reopen never
	 * re-earns (the customer already used part of the first earn).
	 *
	 * @param int $order_id Order id.
	 */
	public function on_cancelled( $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		$earned  = (float) $order->get_meta( Earn_Handler::META_EARNED, true );
		$earn_id = (int) $order->get_meta( Earn_Handler::META_EARNED_ID, true );
		if ( $earned <= 0 || $earn_id <= 0 ) {
			return;
		}

		$n      = (int) $order->get_meta( Earn_Handler::META_EARN_CANCELS, true ) + 1;
		$result = $this->ledger->reverse_earn(
			$earn_id,
			$earned,
			'reverse_cancel:' . $order->get_id() . ':' . $n,
			array(
				'order_id' => $order->get_id(),
				'user_id'  => $order->get_customer_id() ? (int) $order->get_customer_id() : null,
			)
		);
		if ( is_wp_error( $result ) ) {
			\StoreDash_Helpers::log_message( 'Rewards credit cancel reverse failed: ' . $result->get_error_message(), 'error', array( 'order_id' => $order->get_id() ) );
			return;
		}

		$taken = $result ? abs( (float) $result['row']->amount ) : 0.0;
		$fully = $taken + $this->refund_reversed_total( $order, $earn_id ) >= $earned - 0.0001;
		$order->update_meta_data( Earn_Handler::META_EARN_CANCELS, $n );
		if ( $fully ) {
			$order->delete_meta_data( Earn_Handler::META_EARNED );
			$order->delete_meta_data( Earn_Handler::META_EARNED_ID );
			$order->delete_meta_data( Earn_Handler::META_EARNED_REFUNDED_BASE );
			$order->delete_meta_data( Earn_Handler::META_EARNED_RETURNED_SHARE );
		}

		$created = $result && ! empty( $result['created'] );
		if ( $created ) {
			$order->add_order_note(
				sprintf(
					'failed' === $order->get_status()
						/* translators: %s: credit amount */
						? __( 'Reversed %s rewards credit because the order failed.', 'storedash' )
						/* translators: %s: credit amount */
						: __( 'Reversed %s rewards credit after cancellation.', 'storedash' ),
					wp_strip_all_tags( wc_price( $taken, array( 'currency' => $order->get_currency() ) ) )
				)
			);
			Credit_Webhook::send( 'reversed', $result['row'], $result['affected'] );
		}
		if ( ! $fully && ( $created || 1 === $n ) ) {
			$order->add_order_note( __( 'Rewards credit earned on this order was partly used or has expired, so it is not earned again if the order is reopened.', 'storedash' ) );
		}

		$order->save();
	}

	/**
	 * Earned credit the order's refunds (`reverse:{refund_id}` rows) already
	 * reversed from THIS earn row. Reversals that hit an earlier earn (before a
	 * cancel + reopen) do not count (audit 2026-12-02 CI-4).
	 *
	 * @param \WC_Order $order   Order.
	 * @param int       $earn_id Current earn row id.
	 * @return float
	 */
	protected function refund_reversed_total( \WC_Order $order, int $earn_id ): float {
		$total = 0.0;
		foreach ( $order->get_refunds() as $refund ) {
			$row = $this->ledger->find_by_idem( 'reverse:' . $refund->get_id() );
			if ( ! $row ) {
				continue;
			}
			$meta = json_decode( (string) $row->meta, true );
			// `earn_id` names the earn also when the credit was taken from a refund
			// credit row instead (CI-13); older rows only have `allocated`.
			$ours = is_array( $meta ) && ( isset( $meta['earn_id'] )
				? (int) $meta['earn_id'] === $earn_id
				: isset( $meta['allocated'] ) && is_array( $meta['allocated'] ) && array_key_exists( $earn_id, $meta['allocated'] ) );
			if ( ! $ours ) {
				continue;
			}
			$total += abs( (float) $row->amount );
		}
		return $total;
	}

	/**
	 * Return the credit-covered share of the refund as fresh credit. The ledger
	 * keeps the part whose earning order was refunded / cancelled (CI-13).
	 *
	 * @param \WC_Order        $order    Order.
	 * @param \WC_Order_Refund $refund   Refund.
	 * @param float            $share    Refund share (0..1).
	 * @param int              $decimals Price decimals.
	 */
	protected function refund_as_credit( \WC_Order $order, \WC_Order_Refund $refund, float $share, int $decimals ): void {
		$applied  = (float) $order->get_meta( Spend_Handler::META_APPLIED, true );
		$spend_id = (int) $order->get_meta( Spend_Handler::META_SPEND_ID, true );
		if ( $applied <= 0 || $spend_id <= 0 ) {
			return;
		}
		if ( '1' === (string) $order->get_meta( Spend_Handler::META_RELEASED, true ) ) {
			return; // Credit already went back via release.
		}

		$already = $this->ledger->refunded_as_credit_total( $order->get_id() );
		$amount  = Money::round( $applied * $share, 'nearest', $decimals );
		$amount  = min( $amount, max( 0.0, $applied - $already ) );
		if ( $amount <= 0 ) {
			return;
		}

		$customer_key = Customer_Resolver::key_for_order( $order );
		if ( '' === $customer_key ) {
			return;
		}

		$result = $this->ledger->refund_spend_as_credit(
			$spend_id,
			$amount,
			array(
				'customer_key' => $customer_key,
				'user_id'      => $order->get_customer_id() ? (int) $order->get_customer_id() : null,
				'order_id'     => $order->get_id(),
				'refund_id'    => $refund->get_id(),
				'expires_at'   => $this->original_expiry( $spend_id ),
				'idem_key'     => 'refund_credit:' . $refund->get_id(),
				'meta'         => array( 'refund_of_spend_id' => $spend_id ),
			)
		);

		if ( null === $result ) {
			return; // The spend was released meanwhile: its credit is already back.
		}
		if ( is_wp_error( $result ) ) {
			\StoreDash_Helpers::log_message( 'Rewards credit refund-as-credit failed: ' . $result->get_error_message(), 'error', array( 'order_id' => $order->get_id() ) );
			return;
		}

		if ( ! empty( $result['created'] ) ) {
			$returned = (float) $result['row']->amount;
			$kept     = round( $amount - $returned, 4 );
			if ( $returned > 0 ) {
				$order->add_order_note(
					sprintf(
						/* translators: %s: credit amount */
						__( 'Refunded %s as rewards credit.', 'storedash' ),
						wp_strip_all_tags( wc_price( $returned, array( 'currency' => $order->get_currency() ) ) )
					)
				);
			}
			if ( $kept > Money::EPSILON ) {
				$order->add_order_note(
					sprintf(
						/* translators: %s: credit amount */
						__( '%s rewards credit was not returned: it was earned on an order that has since been refunded or cancelled.', 'storedash' ),
						wp_strip_all_tags( wc_price( $kept, array( 'currency' => $order->get_currency() ) ) )
					)
				);
			}
			Credit_Webhook::send( 'reversed', $result['row'], $result['affected'] );
		}
	}

	/**
	 * Refund deleted through wc/v3 (`DELETE orders/{order_id}/refunds/{id}`).
	 * The object's id is already 0 here, so the ids come from the request.
	 *
	 * @param mixed            $refund   Deleted refund.
	 * @param mixed            $response Response.
	 * @param \WP_REST_Request $request  Request.
	 */
	public function on_rest_refund_deleted( $refund, $response, $request ): void {
		$this->on_refund_deleted( (int) $request['id'], (int) $request['order_id'] );
	}

	/**
	 * A refund was deleted. Its credit changes stay in the ledger, and entering
	 * the refund again (new id) changes the credit again, so tell the merchant
	 * to correct it by hand (audit 2026-12-24 CI-10). No ledger change.
	 *
	 * @param int $refund_id Deleted refund id.
	 * @param int $order_id  Order id.
	 */
	public function on_refund_deleted( $refund_id, $order_id ): void {
		$refund_id = (int) $refund_id;
		$order     = wc_get_order( $order_id );
		if ( $refund_id <= 0 || ! $order instanceof \WC_Order || ! $this->refund_changed_credit( $order, $refund_id ) ) {
			return;
		}
		$order->add_order_note(
			sprintf(
				/* translators: %d: refund id */
				__( 'Refund #%d was deleted, but the rewards credit change it made was not undone. Check the customer\'s rewards credit and correct it by hand (add or deduct credit). Entering the refund again changes the credit again.', 'storedash' ),
				$refund_id
			)
		);
	}

	/**
	 * Whether a refund changed any credit, including a claw-back that found
	 * nothing unspent and is only recorded as owed on the earn row.
	 *
	 * @param \WC_Order $order     Order.
	 * @param int       $refund_id Refund id.
	 * @return bool
	 */
	protected function refund_changed_credit( \WC_Order $order, int $refund_id ): bool {
		foreach ( array( 'reverse:', 'refund_credit:', 'release_refund:' ) as $prefix ) {
			if ( $this->ledger->find_by_idem( $prefix . $refund_id ) ) {
				return true;
			}
		}
		$earn_id = (int) $order->get_meta( Earn_Handler::META_EARNED_ID, true );
		$earn    = $earn_id > 0 ? $this->ledger->get( $earn_id ) : null;
		$meta    = $earn ? json_decode( (string) $earn->meta, true ) : null;
		return is_array( $meta ) && isset( $meta['clawback_keys'][ 'reverse:' . $refund_id ] );
	}

	/**
	 * Expiry to give returned credit: the latest expiry among the earn rows the
	 * spend consumed, or null (never) when any of them never expired.
	 *
	 * @param int $spend_id Spend row id.
	 * @return string|null
	 */
	protected function original_expiry( int $spend_id ) {
		$spend = $this->ledger->get( $spend_id );
		if ( ! $spend || empty( $spend->meta ) ) {
			return null;
		}
		$meta = json_decode( (string) $spend->meta, true );
		if ( empty( $meta['allocated'] ) || ! is_array( $meta['allocated'] ) ) {
			return null;
		}

		$latest = null;
		foreach ( array_keys( $meta['allocated'] ) as $earn_id ) {
			$earn = $this->ledger->get( (int) $earn_id );
			if ( ! $earn || empty( $earn->expires_at ) ) {
				return null;
			}
			if ( null === $latest || $earn->expires_at > $latest ) {
				$latest = (string) $earn->expires_at;
			}
		}

		// Never hand back already-expired credit: fall back to "expires now + 0"
		// would be pointless, so give it the store default instead.
		if ( null !== $latest && $latest <= gmdate( 'Y-m-d H:i:s' ) ) {
			$settings = Settings::get();
			return Earn_Calculator::expires_at( array(), $settings, time() );
		}

		return $latest;
	}
}
