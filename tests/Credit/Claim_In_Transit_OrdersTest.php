<?php
/**
 * A guest order still on its way to the earn status when the shopper
 * registers (bought as a guest, made an account before the parcel shipped).
 *
 * Before: such an order was never claimable — no claim email when it was the
 * only one, and never linked — so on completion Earn_Handler skipped it as a
 * guest order and it earned nothing (audit 2026-12-14 CI-2).
 *
 * Now the claim links it without earning, and Earn_Handler's normal status
 * hook earns it when it gets there. The claim email counts it only when that
 * hook would really earn it: the hook skips orders created before credit was
 * switched on, so those stay out (not counted, not linked).
 *
 * @package StoreDash\Tests\Credit
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Credit\Credit_Webhook;
use StoreDash\Credit\Engine\Earn_Handler;
use StoreDash\Credit\Settings;

require_once __DIR__ . '/Claim_ServiceTest.php'; // Real Claim_Service + doubles.

/**
 * @covers \StoreDash\Credit\Engine\Claim_Service::eligible_orders
 * @covers \StoreDash\Credit\Engine\Claim_Service::in_transit_statuses
 * @covers \StoreDash\Credit\Engine\Claim_Service::estimate
 * @covers \StoreDash\Credit\Engine\Claim_Service::claim
 * @covers \StoreDash\Credit\Engine\Claim_Service::request_claim
 * @covers \StoreDash\Credit\Credit_Webhook::claim_payload
 */
class Claim_In_Transit_OrdersTest extends TestCase {

	const EMAIL = 'anna@example.com';
	const UID   = 42;

