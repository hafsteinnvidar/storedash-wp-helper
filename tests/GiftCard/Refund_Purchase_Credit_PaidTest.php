<?php
/**
 * Refund of a gift card PURCHASE that was not (only) paid in cash.
 *
 * Rewards credit pays through a negative fee line, so the purchase line keeps
 * its full total while the refundable cash is smaller (or 0). The purchased
 * cards must still lose the refunded share of their face value:
 *
 * - fully credit-paid (total 0): a 0-amount quantity refund takes the quantity share;
 * - partly credit-paid: a line refunded at its cash part takes the full face;
 * - a 0-total order (credit or 100% coupon) marked Refunded by hand — WooCommerce
 *   creates no refund for it — takes the face value not yet refunded;
 * - with `refund_credit_as_credit` OFF the credit-paid part never comes back to
 *   the customer, so that share of the face value stays on the cards.
 *
 * @package StoreDash\Tests\GiftCard
 */

use PHPUnit\Framework\TestCase;
use StoreDash\GiftCard\Engine\Refund_Handler;

require_once __DIR__ . '/order-doubles.php';
require_once __DIR__ . '/Card_LedgerTest.php';

/**
 * @covers \StoreDash\GiftCard\Engine\Refund_Handler
 */
class Refund_Purchase_Credit_PaidTest extends TestCase {

	/** @var Memory_Card_Ledger */
	private $ledger;
	/** @var Refund_Handler */
	private $handler;

	protected function setUp(): void {
		$GLOBALS['__test_price_decimals'] = 0;
		$this->ledger                     = new Memory_Card_Ledger();
		$this->handler                    = new Refund_Handler( $this->ledger );
	}

	protected function tearDown(): void {
		$GLOBALS['__test_price_decimals'] = 2;
		unset( $GLOBALS['__test_wc_order'], $GLOBALS['__seo_options'][ \StoreDash\Credit\Settings::OPTION ] );
	}

	private function credit_not_returned_on_refund(): void {
		$GLOBALS['__seo_options'][ \StoreDash\Credit\Settings::OPTION ] = array( 'refund_credit_as_credit' => false );
	}

	/**
	 * Order that bought $qty × 10.000 gift cards on line 9 (one card per unit).
	 *
	 * @param int   $order_id   Order id.
	 * @param int   $qty        Cards bought.
	 * @param float $line_total Line total after coupons.
	 * @param float $credit     Rewards credit fee (positive amount), 0 = none.
	 * @return array { order, cards[] }
	 */
	private function purchase( int $order_id, int $qty, float $line_total, float $credit ): array {
		$cards = array();
		$ids   = array();
		for ( $unit = 1; $unit <= $qty; $unit++ ) {
			$card    = $this->ledger->issue(
				array(
					'initial_amount' => 10000,
					'currency'       => 'ISK',
					'order_item_id'  => 9,
					'unit_index'     => $unit,
				),
				'issue:9:' . $unit . ':' . $order_id
			)['card'];
			$cards[] = $card;
			$ids[]   = (int) $card->id;
		}

		$order         = new GC_Test_Order();
		$order->id     = $order_id;
		$order->status = 'completed';
		$order->lines  = array( 9 => new GC_Test_Item( $line_total, $qty, array( '_storedash_gc_card_ids' => wp_json_encode( $ids ) ), 10000 * $qty ) );
		// The Rewards credit fee line, tagged like Spend_Handler::mark_fee_item() does.
		$order->fees             = $credit > 0 ? array( 7 => new GC_Test_Item( -$credit, 1, array( '_storedash_credit_fee' => '1' ) ) ) : array();
		$order->total            = $line_total - $credit;
		$order->remaining_refund = $order->total;
		return array( $order, $cards );
	}

	private function line_refund( float $amount, int $qty ): GC_Test_Item {
		return new GC_Test_Item( -$amount, -$qty, array( '_refunded_item_id' => 9 ) );
	}

