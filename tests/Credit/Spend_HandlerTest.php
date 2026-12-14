<?php
/**
 * Spend_Handler reserve / release flows against the real Ledger logic
 * (in-memory storage double from LedgerTest.php):
 * - classic checkout resuming a failed order spends the credit again
 *   (store-credit ultra audit 2026-11-30 MF-2);
 * - release after refund-as-credit returns at most what was applied (MF-3);
 * - Recalculate shrinking the credit fee line re-syncs the ledger (MF-4);
 * - a fully credit-paid order set to Refunded returns its credit (CI-5);
 * - a failed reserve at checkout takes the credit fee line off the order
 *   (store-credit ultra audit 2026-12-14 CI-4);
 * - permanently deleting an unpaid order releases what it holds (CI-5);
 * - classic order-pay holds released credit again before payment, or blocks
 *   the payment (CI-25, owner decision 2026-12-14).
 *
 * @package StoreDash\Tests\Credit
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Credit\Engine\Refund_Handler;
use StoreDash\Credit\Engine\Spend_Handler;
use StoreDash\Credit\Settings;

require_once __DIR__ . '/LedgerTest.php'; // Memory_Ledger.
require_once __DIR__ . '/../GiftCard/order-doubles.php'; // GC_Test_Order / GC_Test_Item / WC_Order_Refund.
require_once __DIR__ . '/../../inc/Credit/Settings.php';
require_once __DIR__ . '/../../inc/Credit/Credit_Webhook.php';
require_once __DIR__ . '/../../inc/Credit/Engine/Credit_Request.php';
require_once __DIR__ . '/../../inc/Credit/Engine/Customer_Resolver.php';
require_once __DIR__ . '/../../inc/Credit/Engine/Spend_Handler.php';
require_once __DIR__ . '/../../inc/Credit/Engine/Refund_Handler.php';

// Same seam as tests/Auth/Auth_Reentrancy_Test.php (whichever loads first wins).
if ( ! function_exists( 'get_user_by' ) ) {
	function get_user_by( $field, $user_id ) {
		if ( isset( $GLOBALS['sd_test_user_lookup'] ) ) {
			return call_user_func( $GLOBALS['sd_test_user_lookup'], $field, $user_id );
		}
		$user     = new stdClass();
		$user->ID = (int) $user_id;
		return $user;
	}
}

if ( ! function_exists( 'wc_format_decimal' ) ) {
	function wc_format_decimal( $value, $dp = false ) {
		return number_format( (float) $value, false === $dp ? 2 : (int) $dp, '.', '' );
	}
}

if ( ! function_exists( 'esc_html' ) ) {
	// Same semantics as the DK / SEO / opt-in stubs (whichever loads first wins).
	function esc_html( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'wc_add_notice' ) ) {
	// Global stub (the Carts / FBT suites keep theirs inside their own namespaces).
	function wc_add_notice( $message, $notice_type = 'success', $data = array() ) {
		$GLOBALS['__credit_test_notices'][] = array( $notice_type, $message );
	}
}

/**
 * Fee line double with a name (legacy credit lines are matched by name).
 */
class Spend_Test_Fee extends GC_Test_Item {
	public $name = '';

	public function __construct( $total, $name = '', $meta = array() ) {
		parent::__construct( $total, 1, $meta );
		$this->name = (string) $name;
	}
	public function get_name() {
		return $this->name;
	}
}

/**
 * Order double whose update_status() fires the handler's status hook like
 * WooCommerce does (only on a real change).
 */
class Spend_Test_Order extends GC_Test_Order {
	/** @var Spend_Handler|null */
	public $handler = null;

	public function update_status( $status, $note = '' ) {
		$from = $this->status;
		parent::update_status( $status, $note );
		if ( $from !== $status && $this->handler ) {
			$this->handler->on_status_changed( $this->id, $from, $status, $this );
		}
	}
}

/**
 * Ledger double whose consume can be made to fail like a lock timeout / deadlock.
 */
class Spend_Test_Failing_Ledger extends Memory_Ledger {
	/** @var string Error code to return from consume_for_user(); '' = behave normally. */
	public $fail_consume = '';

	public function consume_for_user( int $user_id, string $customer_key, float $amount, array $args ) {
		if ( '' !== $this->fail_consume ) {
			return new WP_Error( $this->fail_consume, 'Simulated ledger failure' );
		}
		return parent::consume_for_user( $user_id, $customer_key, $amount, $args );
	}
}

/**
 * @covers \StoreDash\Credit\Engine\Spend_Handler
 */
class Spend_HandlerTest extends TestCase {

	const KEY = 'shopper@example.com';

	/** @var Memory_Ledger */
	private $ledger;
	/** @var Spend_Handler */
	private $handler;

	protected function setUp(): void {
		$GLOBALS['__test_price_decimals'] = 0;
		$GLOBALS['sd_test_user_lookup']   = static function ( $field, $user_id ) {
			$user             = new stdClass();
			$user->ID         = (int) $user_id;
			$user->user_email = self::KEY;
			return $user;
		};
		$GLOBALS['__seo_options'][ Settings::OPTION ] = array( 'enabled' => true );
		$GLOBALS['__credit_test_notices']             = array();

		$this->ledger  = new Memory_Ledger();
		$this->handler = new Spend_Handler( $this->ledger, new stdClass() );
	}

	protected function tearDown(): void {
		$GLOBALS['__test_price_decimals'] = 2;
		$GLOBALS['__test_wc_order']       = null;
		$GLOBALS['__test_post_types']     = array();
		unset( $GLOBALS['sd_test_user_lookup'], $GLOBALS['__seo_options'][ Settings::OPTION ], $GLOBALS['__credit_test_notices'] );
	}

	private function order( int $id, float $credit_fee, float $goods = 10000.0, string $status = 'pending' ): Spend_Test_Order {
		$order              = new Spend_Test_Order();
		$order->id          = $id;
		$order->customer_id = 5;
		$order->status      = $status;
		$order->lines       = array( 1 => new GC_Test_Item( $goods ) );
		$order->fees        = array( 20 => new GC_Test_Item( -$credit_fee, 1, array( Spend_Handler::FEE_ITEM_META => '1' ) ) );
		$order->total       = max( 0.0, $goods - $credit_fee );
		$order->handler     = $this->handler;
		$this->assertSame( self::KEY, \StoreDash\Credit\Engine\Customer_Resolver::key_for_user( 5 ), 'user lookup seam' );
		return $order;
	}

	private function call( $obj, string $method, array $args ) {
		$m = new ReflectionMethod( $obj, $method );
		if ( PHP_VERSION_ID < 80100 ) {
			$m->setAccessible( true );
		}
		return $m->invokeArgs( $obj, $args );
	}

	// ── MF-2: classic resume of a failed order ─────────────────────────

