<?php
/**
 * Block checkout's "create account after checkout" (order confirmation page).
 *
 * WooCommerce creates the account first — `wc_create_new_customer()` with
 * `source` = `delayed-account-creation`, which fires
 * `woocommerce_created_customer` — and only then links the order just placed
 * to it. At hook time that order is still a guest order with the same email,
 * so the claim email counted it; by the time the shopper pressed "Claim" it
 * was already linked and the claim reported 0 orders (audit 2026-12-14 CI-27).
 *
 * For that source the claim request now waits for the end of the PHP request,
 * when the order just placed belongs to the account.
 *
 * Linking changes no status, so the order just placed also runs through the
 * normal earn at that point: its status hooks already ran while it was a guest
 * order (audit 2026-12-24 CI-16).
 *
 * @package StoreDash\Tests\Credit
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Credit\Engine\Claim_Service;
use StoreDash\Credit\Settings;

require_once __DIR__ . '/Claim_ServiceTest.php'; // Real Claim_Service + doubles.

/**
 * @covers \StoreDash\Credit\Engine\Claim_Service::on_created_customer
 * @covers \StoreDash\Credit\Engine\Claim_Service::request_claim
 */
class Claim_Delayed_Account_CreationTest extends TestCase {

	const EMAIL = 'anna@example.com';
	const UID   = 42;

	/** @var Claim_Test_Service */
	private $service;
	/** @var Memory_Ledger */
	private $ledger;
	/** @var Claim_Test_Earn_Handler */
	private $earn;

	protected function setUp(): void {
		$GLOBALS['__test_price_decimals']                        = 0;
		$GLOBALS['__seo_options'][ Settings::OPTION ]            = array(
			'enabled'                => true,
			'earn_on_status'         => 'processing',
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
			$GLOBALS['sd_test_user_lookup'],
			$GLOBALS['__test_wc_order']
		);
	}