	/**
	 * Replays wc_create_refund() for a refund WooCommerce treats as full.
	 */
	private function wc_full_refund( GC_Test_Order $order, WC_Order_Refund $refund ): void {
		array_unshift( $order->refunds, $refund );
		$order->remaining_refund = max( 0.0, $order->remaining_refund - $refund->amount );
		$this->handler->on_fully_refunded( $order->id, $refund->id );
		if ( 'refunded' !== $order->status ) {
			$order->status              = 'refunded';
			$GLOBALS['__test_wc_order'] = $refund;
			$this->handler->on_status_refunded( $order );
		}
		$this->handler->on_refund( $order, $refund );
	}

	/**
	 * Replays wc_create_refund() for a partial refund (no status change).
	 */
	private function wc_partial_refund( GC_Test_Order $order, WC_Order_Refund $refund ): void {
		array_unshift( $order->refunds, $refund );
		$order->remaining_refund = max( 0.0, $order->remaining_refund - $refund->amount );
		$this->handler->on_refund( $order, $refund );
	}

	private function balance( $card ): float {
		return (float) $this->ledger->get_card( $card->id )->balance;
	}

	// ── Fully credit-paid (total 0) ───────────────────────────────────────

	public function test_fully_credit_paid_purchase_zero_amount_quantity_refund_takes_the_face_back(): void {
		list( $order, $cards ) = $this->purchase( 501, 1, 10000, 10000 );

		$this->wc_full_refund( $order, new WC_Order_Refund( 5011, 0, array( 70 => $this->line_refund( 0, 1 ) ) ) );

		$this->assertSame( 0.0, $this->balance( $cards[0] ), 'credit-paid card still live after its unit was refunded' );
		$this->assertNotNull( $this->ledger->find_by_idem( 'refund_purchase:5011:' . $cards[0]->id ) );
	}

	public function test_fully_credit_paid_purchase_refunding_one_of_two_units_takes_one_card(): void {
		list( $order, $cards ) = $this->purchase( 502, 2, 20000, 20000 );

		// WooCommerce marks a 0-total order Refunded on any 0-amount refund.
		$this->wc_full_refund( $order, new WC_Order_Refund( 5021, 0, array( 70 => $this->line_refund( 0, 1 ) ) ) );
		$this->assertSame( 10000.0, $this->balance( $cards[0] ) + $this->balance( $cards[1] ), 'one unit refunded = one card taken' );

		$this->wc_full_refund( $order, new WC_Order_Refund( 5022, 0, array( 71 => $this->line_refund( 0, 1 ) ) ) );
		$this->assertSame( 0.0, $this->balance( $cards[0] ) + $this->balance( $cards[1] ) );
		$this->assertStringNotContainsString( 'had already been spent', implode( ' | ', $order->notes ) );
	}

	// ── Partly credit-paid (cash > 0) ─────────────────────────────────────

	public function test_partly_credit_paid_purchase_refunded_at_its_cash_part_takes_the_full_face(): void {
		// 10.000 card: 4.000 cash + 6.000 credit. WooCommerce caps the refund at 4.000.
		list( $order, $cards ) = $this->purchase( 503, 1, 10000, 6000 );

		$this->wc_full_refund( $order, new WC_Order_Refund( 5031, 4000, array( 70 => $this->line_refund( 4000, 1 ) ) ) );

		$this->assertSame( 0.0, $this->balance( $cards[0] ), 'credit part of the face value left on the card' );
	}

	public function test_partly_credit_paid_purchase_half_the_cash_refunded_takes_half_the_face(): void {
		list( $order, $cards ) = $this->purchase( 504, 1, 10000, 6000 );

		$this->wc_partial_refund( $order, new WC_Order_Refund( 5041, 2000, array( 70 => $this->line_refund( 2000, 0 ) ) ) );

		$this->assertSame( 5000.0, $this->balance( $cards[0] ) );
	}

