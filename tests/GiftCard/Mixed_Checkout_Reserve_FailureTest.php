<?php
/**
 * An order paid with Rewards credit AND a gift card, where checkout fails.
 *
 * Both modules reserve on the same order-processed actions at priority 10 and
 * credit is registered first. When the credit reserve throws, WordPress stops
 * the action, so the gift card listener never runs: the pending order kept the
 * gift card discount line with no card money held, and could then be paid on
 * order-pay at the discounted price while the card kept its balance.
 *
 * Fix: the credit failure fires `storedash_credit_checkout_reserve_failed`
 * and Reservation takes the card lines off (and gives back anything the
 * order holds). The reverse (card fails after credit held) fires
 * `storedash_gift_card_checkout_reserve_failed` and Spend_Handler releases the
 * credit and takes its line off. Both ways the pending order is left at full
 * price with no discount line and nothing held; a retry reserves again.
 *
 * @package StoreDash\Tests\GiftCard
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Credit\Engine\Spend_Handler;
use StoreDash\Credit\Settings;
use StoreDash\GiftCard\Engine\Reservation;

require_once __DIR__ . '/../Credit/Spend_HandlerTest.php'; // Memory_Ledger, Spend_Test_Order, Spend_Test_Fee, stubs.
require_once __DIR__ . '/Card_LedgerTest.php'; // Memory_Card_Ledger.

if ( ! function_exists( 'add_action' ) ) {
	function add_action( $hook, $callback, $priority = 10, $args = 1 ) {
		$GLOBALS['__mixed_checkout_hooks'][] = array( $hook, $callback, $priority, $args );
	}
}

/**
 * Spend_Handler whose credit-failure action goes straight to listeners.
 */
class Mixed_Test_Spend_Handler extends Spend_Handler {
	/** @var callable[] */
	public $listeners = array();
	public $fired     = 0;

	protected function checkout_reserve_failed( \WC_Order $order ): void {
		++$this->fired;
		foreach ( $this->listeners as $listener ) {
			if ( is_callable( $listener ) ) {
				call_user_func( $listener, $order );
			}
		}
	}
}

/**
 * Reservation whose gift-card-failure action goes straight to listeners.
 */
class Mixed_Test_Reservation extends Reservation {
	/** @var callable[] */
	public $listeners = array();
	public $fired     = 0;

	protected function checkout_reserve_failed( \WC_Order $order ): void {
		++$this->fired;
		foreach ( $this->listeners as $listener ) {
			if ( is_callable( $listener ) ) {
				call_user_func( $listener, $order );
			}
		}
	}
}

/**
 * Order double whose status changes reach both modules, credit first (like
 * the real registration order).
 */
class Mixed_Test_Order extends Spend_Test_Order {
	/** @var Reservation|null */
	public $reservation = null;

	public function update_status( $status, $note = '' ) {
		$from = $this->status;
		parent::update_status( $status, $note );
		if ( $from !== $status && $this->reservation ) {
			$this->reservation->on_status_changed( $this->id, $from, $status, $this );
		}
	}
}

/**
 * @covers \StoreDash\Credit\Engine\Spend_Handler
 * @covers \StoreDash\GiftCard\Engine\Reservation
 */
class Mixed_Checkout_Reserve_FailureTest extends TestCase {

	const KEY = 'shopper@example.com';

	/** @var Memory_Ledger */
	private $credit;
	/** @var Memory_Card_Ledger */
	private $cards;
	/** @var Mixed_Test_Spend_Handler */
	private $spend;
	/** @var Mixed_Test_Reservation */
	private $reservation;
	/** @var object */
	private $card;