	public function test_classic_resume_of_a_failed_order_spends_the_credit_again(): void {
		$this->ledger->add_credit( array( 'customer_key' => self::KEY, 'user_id' => 5, 'idem_key' => 'earn:1', 'amount' => 1000 ) );
		$order = $this->order( 77, 1000 );

		$this->handler->on_classic_order_processed( 77, array(), $order );
		$this->assertSame( 0.0, $this->ledger->balance( self::KEY ) );

		$order->update_status( 'failed' ); // Card declined → release.
		$this->assertSame( 1000.0, $this->ledger->balance( self::KEY ) );

		// Shopper re-applies credit; WC_Checkout resumes the failed order (no status change).
		$this->handler->on_classic_order_processed( 77, array(), $order );
		$order->update_status( 'processing' ); // payment_complete.

		$this->assertSame( 0.0, $this->ledger->balance( self::KEY ), 'paid order must have spent the credit' );
		$second = $this->ledger->find_by_idem( 'spend:77:2' );
		$this->assertNotNull( $second, 'a second spend row is consumed' );
		$this->assertSame( (int) $second->id, (int) $order->meta[ Spend_Handler::META_SPEND_ID ] );
		$this->assertSame( '0', $order->meta[ Spend_Handler::META_RELEASED ] );
		$this->assertNull( $this->ledger->find_by_idem( 'spend:77:3' ) );
	}

	public function test_second_decline_after_classic_resume_releases_again(): void {
		$this->ledger->add_credit( array( 'customer_key' => self::KEY, 'user_id' => 5, 'idem_key' => 'earn:1', 'amount' => 1000 ) );
		$order = $this->order( 78, 1000 );

		$this->handler->on_classic_order_processed( 78, array(), $order );
		$order->update_status( 'failed' );
		$this->handler->on_classic_order_processed( 78, array(), $order );
		$this->assertSame( 0.0, $this->ledger->balance( self::KEY ) );

		$order->update_status( 'failed' ); // Declined again; shopper gives up.

		$this->assertSame( 1000.0, $this->ledger->balance( self::KEY ), 'second decline must release the second spend' );
		$this->assertNotNull( $this->ledger->find_by_idem( 'release:78:2' ) );
		$this->assertSame( '1', $order->meta[ Spend_Handler::META_RELEASED ] );
	}

	public function test_store_api_retry_still_creates_exactly_one_second_spend(): void {
		$this->ledger->add_credit( array( 'customer_key' => self::KEY, 'user_id' => 5, 'idem_key' => 'earn:1', 'amount' => 1000 ) );
		$order = $this->order( 79, 1000 );

		$this->handler->on_store_api_order_processed( $order );
		$order->update_status( 'failed' );

		// Store API Checkout.php: update_status('pending') before the processed hook.
		$order->update_status( 'pending' );
		$this->handler->on_store_api_order_processed( $order );
		$order->update_status( 'processing' );

		$this->assertSame( 0.0, $this->ledger->balance( self::KEY ) );
		$this->assertNotNull( $this->ledger->find_by_idem( 'spend:79:2' ) );
		$this->assertNull( $this->ledger->find_by_idem( 'spend:79:3' ) );
		$spends = array_filter(
			$this->ledger->rows,
			static function ( $row ) {
				return 'spend' === $row->type;
			}
		);
		$this->assertCount( 2, $spends );
	}

	// ── MF-3: refund-as-credit then cancel ──────────────────────────────

	public function test_partial_refund_as_credit_then_cancel_returns_at_most_applied(): void {
		$this->ledger->add_credit( array( 'customer_key' => self::KEY, 'user_id' => 5, 'idem_key' => 'earn:1', 'amount' => 5000 ) );
		$order = $this->order( 42, 4000, 10000, 'processing' );
		$this->handler->on_classic_order_processed( 42, array(), $order );
		$this->assertSame( 1000.0, $this->ledger->balance( self::KEY ) );

		// Partial refund 3000 of 6000 cash → share 0.5 → 2000 credit back.
		$refund = new WC_Order_Refund( 900, 3000.0 );
		$this->call( new Refund_Handler( $this->ledger ), 'refund_as_credit', array( $order, $refund, Refund_Handler::share( 3000.0, 6000.0 ), 0 ) );
		$this->assertSame( 2000.0, $this->ledger->refunded_as_credit_total( 42 ) );
		$this->assertSame( 3000.0, $this->ledger->balance( self::KEY ) );

		$order->update_status( 'cancelled' );

		$this->assertSame( 5000.0, $this->ledger->balance( self::KEY ), 'spent 4000 → 2000 via refund + 2000 via release' );
		$release = $this->ledger->find_by_idem( 'release:42' );
		$this->assertSame( 2000.0, (float) $release->amount, 'release row = what was really restored' );
		$this->assertSame( '1', $order->meta[ Spend_Handler::META_RELEASED ] );
	}

	public function test_cancel_after_full_refund_as_credit_writes_no_release_row(): void {
		$this->ledger->add_credit( array( 'customer_key' => self::KEY, 'user_id' => 5, 'idem_key' => 'earn:1', 'amount' => 5000 ) );
		$order = $this->order( 43, 4000, 10000, 'processing' );
		$this->handler->on_classic_order_processed( 43, array(), $order );

		$refund = new WC_Order_Refund( 901, 6000.0 );
		$this->call( new Refund_Handler( $this->ledger ), 'refund_as_credit', array( $order, $refund, 1.0, 0 ) );
		$this->assertSame( 5000.0, $this->ledger->balance( self::KEY ) );
		$rows = count( $this->ledger->rows );

		$order->update_status( 'cancelled' );

		$this->assertSame( 5000.0, $this->ledger->balance( self::KEY ), 'nothing returned twice' );
		$this->assertCount( $rows, $this->ledger->rows, 'no release row' );
		$this->assertSame( '1', $order->meta[ Spend_Handler::META_RELEASED ] );
	}

	// ── MF-4: Recalculate shrinks the credit fee line ───────────────────

	public function test_fee_shrink_releases_and_re_reserves_the_new_amount(): void {
		$this->ledger->add_credit( array( 'customer_key' => self::KEY, 'user_id' => 5, 'idem_key' => 'earn:1', 'amount' => 8000 ) );
		$order = $this->order( 501, 8000, 10000, 'on-hold' );
		$this->handler->on_classic_order_processed( 501, array(), $order );
		$this->assertSame( 0.0, $this->ledger->balance( self::KEY ) );

		$order->fees[20]->set_total( -5000 ); // Payment_Fee_Pass shrank the line.
		$this->handler->on_fees_adjusted( $order );

		$this->assertSame( 3000.0, $this->ledger->balance( self::KEY ) );
		$this->assertSame( 5000.0, (float) $order->meta[ Spend_Handler::META_APPLIED ] );
		$this->assertSame( '0', $order->meta[ Spend_Handler::META_RELEASED ] );
		$spend = $this->ledger->find_by_idem( 'spend:501:2' );
		$this->assertSame( -5000.0, (float) $spend->amount, 'ledger consumption == fee line' );
		$this->assertSame( (int) $spend->id, (int) $order->meta[ Spend_Handler::META_SPEND_ID ] );

		// No change → nothing written; a later cancel returns exactly the new spend.
		$rows = count( $this->ledger->rows );
		$this->handler->on_fees_adjusted( $order );
		$this->assertCount( $rows, $this->ledger->rows );
		$order->update_status( 'cancelled' );
		$this->assertSame( 8000.0, $this->ledger->balance( self::KEY ) );
	}