	public function test_full_refund_after_a_line_refund_counts_the_earlier_refund_on_the_same_basis(): void {
		// 2 × 10.000: 8.000 cash + 12.000 credit.
		list( $order, $cards ) = $this->purchase( 505, 2, 20000, 12000 );

		// One unit at its cash part (4.000) → one card's face.
		$this->wc_partial_refund( $order, new WC_Order_Refund( 5051, 4000, array( 70 => $this->line_refund( 4000, 1 ) ) ) );
		$this->assertSame( 10000.0, $this->balance( $cards[0] ) + $this->balance( $cards[1] ) );

		// The rest as an amount-only full refund → exactly the face value left.
		$notes = count( $order->notes );
		$this->wc_full_refund( $order, new WC_Order_Refund( 5052, 4000, array() ) );
		$this->assertSame( 0.0, $this->balance( $cards[0] ) + $this->balance( $cards[1] ) );
		$this->assertStringNotContainsString( 'had already been spent', implode( ' | ', array_slice( $order->notes, $notes ) ), 'nothing counted twice' );
	}

	// ── 0-total order marked Refunded by hand ─────────────────────────────

	public function test_credit_paid_order_marked_refunded_by_hand_reclaims_the_cards(): void {
		list( $order, $cards ) = $this->purchase( 506, 2, 20000, 20000 );
		$this->ledger->spend_order( 999, array( $cards[0]->id => 3000 ) ); // Partly spent elsewhere.

		// wc_order_fully_refunded(): nothing to refund → no refund, no woocommerce_order_refunded.
		$order->status = 'refunded';
		$this->handler->on_status_refunded( $order );

		$this->assertSame( 0.0, $this->balance( $cards[0] ), 'manual Refunded left the card spendable' );
		$this->assertSame( 0.0, $this->balance( $cards[1] ) );
		$row = $this->ledger->find_by_idem( 'refund_purchase:order-506:' . $cards[1]->id );
		$this->assertNotNull( $row );
		$this->assertNull( $row->refund_id, 'no WooCommerce refund exists' );
		$this->assertSame( 506, (int) $row->order_id );
		$this->assertStringContainsString( '$3,000.00 had already been spent', implode( ' | ', $order->notes ) );
		$this->assertGreaterThan( 0, $order->saves );

		// Status hook replayed: nothing moves.
		$rows = count( $this->ledger->rows );
		$this->handler->on_status_refunded( $order );
		$this->assertCount( $rows, $this->ledger->rows, 'idempotent' );
	}

	public function test_full_coupon_order_marked_refunded_by_hand_reclaims_the_card(): void {
		// 100% coupon: line total 0, face 10.000, no fee line.
		list( $order, $cards ) = $this->purchase( 507, 1, 0, 0 );

		$order->status = 'refunded';
		$this->handler->on_status_refunded( $order );

		$this->assertSame( 0.0, $this->balance( $cards[0] ) );
	}

	public function test_manual_refunded_after_item_refunds_takes_nothing_more(): void {
		// 100% coupon, 1 of 2 units returned (free items keep the order partially refunded).
		list( $order, $cards ) = $this->purchase( 508, 2, 0, 0 );
		$this->wc_partial_refund( $order, new WC_Order_Refund( 5081, 0, array( 70 => $this->line_refund( 0, 1 ) ) ) );
		$this->assertSame( 10000.0, $this->balance( $cards[0] ) + $this->balance( $cards[1] ) );

		// Item returns are settled per refund; the status flip does not sweep the rest.
		$rows          = count( $this->ledger->rows );
		$order->status = 'refunded';
		$this->handler->on_status_refunded( $order );

		$this->assertCount( $rows, $this->ledger->rows );
		$this->assertSame( 10000.0, $this->balance( $cards[0] ) + $this->balance( $cards[1] ) );
	}

	// ── refund_credit_as_credit OFF: the credit part is the customer's loss ──

	public function test_credit_not_returned_full_cash_refund_leaves_the_credit_paid_share_on_the_card(): void {
		$this->credit_not_returned_on_refund();
		// 10.000 card: 4.000 cash + 6.000 credit. The customer gets 4.000 back.
		list( $order, $cards ) = $this->purchase( 521, 1, 10000, 6000 );

		$this->wc_full_refund( $order, new WC_Order_Refund( 5211, 4000, array( 70 => $this->line_refund( 4000, 1 ) ) ) );

		$this->assertSame( 6000.0, $this->balance( $cards[0] ), 'took back more than the customer got back' );
	}