	protected function setUp(): void {
		$GLOBALS['__test_price_decimals'] = 0;
		$GLOBALS['sd_test_user_lookup']   = static function ( $field, $user_id ) {
			$user             = new stdClass();
			$user->ID         = (int) $user_id;
			$user->user_email = self::KEY;
			return $user;
		};
		$GLOBALS['__seo_options'][ Settings::OPTION ] = array( 'enabled' => true );

		$this->credit      = new Memory_Ledger();
		$this->cards       = new Memory_Card_Ledger();
		$this->card        = $this->cards->issue(
			array(
				'initial_amount' => 3000,
				'currency'       => 'ISK',
			),
			'issue:manual:mixed'
		)['card'];
		$this->spend       = new Mixed_Test_Spend_Handler( $this->credit, new stdClass() );
		$this->reservation = new Mixed_Test_Reservation( $this->cards );

		$this->spend->listeners[]       = array( $this->reservation, 'on_credit_checkout_failed' );
		$this->reservation->listeners[] = array( $this->spend, 'on_gift_card_checkout_failed' );
	}

	protected function tearDown(): void {
		$GLOBALS['__test_price_decimals'] = 2;
		unset( $GLOBALS['sd_test_user_lookup'], $GLOBALS['__seo_options'][ Settings::OPTION ] );
	}

	/**
	 * Goods 10000; credit fee and/or gift card fee.
	 */
	private function order( int $id, float $credit_fee, float $card_fee, string $status = 'pending' ): Mixed_Test_Order {
		$order              = new Mixed_Test_Order();
		$order->id          = $id;
		$order->customer_id = 5;
		$order->status      = $status;
		$order->lines       = array( 1 => new GC_Test_Item( 10000 ) );
		$order->fees        = array();
		if ( $credit_fee > 0 ) {
			$order->fees[20] = new GC_Test_Item( -$credit_fee, 1, array( Spend_Handler::FEE_ITEM_META => '1' ) );
		}
		if ( $card_fee > 0 ) {
			$order->fees[21] = new Spend_Test_Fee( -$card_fee, 'Gift card', array( '_storedash_gift_card_id' => (int) $this->card->id ) );
		}
		$order->calculate_totals( false );
		$order->handler     = $this->spend;
		$order->reservation = $this->reservation;
		return $order;
	}

	/**
	 * do_action() for an order-processed hook: credit, then gift card; the first
	 * throw stops the rest (WordPress does not catch).
	 *
	 * @return \Exception|null What checkout failed with.
	 */
	private function process( Mixed_Test_Order $order, bool $store_api ): ?\Exception {
		try {
			if ( $store_api ) {
				$this->spend->on_store_api_order_processed( $order );
				$this->reservation->on_store_api_order_processed( $order );
			} else {
				$this->spend->on_classic_order_processed( $order->id, array(), $order );
				$this->reservation->on_classic_order_processed( $order->id, array(), $order );
			}
		} catch ( \Exception $e ) {
			return $e;
		}
		return null;
	}

	/** A retry on the same order: WooCommerce re-adds the cart's fee lines. */
	private function readd_lines( Mixed_Test_Order $order, float $credit_fee, float $card_fee ): void {
		$order->fees = array();
		if ( $credit_fee > 0 ) {
			$order->fees[30] = new GC_Test_Item( -$credit_fee, 1, array( Spend_Handler::FEE_ITEM_META => '1' ) );
		}
		if ( $card_fee > 0 ) {
			$order->fees[31] = new Spend_Test_Fee( -$card_fee, 'Gift card', array( '_storedash_gift_card_id' => (int) $this->card->id ) );
		}
		$order->calculate_totals( false );
	}

	/** The other order that used the card up is cancelled: its hold comes back. */
	private function free_card( int $order_id = 990 ): void {
		$other     = new WC_Order();
		$other->id = $order_id;
		( new Reservation( $this->cards ) )->release_all( $other );
	}

	private function card_balance(): float {
		return (float) $this->cards->get_card( $this->card->id )->balance;
	}

	private function card_held( int $order_id ): float {
		$held = 0.0;
		foreach ( $this->cards->order_summary( $order_id ) as $totals ) {
			$held += (float) $totals['outstanding'];
		}
		return $held;
	}

	private function earn( float $amount ): void {
		$this->credit->add_credit( array( 'customer_key' => self::KEY, 'user_id' => 5, 'idem_key' => 'earn:' . $amount, 'amount' => $amount ) );
	}

