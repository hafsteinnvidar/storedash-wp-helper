<?php
/**
 * Card-only order (cash total 0) that was ALSO paid or reduced by something
 * else — Rewards credit, or a discount fee from another plugin. A quantity
 * refund returns the refunded lines' share of the whole order, so the card
 * gets back its part of that share only (the rest belongs to the credit /
 * the discount), never the lines' value measured against the card alone.
 *
 * @package StoreDash\Tests\GiftCard
 */

use PHPUnit\Framework\TestCase;
use StoreDash\GiftCard\Engine\Refund_Handler;

require_once __DIR__ . '/order-doubles.php';
require_once __DIR__ . '/Card_LedgerTest.php';

/**
 * Order double whose get_item() also finds fee lines (like WC_Order::get_item()).
 */
class GC_Fee_Lookup_Test_Order extends GC_Test_Order {
	public function get_item( $item_id ) {
		if ( isset( $this->lines[ $item_id ] ) ) {
			return $this->lines[ $item_id ];
		}
		return $this->fees[ $item_id ] ?? false;
	}
}

/**
 * @covers \StoreDash\GiftCard\Engine\Refund_Handler
 */
class Refund_Card_Only_Other_FeesTest extends TestCase {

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
		unset( $GLOBALS['__test_wc_order'] );
	}

	/**
	 * 2 × 5.000 goods on line 5; the card pays what the other fee lines leave.
	 *
	 * @param int   $order_id   Order id.
	 * @param array $other_fees item id => fee double (not the gift card's).
	 * @return array { order, card }
	 */
	private function order( int $order_id, array $other_fees ): array {
		$order         = new GC_Fee_Lookup_Test_Order();
		$order->id     = $order_id;
		$order->status = 'completed';
		$order->lines  = array( 5 => new GC_Test_Item( 10000, 2 ) );

		$card_pays = 10000.0;
		foreach ( $other_fees as $fee ) {
			$card_pays += $fee->get_total();
		}
		$card = $this->ledger->issue(
			array(
				'initial_amount' => $card_pays,
				'currency'       => 'ISK',
			),
			'issue:manual:o' . $order_id
		)['card'];

		$order->fees  = $other_fees + array( 9 => new GC_Test_Item( -$card_pays, 1, array( '_storedash_gift_card_id' => (string) $card->id ) ) );
		$order->total = 0.0;
		$this->assertIsArray( $this->ledger->spend_order( $order_id, array( $card->id => $card_pays ) ) );
		$this->assertSame( 0.0, $this->balance( $card ) );
		return array( $order, $card );
	}

	private function credit_fee( float $amount ): GC_Test_Item {
		// Tagged like Credit's Spend_Handler::mark_fee_item() does.
		return new GC_Test_Item( -$amount, 1, array( '_storedash_credit_fee' => '1' ) );
	}

	/** Quantity refund of line 5 with zeroed totals (what wp-admin posts on a 0-total order). */
	private function qty_line( int $qty ): GC_Test_Item {
		return new GC_Test_Item( 0, -$qty, array( '_refunded_item_id' => 5 ) );
	}

	/**
	 * Replays wc_create_refund() for an order WooCommerce treats as fully refunded.
	 */
	private function wc_full_refund( GC_Test_Order $order, WC_Order_Refund $refund ): void {
		array_unshift( $order->refunds, $refund );
		$this->handler->on_fully_refunded( $order->id, $refund->id );
		if ( 'refunded' !== $order->status ) {
			$order->status              = 'refunded';
			$GLOBALS['__test_wc_order'] = $refund;
			$this->handler->on_status_refunded( $order );
		}
		$this->handler->on_refund( $order, $refund );
	}

	private function balance( $card ): float {
		return (float) $this->ledger->get_card( $card->id )->balance;
	}

	public function test_credit_plus_card_order_quantity_refund_returns_the_cards_part_of_the_share(): void {
		// 4.000 Rewards credit + 6.000 gift card.
		list( $order, $card ) = $this->order( 1101, array( 6 => $this->credit_fee( 4000 ) ) );

		// 1 of 2 units = half the order: the card paid 6.000 → 3.000 back.
		// (Rewards credit's own handler returns its half, 2.000.)
		$this->wc_full_refund( $order, new WC_Order_Refund( 11011, 0, array( 60 => $this->qty_line( 1 ) ) ) );
		$this->assertSame( 3000.0, $this->balance( $card ), 'the share is of the whole order (10.000), not of what the card paid (6.000)' );

		// The other unit: everything the order still holds.
		$this->wc_full_refund( $order, new WC_Order_Refund( 11012, 0, array( 61 => $this->qty_line( 1 ) ) ) );
		$this->assertSame( 6000.0, $this->balance( $card ) );
		$this->assertSame( 0.0, $this->ledger->order_summary( 1101 )[ $card->id ]['outstanding'] );
	}

	public function test_discount_fee_from_another_plugin_plus_card_quantity_refund_is_pro_rata(): void {
		// 1.000 discount fee (no meta of ours) + 9.000 gift card.
		list( $order, $card ) = $this->order( 1102, array( 6 => new GC_Test_Item( -1000, 1 ) ) );

		$this->wc_full_refund( $order, new WC_Order_Refund( 11021, 0, array( 60 => $this->qty_line( 1 ) ) ) );
		$this->assertSame( 4500.0, $this->balance( $card ) );

		$this->wc_full_refund( $order, new WC_Order_Refund( 11022, 0, array( 61 => $this->qty_line( 1 ) ) ) );
		$this->assertSame( 9000.0, $this->balance( $card ) );
	}

	public function test_refunded_credit_fee_line_is_not_counted_as_returned_goods(): void {
		list( $order, $card ) = $this->order( 1103, array( 6 => $this->credit_fee( 4000 ) ) );

		// 1 unit, plus an amount typed on the Rewards credit fee row.
		$fee_row       = new GC_Test_Item( -2000, 0, array( '_refunded_item_id' => 6, '_storedash_credit_fee' => '1' ) );
		$refund        = new WC_Order_Refund( 11031, 0, array( 60 => $this->qty_line( 1 ) ) );
		$refund->fees  = array( 62 => $fee_row );
		$this->wc_full_refund( $order, $refund );

		$this->assertSame( 3000.0, $this->balance( $card ) );
	}

	public function test_refunded_discount_fee_line_is_not_counted_as_returned_goods(): void {
		list( $order, $card ) = $this->order( 1104, array( 6 => new GC_Test_Item( -1000, 1 ) ) );

		// The refund row of a negative fee carries no meta of ours: its parent fee decides.
		$fee_row      = new GC_Test_Item( -500, 0, array( '_refunded_item_id' => 6 ) );
		$refund       = new WC_Order_Refund( 11041, 0, array( 60 => $this->qty_line( 1 ) ) );
		$refund->fees = array( 62 => $fee_row );
		$this->wc_full_refund( $order, $refund );

		$this->assertSame( 4500.0, $this->balance( $card ) );
	}

	// ── Unchanged: card-only orders with no other reduction ───────────────

	public function test_card_only_order_with_a_positive_fee_is_unchanged(): void {
		// 500 handling fee: the card paid 10.500.
		list( $order, $card ) = $this->order( 7105, array( 6 => new GC_Test_Item( 500, 1 ) ) );

		$this->wc_full_refund( $order, new WC_Order_Refund( 71051, 0, array( 60 => $this->qty_line( 1 ) ) ) );
		$this->assertSame( 5000.0, $this->balance( $card ), '5.000 of 10.500' );

		$this->wc_full_refund( $order, new WC_Order_Refund( 71052, 0, array( 61 => $this->qty_line( 1 ) ) ) );
		$this->assertSame( 10500.0, $this->balance( $card ) );
	}

	public function test_refunded_positive_fee_line_still_counts(): void {
		list( $order, $card ) = $this->order( 1106, array( 6 => new GC_Test_Item( 500, 1 ) ) );

		$fee_row      = new GC_Test_Item( -500, 0, array( '_refunded_item_id' => 6 ) );
		$refund       = new WC_Order_Refund( 11061, 0, array( 60 => $this->qty_line( 1 ) ) );
		$refund->fees = array( 62 => $fee_row );
		$this->wc_full_refund( $order, $refund );

		$this->assertSame( 5500.0, $this->balance( $card ), '(5.000 + 500) of 10.500' );
	}
}