	public function test_fee_adjusted_ignores_unreserved_and_refund_objects(): void {
		$this->ledger->add_credit( array( 'customer_key' => self::KEY, 'user_id' => 5, 'idem_key' => 'earn:1', 'amount' => 8000 ) );
		$order = $this->order( 502, 8000 );
		$order->fees[20]->set_total( -5000 );
		$this->handler->on_fees_adjusted( $order ); // Nothing held yet.
		$this->handler->on_fees_adjusted( new WC_Order_Refund( 1, 0 ) );
		$this->assertCount( 1, $this->ledger->rows );
	}

	// ── CI-13 (2026-12-02): on_fees_adjusted guards ─────────────────────

	public function test_ci13_fee_shrink_after_refund_credit_writes_nothing(): void {
		$this->ledger->add_credit( array( 'customer_key' => self::KEY, 'user_id' => 5, 'idem_key' => 'earn:1', 'amount' => 5000 ) );
		$order = $this->order( 510, 4000, 10000, 'processing' );
		$this->handler->on_classic_order_processed( 510, array(), $order );
		$this->call( new Refund_Handler( $this->ledger ), 'refund_as_credit', array( $order, new WC_Order_Refund( 910, 3000.0 ), 0.5, 0 ) );
		$rows = count( $this->ledger->rows );

		$order->fees[20]->set_total( -2500 );
		$this->handler->on_fees_adjusted( $order );

		$this->assertCount( $rows, $this->ledger->rows, 'no release + re-spend' );
		$this->assertSame( 4000.0, (float) $order->meta[ Spend_Handler::META_APPLIED ] );
	}

	public function test_ci13_fee_shrink_on_a_released_order_writes_nothing(): void {
		$this->ledger->add_credit( array( 'customer_key' => self::KEY, 'user_id' => 5, 'idem_key' => 'earn:1', 'amount' => 5000 ) );
		$order = $this->order( 511, 4000, 10000, 'processing' );
		$this->handler->on_classic_order_processed( 511, array(), $order );
		$order->update_status( 'cancelled' );
		$rows = count( $this->ledger->rows );

		$order->fees[20]->set_total( -2500 );
		$this->handler->on_fees_adjusted( $order );

		$this->assertCount( $rows, $this->ledger->rows );
		$this->assertSame( 5000.0, $this->ledger->balance( self::KEY ) );
	}

	public function test_ci13_fee_shrunk_to_zero_releases_everything_without_a_re_spend(): void {
		$this->ledger->add_credit( array( 'customer_key' => self::KEY, 'user_id' => 5, 'idem_key' => 'earn:1', 'amount' => 5000 ) );
		$order = $this->order( 512, 4000, 10000, 'on-hold' );
		$this->handler->on_classic_order_processed( 512, array(), $order );

		$order->fees[20]->set_total( 0 );
		$this->handler->on_fees_adjusted( $order );

		$this->assertSame( 5000.0, $this->ledger->balance( self::KEY ) );
		$this->assertSame( '1', $order->meta[ Spend_Handler::META_RELEASED ] );
		$this->assertNull( $this->ledger->find_by_idem( 'spend:512:2' ) );
	}

	// ── CI-12 (2026-12-02): reopen after refund-as-credit ───────────────

	public function test_ci12_reopen_after_half_refund_as_credit_spends_only_the_rest(): void {
		$this->ledger->add_credit( array( 'customer_key' => self::KEY, 'user_id' => 5, 'idem_key' => 'earn:1', 'amount' => 5000 ) );
		$order = $this->order( 520, 4000, 10000, 'processing' );
		$this->handler->on_classic_order_processed( 520, array(), $order );
		$this->call( new Refund_Handler( $this->ledger ), 'refund_as_credit', array( $order, new WC_Order_Refund( 920, 3000.0 ), 0.5, 0 ) );
		$this->assertSame( 3000.0, $this->ledger->balance( self::KEY ) );

		$order->update_status( 'cancelled' );
		$this->assertSame( 5000.0, $this->ledger->balance( self::KEY ) );

		$order->update_status( 'processing' );
		$this->assertSame( 3000.0, $this->ledger->balance( self::KEY ), 'only the 2000 not yet given back' );
		$this->assertSame( 4000.0, (float) $order->meta[ Spend_Handler::META_APPLIED ], 'applied stays the fee' );

		$order->update_status( 'cancelled' );
		$this->assertSame( 5000.0, $this->ledger->balance( self::KEY ) );
	}

	public function test_ci12_reopen_after_full_refund_as_credit_takes_nothing(): void {
		$this->ledger->add_credit( array( 'customer_key' => self::KEY, 'user_id' => 5, 'idem_key' => 'earn:1', 'amount' => 5000 ) );
		$order = $this->order( 521, 4000, 10000, 'processing' );
		$this->handler->on_classic_order_processed( 521, array(), $order );
		$this->call( new Refund_Handler( $this->ledger ), 'refund_as_credit', array( $order, new WC_Order_Refund( 921, 6000.0 ), 1.0, 0 ) );
		$this->assertSame( 5000.0, $this->ledger->balance( self::KEY ) );

		$order->update_status( 'cancelled' );
		$order->update_status( 'processing' );
		$this->assertSame( 5000.0, $this->ledger->balance( self::KEY ) );
		$this->assertNull( $this->ledger->find_by_idem( 'spend:521:2' ) );
		$this->assertSame( '1', $order->meta[ Spend_Handler::META_RELEASED ] );

		$order->update_status( 'cancelled' );
		$this->assertSame( 5000.0, $this->ledger->balance( self::KEY ) );
	}

	// ── CI-5: fully credit-paid order set to Refunded ───────────────────

	public function test_refunded_status_on_a_zero_total_order_releases_the_credit(): void {
		$this->ledger->add_credit( array( 'customer_key' => self::KEY, 'user_id' => 5, 'idem_key' => 'earn:1', 'amount' => 1000 ) );
		$order = $this->order( 60, 1000, 1000, 'processing' );
		$this->assertSame( 0.0, $order->get_total() );
		$this->handler->on_classic_order_processed( 60, array(), $order );

		$order->update_status( 'refunded' );

		$this->assertSame( 1000.0, $this->ledger->balance( self::KEY ) );
		$this->assertSame( '1', $order->meta[ Spend_Handler::META_RELEASED ] );
	}

	public function test_refunded_status_keeps_credit_when_setting_off_or_total_positive(): void {
		$this->ledger->add_credit( array( 'customer_key' => self::KEY, 'user_id' => 5, 'idem_key' => 'earn:1', 'amount' => 2000 ) );

		$GLOBALS['__seo_options'][ Settings::OPTION ] = array( 'enabled' => true, 'refund_credit_as_credit' => false );
		$zero = $this->order( 61, 1000, 1000, 'processing' );
		$this->handler->on_classic_order_processed( 61, array(), $zero );
		$zero->update_status( 'refunded' );
		$this->assertSame( 1000.0, $this->ledger->balance( self::KEY ), 'setting off: no release' );

		$GLOBALS['__seo_options'][ Settings::OPTION ] = array( 'enabled' => true );
		$cash = $this->order( 62, 500, 1000, 'processing' );
		$this->handler->on_classic_order_processed( 62, array(), $cash );
		$cash->update_status( 'refunded' );
		$this->assertSame( 500.0, $this->ledger->balance( self::KEY ), 'positive total: refund_as_credit handles it' );
	}