	/** Another order takes the shopper's whole credit balance first. */
	private function drain( float $amount ): void {
		$this->credit->consume_for_user( 5, self::KEY, $amount, array( 'idem_key' => 'spend:999', 'type' => 'spend', 'order_id' => 999 ) );
	}

	// ── The bug ─────────────────────────────────────────────────────────

	public function provide_checkouts(): array {
		return array(
			'classic'   => array( false ),
			'store api' => array( true ),
		);
	}

	/**
	 * @dataProvider provide_checkouts
	 */
	public function test_credit_failure_leaves_no_unheld_gift_card_line( bool $store_api ): void {
		$this->earn( 5000 );
		$this->drain( 5000 );
		$order = $this->order( 801, 5000, 3000 );
		$this->assertSame( 2000.0, $order->get_total() );

		$threw = $this->process( $order, $store_api );

		$this->assertNotNull( $threw, 'checkout fails' );
		$this->assertStringContainsString( 'no longer covers', $threw->getMessage(), 'the shopper sees the credit message' );
		$this->assertSame( array(), Reservation::fees_on_order( $order ), 'no gift card line left without a hold' );
		$this->assertSame( 0.0, Spend_Handler::fee_amount_on_order( $order ) );
		$this->assertSame( array(), $order->fees );
		$this->assertSame( 10000.0, $order->get_total(), 'order-pay can only charge the full price' );
		$this->assertSame( 3000.0, $this->card_balance(), 'card untouched' );
		$this->assertSame( 0.0, $this->card_held( 801 ) );
		$this->assertSame( 1, $this->spend->fired );
		$this->assertSame( 0, $this->reservation->fired, 'no ping-pong back into the credit' );
		$this->assertStringContainsString( 'gift card was removed', strtolower( implode( ' | ', $order->notes ) ) );
	}

	public function test_resumed_failed_order_releases_the_card_it_held_again_when_credit_fails(): void {
		$this->earn( 1000 );
		$order = $this->order( 802, 1000, 3000 );

		$this->assertNull( $this->process( $order, false ), 'first try reserves both' );
		$this->assertSame( 0.0, $this->card_balance() );
		$order->update_status( 'failed' ); // Card declined → both released.
		$this->assertSame( 3000.0, $this->card_balance() );
		$this->drain( 1000 ); // Credit spent elsewhere before the retry.

		// WC_Checkout resumes the failed order: credit sets it pending first,
		// which re-spends the card (failed → pending), then credit fails.
		$threw = $this->process( $order, false );

		$this->assertNotNull( $threw );
		$this->assertSame( array(), $order->fees );
		$this->assertSame( 10000.0, $order->get_total() );
		$this->assertSame( 0.0, $this->card_held( 802 ), 'the card hold from the status change is given back' );
		$this->assertSame( 3000.0, $this->card_balance() );
		$this->assertSame( array(), $order->meta[ Reservation::META_APPLIED ], 'no card is applied to this order any more' );
	}

	// ── Unchanged ───────────────────────────────────────────────────────

	/**
	 * @dataProvider provide_checkouts
	 */
	public function test_credit_only_failure_is_unchanged( bool $store_api ): void {
		$order = $this->order( 803, 4000, 0 );

		$threw = $this->process( $order, $store_api );

		$this->assertNotNull( $threw );
		$this->assertSame( array(), $order->fees );
		$this->assertSame( 10000.0, $order->get_total() );
		$this->assertStringNotContainsString( 'gift card', strtolower( implode( ' | ', $order->notes ) ) );
		$this->assertArrayNotHasKey( Reservation::META_APPLIED, $order->meta );
		$this->assertSame( array(), $this->cards->order_summary( 803 ) );
	}