	/** @var Memory_Ledger */
	private $ledger;
	/** @var Claim_Test_Service */
	private $service;
	/** @var Claim_Test_Earn_Handler */
	private $earn;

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
			if ( 'id' === $field && self::UID === (int) $value ) {
				return (object) array(
					'ID'         => self::UID,
					'user_email' => self::EMAIL,
					'roles'      => array( 'customer' ),
				);
			}
			return false;
		};

		$this->ledger  = new Memory_Ledger();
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
	}

	protected function tearDown(): void {
		$GLOBALS['__test_price_decimals'] = 2;
		unset(
			$GLOBALS['__seo_options'][ Settings::OPTION ],
			$GLOBALS['__seo_options'][ Settings::ENABLED_AT_OPTION ],
			$GLOBALS['sd_test_user_lookup']
		);
	}

	/** Guest order placed after credit was switched on, unless `$created` says otherwise. */
	private function guest_order( int $id, float $total, string $status, string $created = '2026-11-30 10:00:00' ): Claim_Test_Order {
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

	private function eligible_ids(): array {
		return array_map(
			static function ( $o ) {
				return $o->get_id();
			},
			$this->service->eligible_orders( self::EMAIL )
		);
	}

	public function test_in_transit_statuses_follow_the_earn_setting(): void {
		$this->assertSame( array( 'processing', 'on-hold' ), $this->service::in_transit_statuses( array( 'earn_on_status' => 'completed' ) ) );
		$this->assertSame( array( 'on-hold' ), $this->service::in_transit_statuses( array( 'earn_on_status' => 'processing' ) ) );
		$this->assertSame( array( 'processing', 'on-hold' ), $this->service::in_transit_statuses( array() ), 'default earn status is completed' );
	}

	public function test_a_lone_in_transit_order_gets_the_claim_email_is_linked_and_earns_on_completion(): void {
		$order                 = $this->guest_order( 201, 5000, 'processing' );
		$this->service->orders = array( $order );

		$claim = $this->service->request_claim( self::UID );

		$this->assertNotNull( $claim, 'before: no token, no email for the most common claim case' );
		$this->assertSame( 1, $claim['order_count'] );
		$this->assertSame( '500.00', $claim['estimated_amount'] );

		$result = $this->service->redeem( self::UID, str_repeat( 'ab', 32 ), '' );

		$this->assertSame(
			array(
				'status' => 'ok',
				'orders' => 1,
				'earned' => 0,
				'amount' => 0.0,
			),
			$result,
			'linked now, nothing earned yet'
		);
		$this->assertSame( self::UID, $order->customer_id );
		$this->assertSame( array(), $this->ledger->rows );
		$this->assertSame( '', (string) $order->get_meta( Earn_Handler::META_EARNED, true ) );
		$this->assertSame( array(), $this->earn->events );

		// The order completes: Earn_Handler's own status hook path (no claim flag).
		$order->status = 'completed';
		$earned        = $this->earn->maybe_earn( $order, Settings::get() );

		$this->assertNotNull( $earned, 'the credit the email counted does arrive' );
		$this->assertEquals( 500.0, (float) $earned['row']->amount );
		$this->assertSame( self::UID, (int) $earned['row']->user_id );
		$this->assertSame( array( array( 'earned', 'earn:201' ) ), $this->earn->events, 'a normal earn: credit.earned' );
	}

	public function test_on_hold_orders_are_in_transit_under_both_earn_settings(): void {
		$this->service->orders = array( $this->guest_order( 202, 1000, 'on-hold' ) );
		$this->assertSame( array( 202 ), $this->eligible_ids() );

		$GLOBALS['__seo_options'][ Settings::OPTION ]['earn_on_status'] = 'processing';
		$this->assertSame( array( 202 ), $this->eligible_ids() );

		$result = $this->service->claim( self::UID );
		$this->assertSame( 1, $result['orders'] );
		$this->assertSame( 0, $result['earned'], 'on-hold is before the processing earn status' );
		$this->assertSame( array(), $this->ledger->rows );
	}

	public function test_processing_order_is_earned_by_the_claim_when_processing_is_the_earn_status(): void {
		$GLOBALS['__seo_options'][ Settings::OPTION ]['earn_on_status'] = 'processing';
		$this->service->orders = array( $this->guest_order( 203, 1000, 'processing' ) );

		$result = $this->service->claim( self::UID );

		$this->assertSame( 1, $result['earned'], 'unchanged: at the earn status, so the claim earns it' );
		$this->assertSame( array( array( 'claimed', 'earn:203' ) ), $this->earn->events );
	}

	/**
	 * The earn hook skips orders created before credit was switched on, so an
	 * in-transit order from before then would be linked and never earn. It is
	 * left alone: not counted in the email, not linked.
	 */
	public function test_in_transit_order_from_before_credit_was_switched_on_is_left_alone(): void {
		$old                   = $this->guest_order( 204, 5000, 'processing', '2026-11-20 10:00:00' );
		$this->service->orders = array( $old );

		$this->assertSame( array(), $this->eligible_ids() );
		$this->assertNull( $this->service->request_claim( self::UID ), 'no email promising credit that would not come' );
		$this->assertSame( array(), $this->service->tokens );
		$this->assertSame( 0, $this->service->claim( self::UID )['orders'] );
		$this->assertSame( 0, $old->customer_id, 'not linked' );

		// Control: this is the guard the estimate mirrors.
		$old->customer_id = self::UID;
		$old->status      = 'completed';
		$this->assertNull( $this->earn->maybe_earn( $old, Settings::get() ), 'the earn hook would skip it' );
	}

	public function test_in_transit_orders_are_left_alone_when_the_enabled_date_is_unknown(): void {
		unset( $GLOBALS['__seo_options'][ Settings::ENABLED_AT_OPTION ] );
		$this->service->orders = array(
			$this->guest_order( 205, 5000, 'processing' ),
			$this->guest_order( 206, 1000, 'completed' ),
		);

		$this->assertSame( array( 206 ), $this->eligible_ids(), 'the earn hook earns nothing without the date; the claim of a completed order is unchanged' );
	}

	public function test_email_counts_in_transit_and_completed_orders_and_the_claim_earns_only_the_completed(): void {
		$done                  = $this->guest_order( 207, 1000, 'completed', '2026-06-01 10:00:00' );
		$moving                = $this->guest_order( 208, 2000, 'processing' );
		$unpaid                = $this->guest_order( 209, 4000, 'pending' );
		$this->service->orders = array( $done, $moving, $unpaid );

		$claim = $this->service->request_claim( self::UID );
		$this->assertSame( 2, $claim['order_count'] );
		$this->assertSame( '300.00', $claim['estimated_amount'] );

		$result = $this->service->claim( self::UID );
		$this->assertSame( 2, $result['orders'] );
		$this->assertSame( 1, $result['earned'] );
		$this->assertSame( 100.0, $result['amount'] );
		$this->assertSame( self::UID, $moving->customer_id );
		$this->assertSame( 0, $unpaid->customer_id, 'pending (unpaid) orders are not claimed' );

		$this->assertSame( 0, $this->service->claim( self::UID )['orders'], 'safe to repeat' );
	}

	/**
	 * The email must say which part of the amount only comes later: the
	 * in-transit orders earn on completion, not when the shopper taps Claim.
	 */
	public function test_estimate_and_claim_request_carry_the_part_that_arrives_later(): void {
		$this->service->orders = array(
			$this->guest_order( 210, 1000, 'completed', '2026-06-01 10:00:00' ),
			$this->guest_order( 211, 2000, 'processing' ),
			$this->guest_order( 212, 500, 'on-hold' ),
		);

		$estimate = $this->service->estimate( self::EMAIL, self::UID );
		$this->assertSame( 3, $estimate['order_count'] );
		$this->assertSame( 350.0, $estimate['amount'], 'total still counts every order' );
		$this->assertSame( 2, $estimate['pending_order_count'] );
		$this->assertSame( 250.0, $estimate['pending_amount'] );

		$claim = $this->service->request_claim( self::UID );
		$this->assertSame( '350.00', $claim['estimated_amount'] );
		$this->assertSame( 2, $claim['pending_order_count'] );
		$this->assertSame( '250.00', $claim['pending_amount'] );

		$body = Credit_Webhook::claim_payload( $claim, '123', 'https://x', '2026-12-02 15:00:00' );
		$this->assertSame( 2, $body['claim']['pending_order_count'] );
		$this->assertSame( '250.00', $body['claim']['pending_amount'] );
	}

	public function test_pending_is_zero_when_nothing_is_in_transit(): void {
		$this->service->orders = array( $this->guest_order( 213, 1000, 'completed', '2026-06-01 10:00:00' ) );

		$estimate = $this->service->estimate( self::EMAIL, self::UID );
		$this->assertSame( 0, $estimate['pending_order_count'] );
		$this->assertSame( 0.0, $estimate['pending_amount'] );

		$claim = $this->service->request_claim( self::UID );
		$this->assertSame( 0, $claim['pending_order_count'] );
		$this->assertSame( '0.00', $claim['pending_amount'] );
	}

	public function test_processing_is_not_pending_when_processing_is_the_earn_status(): void {
		$GLOBALS['__seo_options'][ Settings::OPTION ]['earn_on_status'] = 'processing';
		$this->service->orders = array(
			$this->guest_order( 214, 1000, 'processing' ),
			$this->guest_order( 215, 2000, 'on-hold' ),
		);

		$estimate = $this->service->estimate( self::EMAIL, self::UID );
		$this->assertSame( 2, $estimate['order_count'] );
		$this->assertSame( 1, $estimate['pending_order_count'], 'only on-hold waits for the earn status' );
		$this->assertSame( 200.0, $estimate['pending_amount'] );
	}

	public function test_claim_body_from_an_old_shaped_claim_defaults_pending_to_zero(): void {
		$body = Credit_Webhook::claim_payload(
			array(
				'user_id'          => 42,
				'email'            => 'a@b.is',
				'first_name'       => 'Anna',
				'claim_url'        => 'https://x/c',
				'expires_at'       => '2026-12-09T15:00:00Z',
				'order_count'      => 1,
				'estimated_amount' => '10.00',
				'currency'         => 'ISK',
				'token_id'         => 'abcdef012345',
			),
			'123',
			'https://x',
			'2026-12-02 15:00:00'
		);
		$this->assertSame( 0, $body['claim']['pending_order_count'] );
		$this->assertSame( '0', $body['claim']['pending_amount'] );
	}
}