	// ── CI-4 (2026-12-14): failed reserve at checkout strips the fee ────

	/** Another order takes the shopper's whole balance (the concurrent checkout that won). */
	private function drain( float $amount, int $order_id = 999 ): void {
		$this->ledger->consume_for_user( 5, self::KEY, $amount, array( 'idem_key' => 'spend:' . $order_id, 'type' => 'spend', 'order_id' => $order_id ) );
	}

	private function credit_fee_lines( Spend_Test_Order $order ): int {
		$n = 0;
		foreach ( $order->get_items( 'fee' ) as $fee ) {
			if ( '1' === (string) $fee->get_meta( Spend_Handler::FEE_ITEM_META, true ) || Spend_Handler::fee_name() === ( method_exists( $fee, 'get_name' ) ? $fee->get_name() : '' ) ) {
				++$n;
			}
		}
		return $n;
	}

	public function test_ci4_failed_reserve_at_classic_checkout_strips_the_credit_fee(): void {
		$this->ledger->add_credit( array( 'customer_key' => self::KEY, 'user_id' => 5, 'idem_key' => 'earn:1', 'amount' => 5000 ) );
		$this->drain( 5000 ); // The other tab's order reserved first.
		$order = $this->order( 700, 5000 );
		$this->assertSame( 5000.0, $order->get_total(), 'pending order carries the discount' );
		$rows = count( $this->ledger->rows );

		$threw = null;
		try {
			$this->handler->on_classic_order_processed( 700, array(), $order );
		} catch ( \Exception $e ) {
			$threw = $e;
		}

		$this->assertNotNull( $threw, 'checkout must fail with a notice' );
		$this->assertStringContainsString( 'no longer covers', $threw->getMessage() );
		$this->assertSame( 0, $this->credit_fee_lines( $order ), 'no credit fee line left on the pending order' );
		$this->assertSame( 0.0, Spend_Handler::fee_amount_on_order( $order ) );
		$this->assertSame( 10000.0, $order->get_total(), 'the order is back at full price' );
		$this->assertSame( 'pending', $order->get_status() );
		$this->assertArrayNotHasKey( Spend_Handler::META_SPEND_ID, $order->meta, 'nothing is held' );
		$this->assertArrayNotHasKey( Spend_Handler::META_APPLIED, $order->meta );
		$this->assertCount( $rows, $this->ledger->rows, 'no ledger row written' );
		$this->assertGreaterThan( 0, $order->saves, 'the stripped order is saved' );
		$this->assertStringContainsString( 'could not be reserved', implode( ' | ', $order->notes ) );
		$this->assertStringContainsString( 'removed from this order', implode( ' | ', $order->notes ) );
	}

	public function test_ci4_failed_reserve_at_store_api_checkout_strips_only_the_credit_fee(): void {
		$this->ledger->add_credit( array( 'customer_key' => self::KEY, 'user_id' => 5, 'idem_key' => 'earn:1', 'amount' => 1000 ) );
		$order           = $this->order( 701, 5000 );
		$order->fees[21] = new Spend_Test_Fee( -2000, 'Gift card', array( '_storedash_gift_card_id' => 9 ) );
		$order->fees[22] = new Spend_Test_Fee( 500, 'Handling' );
		$order->total    = 3500.0;

		$threw = false;
		try {
			$this->handler->on_store_api_order_processed( $order );
		} catch ( \Exception $e ) {
			$threw = true;
		}

		$this->assertTrue( $threw );
		$this->assertSame( array( 21, 22 ), array_keys( $order->fees ), 'gift card and other fee lines stay' );
		$this->assertSame( -2000.0, $order->fees[21]->get_total() );
		$this->assertSame( 8500.0, $order->get_total(), 'goods 10000 - gift card 2000 + handling 500' );
		$this->assertSame( 1000.0, $this->ledger->balance( self::KEY ), 'balance untouched' );
	}

	public function test_ci4_failed_reserve_at_checkout_strips_a_legacy_line_matched_by_name(): void {
		$order       = $this->order( 702, 3000 );
		$order->fees = array( 20 => new Spend_Test_Fee( -3000, Spend_Handler::fee_name() ) ); // No fee meta.

		try {
			$this->handler->on_classic_order_processed( 702, array(), $order );
			$this->fail( 'reserve must refuse: no balance' );
		} catch ( \Exception $e ) {
			$this->assertSame( array(), $order->fees );
			$this->assertSame( 10000.0, $order->get_total() );
		}
	}

	public function test_ci4_resumed_failed_order_that_cannot_reserve_again_drops_fee_and_applied(): void {
		$this->ledger->add_credit( array( 'customer_key' => self::KEY, 'user_id' => 5, 'idem_key' => 'earn:1', 'amount' => 1000 ) );
		$order = $this->order( 703, 1000 );
		$this->handler->on_classic_order_processed( 703, array(), $order );
		$order->update_status( 'failed' ); // Card declined → release.
		$this->drain( 1000 ); // Credit spent elsewhere before the retry.

		$threw = false;
		try {
			$this->handler->on_classic_order_processed( 703, array(), $order ); // WC_Checkout resumes the order.
		} catch ( \Exception $e ) {
			$threw = true;
		}

		$this->assertTrue( $threw );
		$this->assertSame( array(), $order->fees );
		$this->assertSame( 10000.0, $order->get_total() );
		$this->assertSame( 0.0, (float) $order->meta[ Spend_Handler::META_APPLIED ], 'no credit is applied to this order any more' );
		$this->assertSame( '1', $order->meta[ Spend_Handler::META_RELEASED ], 'still released: nothing held' );
		$this->assertNull( $this->ledger->find_by_idem( 'spend:703:2' ) );
		$this->assertSame( 0.0, $this->ledger->balance( self::KEY ) );
	}

	public function test_ci4_ledger_error_at_checkout_strips_the_fee_too(): void {
		$ledger  = new Spend_Test_Failing_Ledger();
		$handler = new Spend_Handler( $ledger, new stdClass() );
		$ledger->add_credit( array( 'customer_key' => self::KEY, 'user_id' => 5, 'idem_key' => 'earn:1', 'amount' => 5000 ) );
		$order          = $this->order( 706, 5000 );
		$order->handler = $handler;

		$ledger->fail_consume = 'storedash_credit_db'; // Lock timeout / deadlock.
		$threw                = null;
		try {
			$handler->on_store_api_order_processed( $order );
		} catch ( \Exception $e ) {
			$threw = $e;
		}

		$this->assertNotNull( $threw );
		$this->assertStringContainsString( 'could not be applied', $threw->getMessage() );
		$this->assertSame( array(), $order->fees );
		$this->assertSame( 10000.0, $order->get_total() );
		$this->assertSame( 5000.0, $ledger->balance( self::KEY ), 'credit stays with the shopper' );
	}