	private function guest_order( int $id, float $total, string $status, string $created ): Claim_Test_Order {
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

	/** The order just placed: paid, still a guest order when the hook fires. */
	private function just_placed(): Claim_Test_Order {
		return $this->guest_order( 301, 5000, 'processing', '2026-12-02 14:58:00' );
	}

	/** What WooCommerce passes as the hook's second argument. */
	private function delayed(): array {
		return array(
			'user_email' => self::EMAIL,
			'source'     => Claim_Service::SOURCE_DELAYED_ACCOUNT,
		);
	}

	/** End of the request: WooCommerce has linked the order, then `shutdown` runs. */
	private function finish_request( Claim_Test_Order $linked ): void {
		$linked->customer_id        = self::UID;
		$GLOBALS['__test_wc_order'] = $linked; // What Earn_Handler::on_status() loads.
		foreach ( $this->service->deferred as $callback ) {
			$callback();
		}
	}

	public function test_the_order_just_placed_is_not_emailed_as_a_past_order(): void {
		$order                 = $this->just_placed();
		$this->service->orders = array( $order );

		$this->assertNotNull( $this->service->estimate( self::EMAIL, self::UID )['orders'][0] ?? null, 'control: at hook time it looks like a claimable past order' );

		$this->assertNull( $this->service->on_created_customer( self::UID, $this->delayed() ) );
		$this->assertSame( array(), $this->service->sent, 'nothing sent while the order is still a guest order' );
		$this->assertSame( array(), $this->service->tokens );
		$this->assertCount( 1, $this->service->deferred );

		$this->finish_request( $order );

		$this->assertSame( array(), $this->service->sent, 'it was the only order: no claim email' );
		$this->assertSame( array(), $this->service->tokens, 'and no token' );
	}

	public function test_same_under_the_completed_earn_status_where_the_order_is_in_transit(): void {
		$GLOBALS['__seo_options'][ Settings::OPTION ]['earn_on_status'] = 'completed';
		$order                 = $this->just_placed();
		$this->service->orders = array( $order );

		$this->service->on_created_customer( self::UID, $this->delayed() );
		$this->finish_request( $order );

		$this->assertSame( array(), $this->service->sent );
	}

	public function test_real_past_orders_are_still_emailed_without_the_one_just_placed(): void {
		$past                  = $this->guest_order( 300, 1000, 'completed', '2026-06-01 10:00:00' );
		$order                 = $this->just_placed();
		$this->service->orders = array( $past, $order );

		$this->service->on_created_customer( self::UID, $this->delayed() );
		$this->finish_request( $order );

		$this->assertCount( 1, $this->service->sent );
		$this->assertSame( 1, $this->service->sent[0]['order_count'], 'before: 2' );
		$this->assertSame( '100.00', $this->service->sent[0]['estimated_amount'], 'before: 600.00' );

		$result = $this->service->redeem( self::UID, str_repeat( 'ab', 32 ), '' );
		$this->assertSame( 1, $result['orders'], 'the claim gives what the email said' );
		$this->assertSame( 100.0, $result['amount'] );
	}

	public function test_other_account_sources_are_not_put_off(): void {
		$this->service->orders = array( $this->guest_order( 300, 1000, 'completed', '2026-06-01 10:00:00' ) );

		$this->assertNotNull( $this->service->on_created_customer( self::UID, array( 'source' => 'store-api' ) ) );
		$this->assertNotNull( $this->service->on_created_customer( self::UID, array( 'source' => 'unknown' ) ) );
		$this->assertNotNull( $this->service->on_created_customer( self::UID ), 'hook fired with the id only' );
		$this->assertNotNull( $this->service->on_created_customer( self::UID, null ) );

		$this->assertSame( array(), $this->service->deferred );
		$this->assertCount( 4, $this->service->sent );
	}

	public function test_the_put_off_request_never_throws(): void {
		$past                         = $this->guest_order( 300, 1000, 'completed', '2026-06-01 10:00:00' );
		$order                        = $this->just_placed();
		$this->service->orders        = array( $past, $order );
		$this->service->throw_on_send = true;

		$this->assertNull( $this->service->on_created_customer( self::UID, $this->delayed() ) );
		$this->finish_request( $order );

		$this->assertSame( array(), $this->service->sent );
	}

	// ----- The order just placed earns (CI-16) ----------------------------

	/** Place an order in `$status`, create the account from the confirmation page, finish the request. */
	private function create_account_after( string $status, string $created = '2026-12-02 14:58:00' ): Claim_Test_Order {
		$order                 = $this->guest_order( 301, 5000, $status, $created );
		$this->service->orders = array( $order );
		$this->assertNull( $this->earn->maybe_earn( $order, Settings::get() ), 'control: the status hook ran while it was a guest order' );

		$this->service->on_created_customer( self::UID, $this->delayed() );
		$this->assertSame( array(), $this->ledger->rows, 'nothing before WooCommerce links the order' );
		$this->finish_request( $order );
		return $order;
	}

	public function earn_settings(): array {
		return array(
			'earn on processing'             => array( 'processing', true ),
			'earn on completed'              => array( 'completed', true ),
			'earn on processing, claims off' => array( 'processing', false ),
			'earn on completed, claims off'  => array( 'completed', false ),
		);
	}

	/**
	 * @dataProvider earn_settings
	 */
	public function test_an_already_completed_order_earns_once_when_it_is_linked( string $earn_on, bool $claims ): void {
		$GLOBALS['__seo_options'][ Settings::OPTION ]['earn_on_status']    = $earn_on;
		$GLOBALS['__seo_options'][ Settings::OPTION ]['claim_past_orders'] = $claims;

		$order = $this->create_account_after( 'completed' );

		$this->assertSame( array( array( 'earned', 'earn:301' ) ), $this->earn->events, 'a normal earn, so the shopper gets the normal email' );
		$this->assertSame( 500.0, $this->ledger->balance_for_user( self::UID ) );

		$this->earn->on_status( $order->get_id() );
		$this->assertCount( 1, $this->ledger->rows, 'a later status hook does not earn again' );
		$this->assertCount( 1, $this->earn->events );
	}

	public function test_a_processing_order_earns_only_when_processing_is_the_earn_status(): void {
		$this->create_account_after( 'processing' );
		$this->assertSame( array( array( 'earned', 'earn:301' ) ), $this->earn->events );
	}

	public function test_a_processing_order_waits_for_completion_under_the_completed_setting(): void {
		$GLOBALS['__seo_options'][ Settings::OPTION ]['earn_on_status'] = 'completed';

		$order = $this->create_account_after( 'processing' );
		$this->assertSame( array(), $this->ledger->rows );

		$order->status = 'completed';
		$this->earn->on_status( $order->get_id() );
		$this->assertSame( array( array( 'earned', 'earn:301' ) ), $this->earn->events );
	}

	public function test_nothing_is_earned_with_credit_off_or_for_an_order_from_before_it_was_on(): void {
		$this->create_account_after( 'completed', '2026-11-20 10:00:00' );
		$this->assertSame( array(), $this->ledger->rows, 'before the enabled-at date' );

		$GLOBALS['__seo_options'][ Settings::OPTION ]['enabled'] = false;
		$this->service->deferred                                 = array();
		$this->create_account_after( 'completed' );
		$this->assertSame( array(), $this->ledger->rows, 'credit off' );
	}

	public function test_a_failing_earn_does_not_stop_the_claim_email(): void {
		$past                       = $this->guest_order( 300, 1000, 'completed', '2026-06-01 10:00:00' );
		$order                      = $this->just_placed();
		$this->service->orders      = array( $past, $order );
		$this->earn->throw_on_event = true;
		StoreDash_Helpers::$logs    = array();

		$this->service->on_created_customer( self::UID, $this->delayed() );
		$this->finish_request( $order );

		$this->assertCount( 1, StoreDash_Helpers::$logs );
		$this->assertCount( 1, $this->service->sent, 'the older order is still emailed' );
	}
}
