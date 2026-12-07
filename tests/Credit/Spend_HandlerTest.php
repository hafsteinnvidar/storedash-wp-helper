<?php
/**
 * Spend_Handler reserve / release flows against the real Ledger logic
 * (in-memory storage double from LedgerTest.php):
 * - classic checkout resuming a failed order spends the credit again
 *   (store-credit ultra audit 2026-11-30 MF-2);
 * - release after refund-as-credit returns at most what was applied (MF-3);
 * - Recalculate shrinking the credit fee line re-syncs the ledger (MF-4);
 * - a fully credit-paid order set to Refunded returns its credit (CI-5).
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

		// Credit_Request::clear() reads WC()->session; the bootstrap WC() has none.
		$previous = null;
		$previous = set_error_handler(
			static function ( $errno, $errstr, ...$rest ) use ( &$previous ) {
				if ( false !== strpos( $errstr, '$session' ) ) {
					return true;
				}
				return $previous ? call_user_func( $previous, $errno, $errstr, ...$rest ) : false;
			}
		);

		$this->ledger  = new Memory_Ledger();
		$this->handler = new Spend_Handler( $this->ledger, new stdClass() );
	}

	protected function tearDown(): void {
		restore_error_handler();
		$GLOBALS['__test_price_decimals'] = 2;
		unset( $GLOBALS['sd_test_user_lookup'], $GLOBALS['__seo_options'][ Settings::OPTION ] );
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