	public function test_ci4_reopen_that_cannot_reserve_keeps_the_fee_line_note_only(): void {
		$this->ledger->add_credit( array( 'customer_key' => self::KEY, 'user_id' => 5, 'idem_key' => 'earn:1', 'amount' => 1000 ) );
		$order = $this->order( 704, 1000, 10000, 'processing' );
		$this->handler->on_classic_order_processed( 704, array(), $order );
		$order->update_status( 'cancelled' );
		$this->drain( 1000, 998 );

		$order->update_status( 'processing' ); // Never blocks the transition.

		$this->assertNull( $this->ledger->find_by_idem( 'spend:704:2' ), 're-reserve failed' );
		$this->assertSame( 1, $this->credit_fee_lines( $order ), 'status-change caller: fee line stays' );
		$this->assertSame( -1000.0, $order->fees[20]->get_total() );
		$this->assertSame( 9000.0, $order->get_total() );
		$this->assertSame( 1000.0, (float) $order->meta[ Spend_Handler::META_APPLIED ] );
		$this->assertSame( 0, $order->recalcs, 'order totals are not recalculated' );
		$this->assertStringContainsString( 'could not be reserved', implode( ' | ', $order->notes ) );
		$this->assertStringNotContainsString( 'removed from this order', implode( ' | ', $order->notes ) );
	}

	public function test_ci4_fee_resync_that_cannot_reserve_keeps_the_fee_line_note_only(): void {
		$ledger  = new Spend_Test_Failing_Ledger();
		$handler = new Spend_Handler( $ledger, new stdClass() );
		$ledger->add_credit( array( 'customer_key' => self::KEY, 'user_id' => 5, 'idem_key' => 'earn:1', 'amount' => 8000 ) );
		$order          = $this->order( 705, 8000, 10000, 'on-hold' );
		$order->handler = $handler;
		$handler->on_classic_order_processed( 705, array(), $order );

		$order->fees[20]->set_total( -5000 ); // Payment_Fee_Pass shrank the line.
		$ledger->fail_consume = 'storedash_credit_db';
		$handler->on_fees_adjusted( $order ); // Release works, re-reserve fails; swallowed.

		$this->assertSame( 8000.0, $ledger->balance( self::KEY ), 'old spend released, nothing re-reserved' );
		$this->assertNull( $ledger->find_by_idem( 'spend:705:2' ) );
		$this->assertSame( 1, $this->credit_fee_lines( $order ), 'fee-adjust caller: fee line stays' );
		$this->assertSame( -5000.0, $order->fees[20]->get_total() );
		$this->assertSame( 0, $order->recalcs );
		$this->assertStringNotContainsString( 'removed from this order', implode( ' | ', $order->notes ) );
	}

	// ── CI-5 (2026-12-14): permanent delete of an unpaid order ──────────

	private function held_order( int $id, string $status ): Spend_Test_Order {
		$this->ledger->add_credit( array( 'customer_key' => self::KEY, 'user_id' => 5, 'idem_key' => 'earn:' . $id, 'amount' => 5000 ) );
		$order = $this->order( $id, 5000, 10000, $status );
		$this->handler->on_classic_order_processed( $id, array(), $order );
		$this->assertSame( 0.0, $this->ledger->balance( self::KEY ), 'credit is held' );
		return $order;
	}

	public function test_ci5_permanently_deleting_an_unpaid_order_releases_its_credit(): void {
		$order = $this->held_order( 800, 'on-hold' );

		$this->handler->on_before_delete_order( 800, $order );

		$this->assertSame( 5000.0, $this->ledger->balance( self::KEY ) );
		$this->assertNotNull( $this->ledger->find_by_idem( 'release:800' ) );
		$this->assertSame( '1', $order->meta[ Spend_Handler::META_RELEASED ] );

		// CPT orders fire before_delete_post too: the second call is a no-op.
		$rows                              = count( $this->ledger->rows );
		$GLOBALS['__test_post_types'][800] = 'shop_order';
		$GLOBALS['__test_wc_order']        = $order;
		$this->handler->on_before_delete_post( 800 );
		$this->assertCount( $rows, $this->ledger->rows );
		$this->assertSame( 5000.0, $this->ledger->balance( self::KEY ) );
	}

	public function test_ci5_delete_resolves_the_order_from_its_id(): void {
		$order                      = $this->held_order( 801, 'pending' );
		$GLOBALS['__test_wc_order'] = $order;

		$this->handler->on_before_delete_order( 801 ); // No order object passed.

		$this->assertSame( 5000.0, $this->ledger->balance( self::KEY ) );
	}

	public function test_ci5_deleting_a_trashed_unpaid_order_uses_its_pre_trash_status(): void {
		$order                                = $this->held_order( 802, 'pending' );
		$order->status                        = 'trash';
		$order->meta['_wp_trash_meta_status'] = 'wc-pending';

		$GLOBALS['__test_post_types'][802] = 'shop_order';
		$GLOBALS['__test_wc_order']        = $order;
		$this->handler->on_before_delete_post( 802 );

		$this->assertSame( 5000.0, $this->ledger->balance( self::KEY ) );
		$this->assertSame( '1', $order->meta[ Spend_Handler::META_RELEASED ] );
	}

	public function test_ci5_trash_and_paid_order_delete_keep_the_credit_held(): void {
		$order = $this->held_order( 803, 'on-hold' );

		// Trashing is not a release (untrash keeps the credit fee line).
		$order->status                        = 'trash';
		$order->meta['_wp_trash_meta_status'] = 'wc-on-hold';
		$this->handler->on_status_changed( 803, 'on-hold', 'trash', $order );
		$this->assertSame( 0.0, $this->ledger->balance( self::KEY ) );

		// A paid (trashed) order deleted for good keeps what it paid.
		$order->meta['_wp_trash_meta_status'] = 'wc-completed';
		$this->handler->on_before_delete_order( 803, $order );
		$order->status = 'processing';
		$this->handler->on_before_delete_order( 803, $order );
		$this->assertSame( 0.0, $this->ledger->balance( self::KEY ) );

		// Non-order posts and refund objects are ignored.
		$GLOBALS['__test_post_types'][803] = 'post';
		$order->status                     = 'pending';
		$GLOBALS['__test_wc_order']        = $order;
		$this->handler->on_before_delete_post( 803 );
		$GLOBALS['__test_wc_order'] = new WC_Order_Refund( 900, 0 ); // wc_get_order() of a refund id.
		$this->handler->on_before_delete_order( 900 );
		unset( $GLOBALS['__test_wc_order'] );
		$this->handler->on_before_delete_order( 803 ); // Order cannot be loaded.

		$this->assertSame( 0.0, $this->ledger->balance( self::KEY ) );
		$this->assertSame( '0', $order->meta[ Spend_Handler::META_RELEASED ] );
	}

	public function test_ci5_deleting_an_order_that_never_held_credit_or_already_released_writes_nothing(): void {
		$this->ledger->add_credit( array( 'customer_key' => self::KEY, 'user_id' => 5, 'idem_key' => 'earn:1', 'amount' => 5000 ) );
		$never = $this->order( 804, 5000 ); // Fee line, but checkout never reserved.
		$this->handler->on_before_delete_order( 804, $never );
		$this->assertCount( 1, $this->ledger->rows );

		$order = $this->order( 805, 5000 );
		$this->handler->on_classic_order_processed( 805, array(), $order );
		$order->update_status( 'cancelled' ); // Released.
		$order->status = 'pending'; // Whatever the status says, the spend is already back.
		$rows          = count( $this->ledger->rows );
		$this->handler->on_before_delete_order( 805, $order );
		$this->assertCount( $rows, $this->ledger->rows );
		$this->assertSame( 5000.0, $this->ledger->balance( self::KEY ) );
	}