	/**
	 * @dataProvider provide_checkouts
	 */
	public function test_gift_card_only_checkout_is_unchanged( bool $store_api ): void {
		$order = $this->order( 804, 0, 3000 );

		$this->assertNull( $this->process( $order, $store_api ) );

		$this->assertSame( 0, $this->spend->fired, 'no credit on the order: nothing fired' );
		$this->assertCount( 1, Reservation::fees_on_order( $order ) );
		$this->assertSame( 7000.0, $order->get_total() );
		$this->assertSame( 3000.0, $this->card_held( 804 ) );
		$this->assertSame( 0.0, $this->card_balance() );
	}

	/**
	 * @dataProvider provide_checkouts
	 */
	public function test_mixed_checkout_that_succeeds_holds_both( bool $store_api ): void {
		$this->earn( 5000 );
		$order = $this->order( 805, 5000, 3000 );

		$this->assertNull( $this->process( $order, $store_api ) );

		$this->assertSame( 0, $this->spend->fired );
		$this->assertSame( 2000.0, $order->get_total() );
		$this->assertSame( 3000.0, $this->card_held( 805 ) );
		$this->assertSame( 0.0, $this->credit->balance( self::KEY ) );
	}

	// ── Reverse: card fails after credit was held ───────────────────────

	/**
	 * @dataProvider provide_checkouts
	 */
	public function test_gift_card_failure_after_credit_releases_and_removes_the_credit( bool $store_api ): void {
		$this->earn( 5000 );
		$order = $this->order( 806, 5000, 3000 );
		$this->cards->spend_order( 990, array( (int) $this->card->id => 3000 ) ); // Card used up elsewhere.

		$threw = $this->process( $order, $store_api );

		$this->assertNotNull( $threw );
		$this->assertStringContainsString( 'gift card balance has changed', $threw->getMessage(), 'the shopper sees the gift card message' );
		$this->assertSame( 1, $this->reservation->fired );
		$this->assertSame( 0, $this->spend->fired, 'no ping-pong back into the gift card' );
		$this->assertSame( array(), $order->fees, 'no discount line left' );
		$this->assertSame( 10000.0, $order->get_total(), 'full price' );
		$this->assertSame( 5000.0, $this->credit->balance( self::KEY ), 'credit given back' );
		$this->assertSame( '1', $order->meta[ Spend_Handler::META_RELEASED ] );
		$this->assertSame( 0.0, (float) $order->meta[ Spend_Handler::META_APPLIED ] );
		$this->assertNotNull( $this->credit->find_by_idem( 'release:806' ) );
		$this->assertSame( 0.0, $this->card_held( 806 ) );
		$this->assertStringContainsString( 'rewards credit was removed', strtolower( implode( ' | ', $order->notes ) ) );

		$order->update_status( 'cancelled' ); // Abandoned → cancelled later: nothing more to give back.
		$this->assertSame( 5000.0, $this->credit->balance( self::KEY ) );
	}

	/**
	 * WooCommerce reuses the same pending order when the cart hash matches.
	 *
	 * @dataProvider provide_checkouts
	 */
	public function test_retry_on_the_same_order_after_a_card_failure_reserves_both_cleanly( bool $store_api ): void {
		$this->earn( 5000 );
		$order = $this->order( 807, 5000, 3000 );
		$this->cards->spend_order( 990, array( (int) $this->card->id => 3000 ) );
		$this->assertNotNull( $this->process( $order, $store_api ) );

		$this->free_card(); // The card has money again.
		$this->readd_lines( $order, 5000, 3000 );

		$this->assertNull( $this->process( $order, $store_api ), 'retry succeeds' );

		$this->assertNotNull( $this->credit->find_by_idem( 'spend:807:2' ), 'second attempt key, not a replay' );
		$this->assertSame( '0', $order->meta[ Spend_Handler::META_RELEASED ] );
		$this->assertSame( 0.0, $this->credit->balance( self::KEY ) );
		$this->assertSame( 3000.0, $this->card_held( 807 ) );
		$this->assertSame( 2000.0, $order->get_total() );

		$order->update_status( 'failed' ); // A decline on the retry still releases both.
		$this->assertSame( 5000.0, $this->credit->balance( self::KEY ) );
		$this->assertSame( 0.0, $this->card_held( 807 ) );
	}

