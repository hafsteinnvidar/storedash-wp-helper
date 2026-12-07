<?php
/**
 * The claim estimate scores past guest orders as the account that will own
 * them. The claim itself links each order to the account first and then
 * earns, so rules gated on the account (customer role, first order) must see
 * the same customer in the estimate — otherwise a role-gated store never
 * sends the claim email, or sends it with the wrong amount
 * (audit 2026-12-07 MF-26).
 *
 * @package StoreDash\Tests\Credit
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Credit\Settings;

require_once __DIR__ . '/Claim_ServiceTest.php'; // Real Claim_Service + doubles.

/**
 * Exposes build_context() with the "as account" argument.
 */
class Claim_Context_Earn_Handler extends Claim_Test_Earn_Handler {
	public function ctx_as( $order, int $user_id ) {
		return $this->build_context( $order, $user_id );
	}
}

/**
 * @covers \StoreDash\Credit\Engine\Claim_Service::estimate
 * @covers \StoreDash\Credit\Engine\Claim_Service::request_claim
 * @covers \StoreDash\Credit\Engine\Earn_Handler::calculate
 */
class Claim_Estimate_Account_ContextTest extends TestCase {

	const EMAIL = 'anna@example.com';
	const UID   = 42;

	/** @var Memory_Ledger */
	private $ledger;

	protected function setUp(): void {
		$GLOBALS['__test_price_decimals']                        = 0;
		$GLOBALS['__seo_options'][ Settings::OPTION ]            = array(
			'enabled'                => true,
			'earn_on_status'         => 'completed',
			'claim_past_orders'      => true,
			'claim_past_orders_days' => 365,
		);
		$GLOBALS['__seo_options'][ Settings::ENABLED_AT_OPTION ] = '2026-11-25 00:00:00';
		$GLOBALS['__credit_test_orders_query']                   = null;
		$GLOBALS['__credit_test_orders_args']                    = null;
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
		$this->ledger = new Memory_Ledger();
	}

	protected function tearDown(): void {
		$GLOBALS['__test_price_decimals'] = 2;
		unset(
			$GLOBALS['__seo_options'][ Settings::OPTION ],
			$GLOBALS['__seo_options'][ Settings::ENABLED_AT_OPTION ],
			$GLOBALS['__credit_test_orders_query'],
			$GLOBALS['__credit_test_orders_args'],
			$GLOBALS['sd_test_user_lookup']
		);
	}

	private function rule( string $id, float $percent, int $priority, array $conditions ): array {
		return array(
			'supabase_id' => $id,
			'name'        => $id,
			'enabled'     => true,
			'priority'    => $priority,
			'kind'        => 'percent',
			'value'       => $percent,
			'conditions'  => $conditions,
		);
	}

	private function guest_order( int $id, float $total ): Claim_Test_Order {
		$order                = new Claim_Test_Order();
		$order->id            = $id;
		$order->total         = $total;
		$order->status        = 'completed';
		$order->customer_id   = 0;
		$order->billing_email = self::EMAIL;
		$order->date_created  = new DateTime( '2026-06-01 10:00:00', new DateTimeZone( 'UTC' ) );
		$order->lines         = array( new Credit_Test_Line( $total, 0.0, new WC_Product( 7 ) ) );
		return $order;
	}

	private function service( array $rules ): Claim_Test_Service {
		$earn                         = new Claim_Context_Earn_Handler( $this->ledger, new Credit_Test_Rules( $rules ), new Credit_Test_Eligibility() );
		$service                      = new Claim_Test_Service( $earn );
		$service->clock               = strtotime( '2026-12-02 15:00:00 UTC' );
		$service->users[ self::UID ]  = (object) array(
			'ID'         => self::UID,
			'user_email' => self::EMAIL,
			'first_name' => 'Anna',
		);
		$service->orders              = array( $this->guest_order( 101, 1000 ) );
		return $service;
	}

	public function test_role_gated_rule_still_sends_the_claim_email(): void {
		$service = $this->service( array( $this->rule( 'customers', 10, 0, array( 'customer_roles' => array( 'customer' ) ) ) ) );

		$claim = $service->request_claim( self::UID );

		$this->assertNotNull( $claim, 'the estimate must score the guest order with the account\'s roles' );
		$this->assertSame( 1, $claim['order_count'] );
		$this->assertSame( '100.00', $claim['estimated_amount'] );
		$this->assertCount( 1, $service->sent, 'credit.claim_requested is sent' );
		$this->assertSame( array(), $this->ledger->rows, 'the estimate writes nothing' );
		$this->assertSame( 0, $service->orders[0]->customer_id, 'the estimate links nothing' );
	}

	public function test_estimate_matches_what_the_claim_earns_when_a_role_rule_outranks_an_open_one(): void {
		$service = $this->service(
			array(
				$this->rule( 'everyone', 5, 0, array() ),
				$this->rule( 'customers', 10, 10, array( 'customer_roles' => array( 'customer' ) ) ),
			)
		);

		$claim  = $service->request_claim( self::UID );
		$result = $service->claim( self::UID );

		$this->assertSame( 100.0, $result['amount'], 'control: the claim earns from the role rule' );
		$this->assertSame( '100.00', $claim['estimated_amount'], 'the emailed estimate is what the claim earns' );
	}

	public function test_role_rule_for_another_role_sends_nothing(): void {
		$service = $this->service( array( $this->rule( 'wholesale', 10, 0, array( 'customer_roles' => array( 'wholesale' ) ) ) ) );

		$this->assertNull( $service->request_claim( self::UID ) );
		$this->assertSame( array(), $service->sent );
		$this->assertSame( 0, $service->claim( self::UID )['earned'], 'control: the claim earns nothing either' );
	}

	public function test_estimate_without_an_account_still_scores_the_order_as_a_guest(): void {
		$service = $this->service( array( $this->rule( 'customers', 10, 0, array( 'customer_roles' => array( 'customer' ) ) ) ) );

		$this->assertSame( 0, $service->estimate( self::EMAIL )['order_count'], 'no account given → no roles, as before' );
		$this->assertSame( 1, $service->estimate( self::EMAIL, self::UID )['order_count'] );
	}

	public function test_context_as_account_uses_its_roles_and_id_for_a_guest_order(): void {
		$earn  = new Claim_Context_Earn_Handler( $this->ledger, new Credit_Test_Rules( array() ), new Credit_Test_Eligibility() );
		$order = $this->guest_order( 101, 1000 );

		$guest = $earn->ctx_as( $order, 0 );
		$this->assertSame( array(), $guest['roles'] );
		( $guest['is_first_order'] )();
		$this->assertSame( array( self::EMAIL ), $GLOBALS['__credit_test_orders_args']['customer'] );

		$as_account = $earn->ctx_as( $order, self::UID );
		$this->assertSame( array( 'customer' ), $as_account['roles'] );
		( $as_account['is_first_order'] )();
		$this->assertSame( array( self::UID, self::EMAIL ), $GLOBALS['__credit_test_orders_args']['customer'], 'same lookup as after the order is linked' );
		$this->assertSame( 0, $order->customer_id, 'the order itself is untouched' );
	}
}