	// ── CI-25 (2026-12-14): classic order-pay holds the credit before payment ──

	/** Order 1000 credit on 10000 goods, reserved at checkout, then declined (credit released). */
	private function declined_order( int $id ): Spend_Test_Order {
		$this->ledger->add_credit( array( 'customer_key' => self::KEY, 'user_id' => 5, 'idem_key' => 'earn:' . $id, 'amount' => 1000 ) );
		$order = $this->order( $id, 1000 );
		$this->handler->on_classic_order_processed( $id, array(), $order );
		$order->update_status( 'failed' );
		$this->assertSame( 1000.0, $this->ledger->balance( self::KEY ), 'decline released the credit' );
		$this->assertSame( '1', $order->meta[ Spend_Handler::META_RELEASED ] );
		return $order;
	}

	/** @return string[] Error notices queued for the shopper. */
	private function error_notices(): array {
		$out = array();
		foreach ( $GLOBALS['__credit_test_notices'] as $notice ) {
			if ( 'error' === $notice[0] ) {
				$out[] = $notice[1];
			}
		}
		return $out;
	}

	private function spend_rows( int $order_id ): int {
		$n = 0;
		foreach ( $this->ledger->rows as $row ) {
			if ( 'spend' === $row->type && (int) $row->order_id === $order_id ) {
				++$n;
			}
		}
		return $n;
	}

	public function test_ci25_order_pay_holds_released_credit_before_payment_and_only_once(): void {
		$order = $this->declined_order( 900 );

		$this->handler->on_before_pay_action( $order ); // WC_Form_Handler::pay_action, before process_payment.

		$this->assertSame( array(), $this->error_notices(), 'payment may go ahead' );
		$this->assertSame( 0.0, $this->ledger->balance( self::KEY ), 'credit is held before the gateway is charged' );
		$second = $this->ledger->find_by_idem( 'spend:900:2' );
		$this->assertNotNull( $second );
		$this->assertSame( (int) $second->id, (int) $order->meta[ Spend_Handler::META_SPEND_ID ] );
		$this->assertSame( '0', $order->meta[ Spend_Handler::META_RELEASED ] );
		$this->assertSame( 'pending', $order->get_status(), 'failed → pending, so a second decline is a real change' );
		$this->assertSame( 2, $this->spend_rows( 900 ), 'the failed → pending change reserved nothing more' );

		$order->update_status( 'processing' ); // Gateway took the payment.

		$this->assertSame( 2, $this->spend_rows( 900 ), 'no second reserve after payment' );
		$this->assertNull( $this->ledger->find_by_idem( 'spend:900:3' ) );
		$this->assertSame( 0.0, $this->ledger->balance( self::KEY ) );
		$this->assertSame( '0', $order->meta[ Spend_Handler::META_RELEASED ] );
		$this->assertSame( 9000.0, $order->get_total(), 'order untouched' );
	}

	public function test_ci25_second_decline_after_order_pay_releases_and_a_third_try_holds_again(): void {
		$order = $this->declined_order( 901 );

		$this->handler->on_before_pay_action( $order );
		$order->update_status( 'failed' ); // Declined again.

		$this->assertSame( 1000.0, $this->ledger->balance( self::KEY ), 'second decline gives the credit back' );
		$this->assertNotNull( $this->ledger->find_by_idem( 'release:901:2' ) );
		$this->assertSame( '1', $order->meta[ Spend_Handler::META_RELEASED ] );

		$this->handler->on_before_pay_action( $order ); // Third try.
		$order->update_status( 'processing' );

		$this->assertSame( 0.0, $this->ledger->balance( self::KEY ) );
		$this->assertNotNull( $this->ledger->find_by_idem( 'spend:901:3' ) );
		$this->assertNull( $this->ledger->find_by_idem( 'spend:901:4' ) );
		$this->assertSame( 3, $this->spend_rows( 901 ) );
		$this->assertSame( array(), $this->error_notices() );
	}

	public function test_ci25_order_pay_twice_without_a_status_change_holds_once(): void {
		$order = $this->declined_order( 902 );

		$this->handler->on_before_pay_action( $order ); // Held, then e.g. the terms box was not ticked.
		$rows = count( $this->ledger->rows );
		$this->handler->on_before_pay_action( $order ); // Shopper submits the pay form again.

		$this->assertCount( $rows, $this->ledger->rows, 'already held: nothing written' );
		$this->assertSame( 0.0, $this->ledger->balance( self::KEY ) );
		$this->assertSame( array(), $this->error_notices() );

		$order->update_status( 'cancelled' ); // Abandoned → unpaid-order cleanup.
		$this->assertSame( 1000.0, $this->ledger->balance( self::KEY ), 'the pre-payment hold is released like any other' );
	}

	public function test_ci25_order_pay_with_the_credit_gone_blocks_the_payment(): void {
		$order = $this->declined_order( 903 );
		$this->drain( 1000 ); // Shopper spent the released credit on another order.
		$rows  = count( $this->ledger->rows );
		$notes = count( $order->notes );

		$this->handler->on_before_pay_action( $order ); // Must not throw: pay_action catches nothing here.

		$this->assertCount( 1, $this->error_notices(), 'an error notice makes pay_action skip process_payment' );
		$this->assertStringContainsString( 'no longer available', $this->error_notices()[0] );
		$this->assertCount( $rows, $this->ledger->rows, 'nothing reserved' );
		$this->assertNull( $this->ledger->find_by_idem( 'spend:903:2' ) );
		$this->assertSame( 'failed', $order->get_status(), 'order still failed' );
		$this->assertSame( array( 'failed' ), $order->statuses, 'no status change' );
		$this->assertSame( '1', $order->meta[ Spend_Handler::META_RELEASED ] );
		$this->assertSame( 1, $this->credit_fee_lines( $order ), 'order-pay does not edit the order: the fee line stays' );
		$this->assertSame( 9000.0, $order->get_total() );
		$this->assertSame( 0, $order->recalcs );
		$this->assertGreaterThan( $notes, count( $order->notes ), 'merchant sees why' );
		$this->assertStringNotContainsString( 'removed from this order', implode( ' | ', $order->notes ) );
	}

	public function test_ci25_order_pay_blocks_on_a_ledger_error_and_a_retry_can_succeed(): void {
		$ledger  = new Spend_Test_Failing_Ledger();
		$handler = new Spend_Handler( $ledger, new stdClass() );
		$ledger->add_credit( array( 'customer_key' => self::KEY, 'user_id' => 5, 'idem_key' => 'earn:1', 'amount' => 1000 ) );
		$order          = $this->order( 904, 1000 );
		$order->handler = $handler;
		$handler->on_classic_order_processed( 904, array(), $order );
		$order->update_status( 'failed' );

		$ledger->fail_consume = 'storedash_credit_db'; // Lock timeout / deadlock.
		$handler->on_before_pay_action( $order );

		$this->assertCount( 1, $this->error_notices() );
		$this->assertSame( 'failed', $order->get_status() );
		$this->assertSame( 1000.0, $ledger->balance( self::KEY ) );

		$ledger->fail_consume             = '';
		$GLOBALS['__credit_test_notices'] = array(); // Next request.
		$handler->on_before_pay_action( $order );

		$this->assertSame( array(), $this->error_notices() );
		$this->assertSame( 0.0, $ledger->balance( self::KEY ) );
		$this->assertSame( 'pending', $order->get_status() );
	}

