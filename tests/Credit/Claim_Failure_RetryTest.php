<?php
/**
 * A claim that could not finish (audit 2026-12-24 CI-18).
 *
 * redeem() used to answer `ok` and keep the one-time link used up whatever
 * happened. An order that was linked but not earned (failed ledger write, or a
 * listener that threw after the link was saved) was no longer a guest order,
 * so no later claim found it and its credit was lost.
 *
 * Now the orders to earn are remembered on the account until each is done, one
 * bad order does not stop the rest, and the link works again after `failed`.
 *
 * @package StoreDash\Tests\Credit
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Credit\Controllers\Credit_Claim_Controller;
use StoreDash\Credit\Engine\Claim_Service;
use StoreDash\Credit\Settings;

require_once __DIR__ . '/Claim_ServiceTest.php'; // Real Claim_Service + doubles.

/** Ledger whose insert fails for the idempotency keys in `$fail`. */
class Claim_Failing_Ledger extends Memory_Ledger {
	public $fail = array();
	protected function db_insert( array $row ): int {
		return in_array( $row['idem_key'], $this->fail, true ) ? 0 : parent::db_insert( $row );
	}
}

/**
 * @covers \StoreDash\Credit\Engine\Claim_Service::claim
 * @covers \StoreDash\Credit\Engine\Claim_Service::redeem
 * @covers \StoreDash\Credit\Engine\Claim_Service::on_email_verified
 * @covers \StoreDash\Credit\Controllers\Credit_Claim_Controller
 */
class Claim_Failure_RetryTest extends TestCase {

	const EMAIL = 'anna@example.com';
	const UID   = 42;

	/** @var Claim_Failing_Ledger */
	private $ledger;
	/** @var Claim_Test_Service */
	private $service;
	/** @var Claim_Test_Earn_Handler */
	private $earn;
	/** @var string */
	private $raw;

	protected function setUp(): void {
		$GLOBALS['__test_price_decimals']                        = 0;
		$GLOBALS['__seo_options'][ Settings::OPTION ]            = array(
			'enabled'                => true,
			'earn_on_status'         => 'completed',
			'claim_past_orders'      => true,
			'claim_past_orders_days' => 365,
		);
		$GLOBALS['__seo_options'][ Settings::ENABLED_AT_OPTION ] = '2026-11-25 00:00:00';
		$GLOBALS['sd_test_user_lookup']                          = static function ( $field, $value ) {
			return 'id' === $field && self::UID === (int) $value ? (object) array(
				'ID'         => self::UID,
				'user_email' => self::EMAIL,
				'roles'      => array( 'customer' ),
			) : false;
		};
		StoreDash_Helpers::$logs                                 = array();

		$this->ledger  = new Claim_Failing_Ledger();
		$this->earn    = new Claim_Test_Earn_Handler(
			$this->ledger,
			new Credit_Test_Rules(
				array(
					array(
						'supabase_id' => 'r1',
						'name'        => '10%',
						'enabled'     => true,
						'priority'    => 0,
						'kind'        => 'percent',
						'value'       => 10,
						'conditions'  => array(),
					),
				)
			),
			new Credit_Test_Eligibility()
		);
		$this->service = new Claim_Test_Service( $this->earn );

		$this->service->clock              = strtotime( '2026-12-02 15:00:00 UTC' );
		$this->service->users[ self::UID ] = (object) array(
			'ID'         => self::UID,
			'user_email' => self::EMAIL,
			'first_name' => 'Anna',
		);
		$this->service->orders             = array(
			$this->guest_order( 101, 1000 ),
			$this->guest_order( 102, 2000 ),
		);
		$this->raw                         = str_repeat( 'ab', 32 );
		$this->service->issue_token( self::UID, self::EMAIL );
	}

	protected function tearDown(): void {
		$GLOBALS['__test_price_decimals'] = 2;
		StoreDash_Helpers::$logs          = array();
		unset(
			$GLOBALS['__seo_options'][ Settings::OPTION ],
			$GLOBALS['__seo_options'][ Settings::ENABLED_AT_OPTION ],
			$GLOBALS['sd_test_user_lookup']
		);
	}

	/** Completed guest order from before credit was switched on: only a claim can earn it. */
	private function guest_order( int $id, float $total, string $status = 'completed', string $created = '2026-06-01 10:00:00' ): Claim_Test_Order {
		$order                = new Claim_Test_Order();
		$order->id            = $id;
		$order->total         = $total;
		$order->status        = $status;
		$order->customer_id   = 0;
		$order->billing_email = self::EMAIL;
		$order->date_created  = new DateTime( $created, new DateTimeZone( 'UTC' ) );
		$order->lines         = array( new Credit_Test_Line( $total, 0.0, new WC_Product( 7 ) ) );
		return $order;
	}

	private function redeem(): array {
		return $this->service->redeem( self::UID, $this->raw, '' );
	}

	public function test_a_failed_ledger_write_answers_failed_and_the_same_link_finishes_it(): void {
		$this->ledger->fail = array( 'earn:101' );

		$this->assertSame(
			array(
				'status' => 'failed',
				'orders' => 2,
				'earned' => 1,
				'amount' => 200.0,
			),
			$this->redeem(),
			'the other order still earns'
		);
		$this->assertSame( array( 101 ), $this->service->unfinished[ self::UID ] );

		$this->ledger->fail = array();
		$this->assertSame(
			array(
				'status' => 'ok',
				'orders' => 1,
				'earned' => 1,
				'amount' => 100.0,
			),
			$this->redeem()
		);
		$this->assertSame( array(), $this->service->unfinished[ self::UID ] );
		$this->assertSame( 300.0, $this->ledger->balance_for_user( self::UID ) );
		$this->assertCount( 2, $this->ledger->rows, 'each order earned once' );

		$this->assertSame( 'used', $this->redeem()['status'], 'done: the link is spent' );
		$this->assertCount( 2, $this->ledger->rows );
	}