	/**
	 * @dataProvider provide_checkouts
	 */
	public function test_retry_on_the_same_order_after_a_credit_failure_reserves_both_cleanly( bool $store_api ): void {
		$this->earn( 5000 );
		$this->drain( 5000 );
		$order = $this->order( 808, 5000, 3000 );
		$this->assertNotNull( $this->process( $order, $store_api ) );

		$this->earn( 6000 ); // Shopper has credit again.
		$this->readd_lines( $order, 5000, 3000 );

		$this->assertNull( $this->process( $order, $store_api ) );

		$this->assertNotNull( $this->credit->find_by_idem( 'spend:808' ) );
		$this->assertSame( 1000.0, $this->credit->balance( self::KEY ) );
		$this->assertSame( 3000.0, $this->card_held( 808 ) );
		$this->assertSame( 2000.0, $order->get_total() );
	}

	public function test_gift_card_failure_without_credit_on_the_order_is_unchanged(): void {
		$this->cards->spend_order( 990, array( (int) $this->card->id => 3000 ) );
		$order = $this->order( 809, 0, 3000 );

		$threw = $this->process( $order, false );

		$this->assertNotNull( $threw );
		$this->assertSame( array(), $order->fees );
		$this->assertSame( 10000.0, $order->get_total() );
		$this->assertArrayNotHasKey( Spend_Handler::META_RELEASED, $order->meta );
		$this->assertArrayNotHasKey( Spend_Handler::META_APPLIED, $order->meta );
		$this->assertStringNotContainsString( 'rewards credit', strtolower( implode( ' | ', $order->notes ) ) );
	}

	public function test_card_failure_outside_checkout_fires_nothing(): void {
		$this->earn( 5000 );
		$order = $this->order( 810, 5000, 3000 );
		$this->assertNull( $this->process( $order, false ) );
		$order->update_status( 'cancelled' ); // Both released.
		$this->cards->spend_order( 990, array( (int) $this->card->id => 3000 ) );

		$order->update_status( 'processing' ); // Reopened: card can not pay → note only, on-hold.

		$this->assertSame( 0, $this->reservation->fired, 'status-change re-sync never removes the credit' );
		$this->assertSame( 5000.0, Spend_Handler::fee_amount_on_order( $order ) );
	}

	// ── Wiring ──────────────────────────────────────────────────────────

	public function test_spend_handler_listens_for_the_gift_card_checkout_failure(): void {
		$found = array_values(
			array_filter(
				$this->spend->hooks(),
				static function ( $hook ) {
					return 'storedash_gift_card_checkout_reserve_failed' === $hook[1];
				}
			)
		);
		$this->assertCount( 1, $found );
		$this->assertSame( array( 'action', 'storedash_gift_card_checkout_reserve_failed', array( $this->spend, 'on_gift_card_checkout_failed' ), 10, 1 ), $found[0] );
	}

	public function test_reservation_listens_for_the_credit_checkout_failure(): void {
		if ( ( new ReflectionFunction( 'add_action' ) )->getFileName() !== __FILE__ ) {
			// Another suite's add_action() stub won the load order: read the registration instead.
			$method = new ReflectionMethod( Reservation::class, 'register_hooks' );
			$lines  = array_slice( file( $method->getFileName() ), $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1 );
			$this->assertStringContainsString(
				"add_action( 'storedash_credit_checkout_reserve_failed', array( \$this, 'on_credit_checkout_failed' ), 10, 1 );",
				implode( '', $lines )
			);
			return;
		}
		$GLOBALS['__mixed_checkout_hooks'] = array();
		$this->reservation->register_hooks();

		$found = array_values(
			array_filter(
				$GLOBALS['__mixed_checkout_hooks'],
				static function ( $hook ) {
					return 'storedash_credit_checkout_reserve_failed' === $hook[0];
				}
			)
		);
		$this->assertCount( 1, $found );
		$this->assertSame( array( $this->reservation, 'on_credit_checkout_failed' ), $found[0][1] );
		$this->assertSame( 1, $found[0][3] );
	}
}