	public function test_ci25_post_payment_re_reserve_stays_for_status_changes_made_elsewhere(): void {
		// Merchant / gateway webhook flips failed → processing without order-pay: reserve after the fact.
		$paid = $this->declined_order( 905 );
		$paid->update_status( 'processing' );
		$this->assertNotNull( $this->ledger->find_by_idem( 'spend:905:2' ) );
		$this->assertSame( 0.0, $this->ledger->balance( self::KEY ) );

		// Same flip with the credit gone: cannot block any more, note + log only (never throws).
		$short = $this->declined_order( 906 );
		$this->drain( 1000, 996 );
		$short->update_status( 'processing' );
		$this->assertSame( 'processing', $short->get_status() );
		$this->assertNull( $this->ledger->find_by_idem( 'spend:906:2' ) );
		$this->assertSame( '1', $short->meta[ Spend_Handler::META_RELEASED ] );
		$this->assertSame( array(), $this->error_notices() );
	}

	public function test_ci25_order_pay_on_a_pending_order_whose_credit_was_released_holds_it_without_a_status_change(): void {
		// Cancelled → reopened to pending by the merchant while the credit was elsewhere.
		$this->ledger->add_credit( array( 'customer_key' => self::KEY, 'user_id' => 5, 'idem_key' => 'earn:1', 'amount' => 1000 ) );
		$order = $this->order( 907, 1000 );
		$this->handler->on_classic_order_processed( 907, array(), $order );
		$order->update_status( 'cancelled' );
		$this->drain( 1000, 995 );
		$order->update_status( 'pending' ); // Re-reserve fails: note only.
		$this->assertSame( '1', $order->meta[ Spend_Handler::META_RELEASED ] );
		$this->ledger->add_credit( array( 'customer_key' => self::KEY, 'user_id' => 5, 'idem_key' => 'earn:2', 'amount' => 1000 ) );
		$statuses = $order->statuses;

		$this->handler->on_before_pay_action( $order );

		$this->assertSame( array(), $this->error_notices() );
		$this->assertSame( 0.0, $this->ledger->balance( self::KEY ) );
		$this->assertSame( '0', $order->meta[ Spend_Handler::META_RELEASED ] );
		$this->assertSame( $statuses, $order->statuses, 'already pending: no status change' );

		$order->update_status( 'processing' );
		$this->assertSame( 0.0, $this->ledger->balance( self::KEY ), 'pending → processing reserves nothing' );
	}

	public function test_ci25_order_pay_is_a_no_op_for_orders_with_nothing_to_hold_again(): void {
		$this->ledger->add_credit( array( 'customer_key' => self::KEY, 'user_id' => 5, 'idem_key' => 'earn:1', 'amount' => 5000 ) );

		// Never used credit.
		$plain              = new Spend_Test_Order();
		$plain->id          = 910;
		$plain->customer_id = 5;
		$plain->status      = 'failed';
		$plain->lines       = array( 1 => new GC_Test_Item( 10000.0 ) );
		$plain->total       = 10000.0;
		$plain->handler     = $this->handler;
		$this->handler->on_before_pay_action( $plain );
		$this->assertSame( array(), $plain->meta );
		$this->assertSame( 'failed', $plain->get_status() );

		// Credit still held by a pending order (normal checkout, payment not finished).
		$held = $this->order( 911, 1000 );
		$this->handler->on_classic_order_processed( 911, array(), $held );
		$rows = count( $this->ledger->rows );
		$this->handler->on_before_pay_action( $held );
		$this->assertCount( $rows, $this->ledger->rows );

		// CI-4: checkout reserve failed → the fee line is gone → nothing to hold, pays in full.
		$stripped = $this->order( 912, 9000 );
		try {
			$this->handler->on_classic_order_processed( 912, array(), $stripped );
			$this->fail( 'reserve must refuse: 9000 > balance' );
		} catch ( \Exception $e ) {
			$this->assertSame( 10000.0, $stripped->get_total() );
		}
		$this->handler->on_before_pay_action( $stripped );
		$this->assertSame( 10000.0, $stripped->get_total() );
		$this->assertArrayNotHasKey( Spend_Handler::META_SPEND_ID, $stripped->meta );

		// Not orders.
		$this->handler->on_before_pay_action( new WC_Order_Refund( 913, 0 ) );
		$this->handler->on_before_pay_action( false );

		$this->assertCount( $rows, $this->ledger->rows, 'no ledger row written by any of them' );
		$this->assertSame( 4000.0, $this->ledger->balance( self::KEY ) );
		$this->assertSame( array(), $this->error_notices() );
	}

	public function test_ci25_before_pay_action_is_hooked_with_the_order_argument(): void {
		$hook = null;
		foreach ( $this->handler->hooks() as $entry ) {
			if ( 'woocommerce_before_pay_action' === $entry[1] ) {
				$hook = $entry;
			}
		}
		$this->assertNotNull( $hook );
		$this->assertSame( array( 'action', 'woocommerce_before_pay_action', array( $this->handler, 'on_before_pay_action' ), 10, 1 ), $hook );

		// CI-5: permanent delete hooks run before WooCommerce removes the order items (10).
		$delete = array();
		foreach ( $this->handler->hooks() as $entry ) {
			if ( in_array( $entry[1], array( 'woocommerce_before_delete_order', 'before_delete_post' ), true ) ) {
				$delete[ $entry[1] ] = array( $entry[2][1], $entry[3], $entry[4] );
			}
		}
		$this->assertSame(
			array(
				'woocommerce_before_delete_order' => array( 'on_before_delete_order', 5, 2 ),
				'before_delete_post'              => array( 'on_before_delete_post', 5, 1 ),
			),
			$delete
		);
	}

	// ── Refund-as-credit expiry (Refund_Handler::original_expiry) ───────

	/**
	 * Two earn rows, one 4000 spend that uses up both (soonest expiry first).
	 * original_expiry() compares against the real clock, so the ledger clock
	 * and the expiry dates follow it too.
	 *
	 * @param int         $order_id Order id.
	 * @param string|null $first    expires_at of the 1000 row.
	 * @param string|null $second   expires_at of the 3000 row.
	 * @return array { order: Spend_Test_Order, ids: int[] }
	 */
	private function spend_across_two_earn_rows( int $order_id, $first, $second ): array {
		$this->ledger->now = gmdate( 'Y-m-d H:i:s' );
		$a                 = $this->ledger->add_credit( array( 'customer_key' => self::KEY, 'user_id' => 5, 'idem_key' => 'earn:a', 'amount' => 1000, 'expires_at' => $first ) );
		$b                 = $this->ledger->add_credit( array( 'customer_key' => self::KEY, 'user_id' => 5, 'idem_key' => 'earn:b', 'amount' => 3000, 'expires_at' => $second ) );
		$ids               = array( (int) $a['row']->id, (int) $b['row']->id );

		$order = $this->order( $order_id, 4000, 10000, 'processing' );
		$this->handler->on_classic_order_processed( $order_id, array(), $order );
		$this->assertSame( 0.0, $this->ledger->balance( self::KEY ), 'both rows used up' );

		$spend = $this->ledger->get( (int) $order->meta[ Spend_Handler::META_SPEND_ID ] );
		$meta  = json_decode( (string) $spend->meta, true );
		$this->assertEqualsCanonicalizing( $ids, array_map( 'intval', array_keys( $meta['allocated'] ) ), 'the spend took from both earn rows' );

		return array(
			'order' => $order,
			'ids'   => $ids,
		);
	}

