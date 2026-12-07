<?php
/**
 * Classic checkout resumes a FAILED order without changing its status
 * (WC_Checkout::create_order). The card is spent again on that resume, so the
 * order must leave 'failed' — otherwise a second decline is no status change
 * and nothing releases the money.
 *
 * @package StoreDash\Tests\GiftCard
 */

use PHPUnit\Framework\TestCase;
use StoreDash\GiftCard\Card_Ledger;
use StoreDash\GiftCard\Engine\Reservation;

require_once __DIR__ . '/gift-card-stubs.php';
require_once __DIR__ . '/Card_LedgerTest.php';
require_once __DIR__ . '/Reservation_ReactivateTest.php';

if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $text ) {
		return (string) $text;
	}
}

/**
 * WC_Order double that fires the status-changed hook like WC_Order::set_status():
 * only when the status really changes.
 */
class GC_Resume_Test_Order extends WC_Order {
	/** @var Reservation|null */
	public $reservation = null;
	/** @var string[] "from>to" for every real transition */
	public $transitions = array();

	public function update_status( $status, $note = '', $manual = false ) {
		$from = $this->status;
		parent::update_status( $status, $note );
		if ( $from !== $status ) {
			$this->transitions[] = $from . '>' . $status;
			if ( $this->reservation ) {
				$this->reservation->on_status_changed( $this->id, $from, $status, $this );
			}
		}
		return true;
	}
}

/**
 * @covers \StoreDash\GiftCard\Engine\Reservation
 */
class Reservation_Failed_ResumeTest extends TestCase {

	/** @var Memory_Card_Ledger */
	private $ledger;
	/** @var Reservation */
	private $reservation;
	/** @var object */
	private $card;

	protected function setUp(): void {
		$GLOBALS['__test_price_decimals'] = 0;
		$this->ledger                     = new Memory_Card_Ledger();
		$this->card                       = $this->ledger->issue(
			array(
				'initial_amount' => 10000,
				'currency'       => 'ISK',
			),
			'issue:manual:resume'
		)['card'];
		$this->reservation                = new Reservation( $this->ledger );
	}

	protected function tearDown(): void {
		$GLOBALS['__test_price_decimals'] = 2;
	}

	private function balance(): float {
		return (float) $this->ledger->get_card( $this->card->id )->balance;
	}