	public function test_credit_not_returned_partial_cash_refund_takes_the_same_amount_of_face(): void {
		$this->credit_not_returned_on_refund();
		list( $order, $cards ) = $this->purchase( 522, 1, 10000, 6000 );

		$this->wc_partial_refund( $order, new WC_Order_Refund( 5221, 2000, array( 70 => $this->line_refund( 2000, 0 ) ) ) );

		$this->assertSame( 8000.0, $this->balance( $cards[0] ) );
	}

	public function test_credit_not_returned_amount_only_full_refund_takes_the_cash_share_only(): void {
		$this->credit_not_returned_on_refund();
		// 2 × 10.000: 8.000 cash + 12.000 credit → at most 8.000 of face comes back.
		list( $order, $cards ) = $this->purchase( 523, 2, 20000, 12000 );

		$this->wc_partial_refund( $order, new WC_Order_Refund( 5231, 2000, array( 70 => $this->line_refund( 2000, 0 ) ) ) );
		$this->wc_full_refund( $order, new WC_Order_Refund( 5232, 6000, array() ) );

		$this->assertSame( 12000.0, $this->balance( $cards[0] ) + $this->balance( $cards[1] ) );
		$this->assertStringNotContainsString( 'had already been spent', implode( ' | ', $order->notes ) );
	}

	public function test_credit_not_returned_fully_credit_paid_purchase_keeps_its_cards(): void {
		$this->credit_not_returned_on_refund();
		list( $order, $cards ) = $this->purchase( 524, 2, 20000, 20000 );

		// A 0-amount quantity refund returns nothing to the customer…
		$this->wc_partial_refund( $order, new WC_Order_Refund( 5241, 0, array( 70 => $this->line_refund( 0, 1 ) ) ) );
		$this->assertSame( 20000.0, $this->balance( $cards[0] ) + $this->balance( $cards[1] ) );

		// …and neither does marking the order Refunded by hand.
		$order->status = 'refunded';
		$this->handler->on_status_refunded( $order );
		$this->assertSame( 20000.0, $this->balance( $cards[0] ) + $this->balance( $cards[1] ) );
	}

	public function test_credit_not_returned_changes_nothing_without_credit(): void {
		$this->credit_not_returned_on_refund();
		// 100% coupon: nothing paid, nothing kept → manual Refunded still voids the card.
		list( $order, $cards ) = $this->purchase( 525, 1, 0, 0 );

		$order->status = 'refunded';
		$this->handler->on_status_refunded( $order );

		$this->assertSame( 0.0, $this->balance( $cards[0] ) );
	}

	// ── Cash orders: unchanged ────────────────────────────────────────────

	public function test_cash_order_quantity_only_zero_amount_refund_takes_nothing(): void {
		list( $order, $cards ) = $this->purchase( 509, 2, 20000, 0 );

		$this->wc_partial_refund( $order, new WC_Order_Refund( 5091, 0, array( 70 => $this->line_refund( 0, 1 ) ) ) );

		$this->assertSame( 10000.0, $this->balance( $cards[0] ) );
		$this->assertSame( 10000.0, $this->balance( $cards[1] ) );
	}

	public function test_cash_order_line_refund_is_pro_rata_to_the_line_total(): void {
		// Coupon: 2 × 10.000 bought for 16.000 cash; 4.000 of the line refunded = a quarter of the face.
		list( $order, $cards ) = $this->purchase( 510, 2, 16000, 0 );

		$this->wc_partial_refund( $order, new WC_Order_Refund( 5101, 4000, array( 70 => $this->line_refund( 4000, 0 ) ) ) );

		$this->assertSame( 15000.0, $this->balance( $cards[0] ) + $this->balance( $cards[1] ) );
	}

	public function test_cash_order_marked_refunded_status_hook_alone_takes_nothing(): void {
		// WooCommerce creates the full refund itself (on_refund reclaims there);
		// the status hook must not reclaim a second time under another key.
		list( $order, $cards ) = $this->purchase( 511, 1, 10000, 0 );

		$order->status = 'refunded';
		$this->handler->on_status_refunded( $order );

		$this->assertSame( 10000.0, $this->balance( $cards[0] ) );
	}
}