	private function in_days( int $days ): string {
		return gmdate( 'Y-m-d H:i:s', time() + $days * 86400 );
	}

	/** Half of the 4000 spend comes back as the refund_credit row. */
	private function refund_half_as_credit( Spend_Test_Order $order, int $refund_id ) {
		$this->call( new Refund_Handler( $this->ledger ), 'refund_as_credit', array( $order, new WC_Order_Refund( $refund_id, 3000.0 ), 0.5, 0 ) );
		$row = $this->ledger->find_by_idem( 'refund_credit:' . $refund_id );
		$this->assertNotNull( $row, 'refund_credit row written' );
		$this->assertSame( 2000.0, (float) $row->amount );
		return $row;
	}

	public function test_refunded_credit_takes_the_latest_expiry_of_the_earn_rows_it_came_from(): void {
		$soon = $this->in_days( 1 );
		$late = $this->in_days( 10 );
		$seed = $this->spend_across_two_earn_rows( 530, $soon, $late );

		$row = $this->refund_half_as_credit( $seed['order'], 930 );

		$this->assertSame( $late, $row->expires_at, 'latest of the two, not the soonest' );
		$this->assertSame( 2000.0, $this->ledger->balance( self::KEY ), 'returned credit is spendable' );
	}

	public function test_refunded_credit_never_expires_when_any_source_earn_row_never_expires(): void {
		$seed = $this->spend_across_two_earn_rows( 531, $this->in_days( 1 ), null );

		$row = $this->refund_half_as_credit( $seed['order'], 931 );

		$this->assertNull( $row->expires_at, 'one never-expiring source row wins over a dated one' );
	}

	public function test_refunded_credit_gets_the_store_default_when_every_source_row_has_expired(): void {
		$GLOBALS['__seo_options'][ Settings::OPTION ] = array( 'enabled' => true, 'expiry_days' => 30 );
		$seed = $this->spend_across_two_earn_rows( 532, $this->in_days( 1 ), $this->in_days( 10 ) );
		// Time passes: both source rows are past their date when the refund comes.
		// (Set after the spend: the ledger never spends an expired row.)
		$this->ledger->rows[ $seed['ids'][0] ]->expires_at = $this->in_days( -20 );
		$this->ledger->rows[ $seed['ids'][1] ]->expires_at = $this->in_days( -10 );

		$earliest = $this->in_days( 30 );
		$row      = $this->refund_half_as_credit( $seed['order'], 932 );
		$latest   = $this->in_days( 30 );

		$this->assertNotNull( $row->expires_at );
		$this->assertGreaterThanOrEqual( $earliest, $row->expires_at, 'store default counted from now, not the dead date' );
		$this->assertLessThanOrEqual( $latest, $row->expires_at );
		$this->assertSame( 2000.0, $this->ledger->balance( self::KEY ), 'returned credit is not dead on arrival' );
	}

	public function test_refunded_credit_never_expires_when_source_rows_expired_and_store_has_no_expiry(): void {
		$seed = $this->spend_across_two_earn_rows( 533, $this->in_days( 1 ), $this->in_days( 10 ) );
		$this->ledger->rows[ $seed['ids'][0] ]->expires_at = $this->in_days( -20 );
		$this->ledger->rows[ $seed['ids'][1] ]->expires_at = $this->in_days( -10 );

		$row = $this->refund_half_as_credit( $seed['order'], 933 );

		$this->assertNull( $row->expires_at, 'expiry_days unset: no expiry' );
		$this->assertSame( 2000.0, $this->ledger->balance( self::KEY ) );
	}

	public function test_refunded_credit_keeps_a_still_valid_date_even_when_the_other_source_row_expired(): void {
		$GLOBALS['__seo_options'][ Settings::OPTION ] = array( 'enabled' => true, 'expiry_days' => 30 );
		$late = $this->in_days( 10 );
		$seed = $this->spend_across_two_earn_rows( 534, $this->in_days( 1 ), $late );
		$this->ledger->rows[ $seed['ids'][0] ]->expires_at = $this->in_days( -20 );

		$row = $this->refund_half_as_credit( $seed['order'], 934 );

		$this->assertSame( $late, $row->expires_at, 'the store default only steps in when the latest date is past' );
	}

	public function test_original_expiry_reads_the_spend_allocation(): void {
		$this->ledger->now = gmdate( 'Y-m-d H:i:s' );
		$handler           = new Refund_Handler( $this->ledger );
		$soon              = $this->in_days( 1 );
		$late              = $this->in_days( 10 );
		$a                 = $this->ledger->add_credit( array( 'customer_key' => self::KEY, 'user_id' => 5, 'idem_key' => 'earn:a', 'amount' => 1000, 'expires_at' => $late ) );
		$b                 = $this->ledger->add_credit( array( 'customer_key' => self::KEY, 'user_id' => 5, 'idem_key' => 'earn:b', 'amount' => 1000, 'expires_at' => $soon ) );
		$late_id           = (int) $a['row']->id;
		$soon_id           = (int) $b['row']->id;

		$this->assertNull( $this->call( $handler, 'original_expiry', array( 9999 ) ), 'unknown spend row' );
		$this->assertNull( $this->call( $handler, 'original_expiry', array( $late_id ) ), 'row without meta' );

		// Hand-built spend rows (type "reverse" only so add_credit accepts them; original_expiry reads meta alone).
		$no_map = $this->ledger->add_credit( array( 'customer_key' => self::KEY, 'idem_key' => 'x:no-map', 'amount' => 1, 'type' => 'reverse', 'meta' => array( 'order' => 1 ) ) );
		$this->assertNull( $this->call( $handler, 'original_expiry', array( (int) $no_map['row']->id ) ), 'meta without an allocation map' );

		$gone = $this->ledger->add_credit( array( 'customer_key' => self::KEY, 'idem_key' => 'x:gone', 'amount' => 1, 'type' => 'reverse', 'meta' => array( 'allocated' => array( $late_id => 1, 9999 => 1 ) ) ) );
		$this->assertNull( $this->call( $handler, 'original_expiry', array( (int) $gone['row']->id ) ), 'a source row that cannot be read gives no expiry' );

		// Latest date first in the map: the answer is the latest date, not the last one read.
		$unordered = $this->ledger->add_credit( array( 'customer_key' => self::KEY, 'idem_key' => 'x:unordered', 'amount' => 1, 'type' => 'reverse', 'meta' => array( 'allocated' => array( $late_id => 1, $soon_id => 1 ) ) ) );
		$this->assertSame( $late, $this->call( $handler, 'original_expiry', array( (int) $unordered['row']->id ) ) );
	}
}