	private function rows_of( string $type ): int {
		$count = 0;
		foreach ( $this->ledger->rows as $row ) {
			if ( $type === $row->type ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Order 900: 15000 goods, 5000 paid by the card.
	 */
	private function order( string $status = 'pending' ): GC_Resume_Test_Order {
		$order              = new GC_Resume_Test_Order();
		$order->id          = 900;
		$order->status      = $status;
		$order->goods       = 15000;
		$order->fees        = array( 11 => new Reservation_Test_Fee( -5000, (int) $this->card->id ) );
		$order->reservation = $this->reservation;
		$order->calculate_totals();
		return $order;
	}

	/**
	 * First attempt declined, then the shopper retries on the same cart.
	 */
	private function declined_then_resumed(): GC_Resume_Test_Order {
		$order = $this->order();
		$this->reservation->on_classic_order_processed( 900, array(), $order );
		$this->assertSame( 5000.0, $this->balance(), 'first attempt spends the card' );
		$order->update_status( 'failed' );
		$this->assertSame( 10000.0, $this->balance(), 'first decline releases the card' );

		$this->reservation->on_classic_order_processed( 900, array(), $order );
		return $order;
	}

	public function test_first_attempt_on_a_pending_order_changes_no_status(): void {
		$order = $this->order();
		$this->reservation->on_classic_order_processed( 900, array(), $order );

		$this->assertSame( 5000.0, $this->balance() );
		$this->assertSame( 'pending', $order->status );
		$this->assertSame( array(), $order->transitions );
	}

	public function test_resumed_failed_order_is_spent_once_and_set_to_pending(): void {
		$order = $this->declined_then_resumed();

		$this->assertSame( 'pending', $order->status, 'a resumed failed order holding card money must not stay failed' );
		$this->assertSame( array( 'pending>failed', 'failed>pending' ), $order->transitions );
		$this->assertSame( 5000.0, $this->balance(), 'card spent again, exactly once' );
		$this->assertSame( 2, $this->rows_of( Card_Ledger::TYPE_SPEND ) );
		$this->assertSame( 1, $this->rows_of( Card_Ledger::TYPE_RELEASE ) );
		$this->assertNotNull( $this->ledger->find_by_idem( 'spend:900:' . $this->card->id . ':2' ) );
	}

	public function test_second_decline_after_resume_releases_the_card(): void {
		$order = $this->declined_then_resumed();

		$order->update_status( 'failed' );

		$this->assertSame( 10000.0, $this->balance(), 'failed order still holds gift card money after the second decline' );
		$this->assertSame( 2, $this->rows_of( Card_Ledger::TYPE_SPEND ) );
		$this->assertSame( 2, $this->rows_of( Card_Ledger::TYPE_RELEASE ), 'released once per spend, never twice' );

		// Cancelling the failed order afterwards finds nothing left to release.
		$order->update_status( 'cancelled' );
		$this->assertSame( 10000.0, $this->balance() );
		$this->assertSame( 2, $this->rows_of( Card_Ledger::TYPE_RELEASE ) );
	}

	public function test_payment_after_resume_keeps_the_card_spent_once(): void {
		$order = $this->declined_then_resumed();

		$order->update_status( 'processing' );

		$this->assertSame( 5000.0, $this->balance() );
		$this->assertSame( 2, $this->rows_of( Card_Ledger::TYPE_SPEND ) );
		$this->assertSame( 1, $this->rows_of( Card_Ledger::TYPE_RELEASE ) );
	}

	public function test_abandoned_retry_is_released_when_the_pending_order_is_cancelled(): void {
		// WooCommerce's unpaid-order cleanup only cancels 'pending' orders.
		$order = $this->declined_then_resumed();

		$order->update_status( 'cancelled' );

		$this->assertSame( 10000.0, $this->balance() );
		$this->assertSame( 2, $this->rows_of( Card_Ledger::TYPE_RELEASE ) );
	}

	public function test_third_attempt_after_two_declines_spends_and_releases_again(): void {
		$order = $this->declined_then_resumed();
		$order->update_status( 'failed' );

		$this->reservation->on_classic_order_processed( 900, array(), $order );
		$this->assertSame( 'pending', $order->status );
		$this->assertSame( 5000.0, $this->balance() );
		$this->assertNotNull( $this->ledger->find_by_idem( 'spend:900:' . $this->card->id . ':3' ) );

		$order->update_status( 'failed' );
		$this->assertSame( 10000.0, $this->balance() );
		$this->assertSame( 3, $this->rows_of( Card_Ledger::TYPE_SPEND ) );
		$this->assertSame( 3, $this->rows_of( Card_Ledger::TYPE_RELEASE ) );
	}

	public function test_resume_with_a_short_card_still_fails_checkout_and_stays_failed(): void {
		$order = $this->order();
		$this->reservation->on_classic_order_processed( 900, array(), $order );
		$order->update_status( 'failed' );
		// The card is emptied elsewhere before the retry.
		$this->ledger->move( (int) $this->card->id, -8000, Card_Ledger::TYPE_ADJUST, 'adjust:resume', array( 'note' => 'test' ) );

		$thrown = false;
		try {
			$this->reservation->on_classic_order_processed( 900, array(), $order );
		} catch ( \Exception $e ) {
			$thrown = true;
		}

		$this->assertTrue( $thrown, 'checkout notice' );
		$this->assertSame( 'failed', $order->status );
		$this->assertSame( array( 'pending>failed' ), $order->transitions );
		$this->assertSame( array(), $order->fees, 'card fee line removed' );
		$this->assertSame( 2000.0, $this->balance(), 'card not charged' );
	}

	public function test_failed_order_without_card_fees_keeps_its_status(): void {
		$order       = $this->order( 'failed' );
		$order->fees = array();
		$order->calculate_totals();

		$this->reservation->on_classic_order_processed( 900, array(), $order );

		$this->assertSame( 'failed', $order->status );
		$this->assertSame( array(), $order->transitions );
		$this->assertSame( 10000.0, $this->balance() );
	}
}