	public function test_a_listener_that_throws_after_the_link_was_saved_does_not_cost_the_credit(): void {
		$this->service->throw_on_link = array( 101 => 'after_save' );

		$result = $this->redeem();

		$this->assertSame( 'ok', $result['status'] );
		$this->assertSame( 2, $result['earned'] );
		$this->assertSame( 300.0, $this->ledger->balance_for_user( self::UID ) );
		$this->assertCount( 1, StoreDash_Helpers::$logs, 'the error is logged' );
	}

	public function test_an_order_that_cannot_be_linked_does_not_stop_the_next_one(): void {
		$this->service->throw_on_link = array( 101 => 'before_save' );

		$result = $this->redeem();
		$this->assertSame( 'failed', $result['status'] );
		$this->assertSame( 1, $result['earned'], '102 is done' );
		$this->assertSame( 0, $this->service->orders[0]->customer_id );
		$this->assertNull( $this->ledger->find_by_idem( 'earn:101' ), 'an order that was not linked earns nothing' );

		$this->service->throw_on_link = array();
		$this->assertSame( 'ok', $this->redeem()['status'] );
		$this->assertSame( 300.0, $this->ledger->balance_for_user( self::UID ) );
	}

	public function test_an_in_transit_order_that_cannot_be_linked_is_failed_but_not_remembered(): void {
		$this->service->orders        = array( $this->guest_order( 103, 1000, 'processing', '2026-11-30 10:00:00' ) );
		$this->service->throw_on_link = array( 103 => 'before_save' );

		$this->assertSame( 'failed', $this->redeem()['status'] );
		$this->assertSame( array(), $this->service->unfinished[ self::UID ] ?? array(), 'still a guest order, so the retry finds it by itself' );

		$this->service->throw_on_link = array();
		$this->assertSame( 'ok', $this->redeem()['status'] );
		$this->assertSame( self::UID, $this->service->orders[0]->customer_id );
	}

	public function test_an_order_that_earns_nothing_is_not_a_failure(): void {
		$this->service->orders = array( $this->guest_order( 104, 0 ) );

		$this->assertSame( 'ok', $this->redeem()['status'] );
		$this->assertSame( array(), $this->service->unfinished[ self::UID ] );
	}

	/** A remembered order that changed hands, email or status, or earned meanwhile, is dropped untouched. */
	public function test_a_remembered_order_is_checked_again_before_the_retry(): void {
		$other                 = $this->guest_order( 201, 1000 );
		$other->customer_id    = 7;
		$email                 = $this->guest_order( 202, 1000 );
		$email->billing_email  = 'other@example.com';
		$cancelled             = $this->guest_order( 203, 1000, 'cancelled' );
		$earned                = $this->guest_order( 204, 1000 );
		$earned->customer_id   = self::UID;
		$earned->meta          = array( '_storedash_credit_earned' => '100' );
		$this->service->orders = array( $other, $email, $cancelled, $earned );

		$this->service->unfinished[ self::UID ] = array( 201, 202, 203, 204, 999 );

		$result = $this->redeem();

		$this->assertSame( 'ok', $result['status'] );
		$this->assertSame( 0, $result['orders'] );
		$this->assertSame( array(), $this->ledger->rows );
		$this->assertSame( 7, $other->customer_id );
		$this->assertSame( 0, $email->customer_id );
		$this->assertSame( 0, $cancelled->customer_id );
		$this->assertSame( array(), $this->service->unfinished[ self::UID ] );
	}

	public function test_a_token_issued_during_the_claim_is_not_touched(): void {
		$this->ledger->fail = array( 'earn:101' );
		$service            = $this->service;
		$newer              = array(
			'hash'    => 'newer',
			'email'   => self::EMAIL,
			'expires' => $service->clock + 60,
			'used'    => 5,
		);
		$service->on_unfinished_write = static function () use ( $service, $newer ) {
			$service->tokens[ self::UID ] = $newer;
		};

		$this->assertSame( 'failed', $this->redeem()['status'] );
		$this->assertSame( $newer, $service->tokens[ self::UID ] );
	}

	public function test_verified_email_keeps_the_link_open_when_an_order_failed(): void {
		$this->ledger->fail = array( 'earn:101' );

		$result = $this->service->on_email_verified( self::UID );
		$this->assertSame( 1, $result['failed'] );
		$this->assertSame( 'ok', $this->service->verify( self::UID, $this->raw ) );

		$this->ledger->fail = array();
		$this->assertSame( 100.0, $this->redeem()['amount'] );
		$this->assertSame( 300.0, $this->ledger->balance_for_user( self::UID ) );
	}

	public function test_controller_answers_500_with_its_own_reason(): void {
		$this->ledger->fail  = array( 'earn:101' );
		$controller          = new Claim_Test_Controller( $this->service );
		$controller->user_id = self::UID;

		$response = $controller->claim( new Claim_Test_Request( array( 'token' => $this->raw ) ) );

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 'storedash_credit_claim_failed', $response->get_error_code() );
		$this->assertSame( 500, $response->data['status'] );
		$this->assertSame( 'failed', $response->data['claim_status'] );
		$this->assertSame( 'Some orders could not be added. Please open the link again.', Credit_Claim_Controller::failure_message( Claim_Service::RESULT_FAILED ) );
	}
}
