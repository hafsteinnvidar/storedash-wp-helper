<?php
/**
 * "Claim past orders" (plan rewards-credit-accounts-only-claim-2026-12-02):
 * settings, eligibility + estimate (no writes), token (hash only, 7 days,
 * single use, bound to the email), the `credit.claim_requested` contract body,
 * redeeming the token for the logged-in account only (link orders + earn each
 * once; another account's token is refused), the POST controller and the
 * WooCommerce 11 verified-email path.
 *
 * Real Claim_Service / Earn_Handler / Ledger logic; WordPress access goes
 * through the service's seams (double below). No network: the webhook seam
 * only records.
 *
 * @package StoreDash\Tests\Credit
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Credit\Controllers\Credit_Claim_Controller;
use StoreDash\Credit\Credit_Webhook;
use StoreDash\Credit\Engine\Claim_Service;
use StoreDash\Credit\Engine\Earn_Handler;
use StoreDash\Credit\Settings;

require_once __DIR__ . '/credit-engine-stubs.php';
require_once __DIR__ . '/Credit_ControllersTest.php'; // WP_REST_Request double.
require_once __DIR__ . '/../../inc/Credit/Engine/Claim_Service.php';
require_once __DIR__ . '/../../inc/Credit/Controllers/Credit_Claim_Controller.php';

if ( ! function_exists( 'do_action' ) ) {
	// Same semantics as tests/Seo/seo-stubs.php (whichever loads first wins).
	function do_action( $hook, ...$args ) {
		$GLOBALS['__seo_actions'][] = $hook;
	}
}

/** Order double: linkable to a customer. */
class Claim_Test_Order extends Credit_Test_Order {
	public $first_name = 'Anna';
	public function set_customer_id( $id ) {
		$this->customer_id = (int) $id;
	}
	public function get_billing_first_name() {
		return $this->first_name;
	}
}

/** Earn_Handler that records its ledger webhooks instead of sending them. */
class Claim_Test_Earn_Handler extends Earn_Handler {
	public $events         = array();
	public $throw_on_event = false;
	protected function send_webhook( string $event, $row ): void {
		if ( $this->throw_on_event ) {
			throw new \RuntimeException( 'webhook failed' );
		}
		$this->events[] = array( $event, $row->idem_key );
	}
}

/** Claim_Service with in-memory seams. */
class Claim_Test_Service extends Claim_Service {
	public $clock    = 1764680400; // 2025-12-02 13:00:00 UTC; overwritten per test.
	public $tokens   = array();
	public $users    = array();
	public $orders   = array();
	public $sent     = array();
	public $raw      = null;
	public $hits     = array();
	public $queries  = array();
	public $user_meta_values = array();
	public $throw_on_send    = false;
	public $deferred         = array();
	public $unfinished       = array();
	public $on_unfinished_write = null; // Runs in the middle of a claim.
	public $throw_on_link    = array(); // Order id => 'before_save' | 'after_save'.

	protected function read_unfinished( int $user_id ): array {
		return $this->unfinished[ $user_id ] ?? array();
	}
	protected function write_unfinished( int $user_id, array $order_ids ): void {
		$this->unfinished[ $user_id ] = $order_ids;
		if ( $this->on_unfinished_write ) {
			( $this->on_unfinished_write )();
		}
	}
	protected function load_order( int $order_id ) {
		foreach ( $this->orders as $order ) {
			if ( $order->get_id() === $order_id ) {
				return $order;
			}
		}
		return false;
	}
	protected function linked_order_ids( int $user_id ): array {
		$ids = array();
		foreach ( $this->orders as $order ) {
			if ( $user_id === (int) $order->get_customer_id() ) {
				$ids[] = $order->get_id();
			}
		}
		return $ids;
	}
	protected function link_order( \WC_Order $order, $user ): void {
		$throw = $this->throw_on_link[ $order->get_id() ] ?? '';
		if ( 'before_save' === $throw ) {
			throw new \RuntimeException( 'order save failed' );
		}
		parent::link_order( $order, $user );
		if ( 'after_save' === $throw ) {
			throw new \RuntimeException( 'listener failed' ); // As a woocommerce_update_new_customer_past_order listener would.
		}
	}
	protected function defer( callable $callback ): void {
		$this->deferred[] = $callback; // The test runs it, as the end of the request would.
	}
	protected function now(): int {
		return $this->clock;
	}
	protected function random_token(): string {
		return null !== $this->raw ? $this->raw : str_repeat( 'ab', 32 );
	}
	protected function get_user( int $user_id ) {
		return $this->users[ $user_id ] ?? null;
	}
	protected function read_token( int $user_id ) {
		return $this->tokens[ $user_id ] ?? null;
	}
	protected function write_token( int $user_id, array $token ): void {
		$this->tokens[ $user_id ] = $token;
	}
	protected function find_candidate_orders( string $email, int $since, array $statuses ): array {
		$this->queries[] = compact( 'email', 'since', 'statuses' );
		return $this->orders; // Unfiltered on purpose: eligible_orders() must re-check everything.
	}
	protected function user_meta( int $user_id, string $key ) {
		return $this->user_meta_values[ $user_id ][ $key ] ?? '';
	}
	protected function my_account_url(): string {
		return 'https://shop.example/my-account/';
	}
	protected function currency(): string {
		return 'ISK';
	}
	protected function send_webhook( array $claim ): bool {
		if ( $this->throw_on_send ) {
			throw new \RuntimeException( 'boom' );
		}
		$this->sent[] = $claim;
		return true;
	}
	protected function rate_limit_ok( string $bucket ): bool {
		$this->hits[ $bucket ] = ( $this->hits[ $bucket ] ?? 0 ) + 1;
		return $this->hits[ $bucket ] <= self::RATE_MAX;
	}
}

/** Controller with the auth seams pinned. */
class Claim_Test_Controller extends Credit_Claim_Controller {
	public $user_id      = 0;
	public $consumer_key = false;
	protected function current_user_id(): int {
		return $this->user_id;
	}
	protected function authenticated_by_consumer_key(): bool {
		return $this->consumer_key;
	}
}

/** Request double with params. */
class Claim_Test_Request extends WP_REST_Request {
	public $params = array();
	public function __construct( array $params = array() ) {
		$this->params = $params;
	}
	public function get_param( $key ) {
		return $this->params[ $key ] ?? null;
	}
}

/**
 * @covers \StoreDash\Credit\Engine\Claim_Service
 * @covers \StoreDash\Credit\Controllers\Credit_Claim_Controller
 * @covers \StoreDash\Credit\Credit_Webhook::claim_payload
 * @covers \StoreDash\Credit\Settings::normalize
 */
class Claim_ServiceTest extends TestCase {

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
		// Credit switched on long after the past orders: the claim still covers them.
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

		$this->service->clock               = strtotime( '2026-12-02 15:00:00 UTC' );
		$this->service->users[ self::UID ]  = (object) array(
			'ID'         => self::UID,
			'user_email' => 'Anna@Example.com',
			'first_name' => 'Anna',
		);
	}

	protected function tearDown(): void {
		$GLOBALS['__test_price_decimals'] = 2;
		unset(
			$GLOBALS['__seo_options'][ Settings::OPTION ],
			$GLOBALS['__seo_options'][ Settings::ENABLED_AT_OPTION ],
			$GLOBALS['__seo_options']['storedash_storefront_url'],
			$GLOBALS['sd_test_user_lookup']
		);
	}

	private function order( int $id, float $total, array $over = array() ): Claim_Test_Order {
		$order                = new Claim_Test_Order();
		$order->id            = $id;
		$order->total         = $total;
		$order->status        = $over['status'] ?? 'completed';
		$order->customer_id   = $over['customer_id'] ?? 0;
		$order->billing_email = $over['email'] ?? ' ANNA@example.com ';
		$order->refunded      = $over['refunded'] ?? 0.0;
		$order->date_created  = new DateTime( $over['created'] ?? '2026-06-01 10:00:00', new DateTimeZone( 'UTC' ) );
		$order->meta          = $over['meta'] ?? array();
		$order->lines         = array( new Credit_Test_Line( $total, 0.0, new WC_Product( 7 ) ) );
		return $order;
	}

	/**
	 * Two eligible at the earn status (1000, 2000), one eligible but still in
	 * transit (106: linked on the claim, earns on completion) + one of every
	 * ineligible kind.
	 */
	private function seed_orders(): void {
		$this->service->orders = array(
			$this->order( 101, 1000 ),
			$this->order( 102, 2000 ),
			$this->order( 103, 5000, array( 'customer_id' => 7 ) ),                                   // Someone's account order.
			$this->order( 104, 5000, array( 'email' => 'other@example.com' ) ),                      // Other email.
			$this->order( 105, 5000, array( 'created' => '2025-11-01 00:00:00' ) ),                  // Outside 365 days.
			$this->order(
				106,
				5000,
				array(
					'status'  => 'processing',
					'created' => '2026-11-30 10:00:00',
				)
			),                                                                                         // In transit, placed after credit was switched on.
			$this->order( 107, 5000, array( 'meta' => array( Earn_Handler::META_EARNED => '500' ) ) ), // Already earned.
			$this->order( 108, 5000, array( 'refunded' => 5000.0 ) ),                                // Fully refunded.
			$this->order( 109, 5000, array( 'status' => 'cancelled' ) ),
			$this->order( 111, 5000, array( 'status' => 'processing' ) ),                            // In transit, but from before credit was switched on: the earn hook would skip it.
		);
	}

	// ----- Settings -------------------------------------------------------

	public function test_settings_claim_fields_default_and_clamp(): void {
		$defaults = Settings::normalize( array() );
		$this->assertFalse( $defaults['claim_past_orders'] );
		$this->assertSame( 365, $defaults['claim_past_orders_days'] );

		$on = Settings::normalize(
			array(
				'claim_past_orders'      => true,
				'claim_past_orders_days' => '30',
			)
		);
		$this->assertTrue( $on['claim_past_orders'] );
		$this->assertSame( 30, $on['claim_past_orders_days'] );

		$this->assertSame( 1, Settings::normalize( array( 'claim_past_orders_days' => 0 ) )['claim_past_orders_days'] );
		$this->assertSame( 3650, Settings::normalize( array( 'claim_past_orders_days' => 99999 ) )['claim_past_orders_days'] );
		$this->assertSame( 365, Settings::normalize( array( 'claim_past_orders_days' => 'abc' ) )['claim_past_orders_days'] );
		$this->assertSame( 365, Settings::normalize( array( 'claim_past_orders_days' => null ) )['claim_past_orders_days'] );
	}

	// ----- Hooks ----------------------------------------------------------

	public function test_hooks_run_on_account_creation_and_before_wc_links_verified_orders(): void {
		$hooks = array();
		foreach ( $this->service->hooks() as $hook ) {
			$hooks[ $hook[0] ] = $hook;
		}

		$this->assertSame( array( 'woocommerce_created_customer', 'on_created_customer', 20, 2 ), $hooks['woocommerce_created_customer'], 'needs the customer data (source) too' );
		$this->assertSame( 'on_email_verified', $hooks['woocommerce_customer_email_verified'][1] );
		$this->assertLessThan( 10, $hooks['woocommerce_customer_email_verified'][2], 'must run before wc_update_new_customer_past_orders (10)' );
	}

	// ----- Eligibility + estimate ----------------------------------------

	public function test_eligible_orders_are_only_recent_unearned_guest_orders_of_the_email(): void {
		$this->seed_orders();

		$ids = array_map(
			static function ( $o ) {
				return $o->get_id();
			},
			$this->service->eligible_orders( 'Anna@Example.com' )
		);

		$this->assertSame( array( 101, 102, 106 ), $ids, '106 is in transit and would earn on completion; 111 would not' );
		$this->assertSame( 'anna@example.com', $this->service->queries[0]['email'] );
		$this->assertSame( array( 'completed', 'processing', 'on-hold' ), $this->service->queries[0]['statuses'] );
		$this->assertSame( strtotime( '2025-12-02 15:00:00 UTC' ), $this->service->queries[0]['since'] );
	}

	public function test_processing_earn_status_also_accepts_completed_orders(): void {
		$GLOBALS['__seo_options'][ Settings::OPTION ]['earn_on_status'] = 'processing';
		$this->seed_orders();

		$ids = array_map(
			static function ( $o ) {
				return $o->get_id();
			},
			$this->service->eligible_orders( self::EMAIL )
		);

		$this->assertSame( array( 101, 102, 106, 111 ), $ids, 'processing IS the earn status here, so 111 is claimed like a completed order' );
		$this->assertSame( array( 'processing', 'completed', 'on-hold' ), $this->service->queries[0]['statuses'] );
	}

	public function test_estimate_writes_nothing(): void {
		$this->seed_orders();

		$estimate = $this->service->estimate( self::EMAIL );

		$this->assertSame( 3, $estimate['order_count'], '101 + 102 + in-transit 106' );
		$this->assertSame( 800.0, $estimate['amount'] );
		$this->assertSame( array(), $this->ledger->rows );
		$this->assertSame( 0, $this->service->orders[0]->customer_id );
		$this->assertSame( array(), $this->service->orders[0]->notes );
	}

	// ----- Request (account created) -------------------------------------

	public function test_new_account_with_eligible_orders_sends_the_contract_claim(): void {
		$this->seed_orders();
		$raw                  = str_repeat( 'c', 64 );
		$this->service->raw   = $raw;

		$claim = $this->service->on_created_customer( self::UID );

		$hash = hash( 'sha256', $raw );
		$this->assertSame(
			array(
				'user_id'             => self::UID,
				'email'               => 'anna@example.com',
				'first_name'          => 'Anna',
				'claim_url'           => 'https://shop.example/my-account/?credit_claim_token=' . $raw,
				'expires_at'          => '2026-12-09T15:00:00Z',
				'order_count'         => 3,
				'estimated_amount'    => '800.00',
				'pending_order_count' => 1,
				'pending_amount'      => '500.00',
				'currency'            => 'ISK',
				'token_id'            => substr( $hash, 0, 12 ),
			),
			$claim
		);
		$this->assertSame( array( $claim ), $this->service->sent );

		$stored = $this->service->tokens[ self::UID ];
		$this->assertSame( $hash, $stored['hash'] );
		$this->assertSame( 'anna@example.com', $stored['email'] );
		$this->assertSame( strtotime( '2026-12-09 15:00:00 UTC' ), $stored['expires'] );
		$this->assertSame( 0, $stored['used'] );
		$this->assertStringNotContainsString( $raw, json_encode( $stored ), 'only the hash is stored' );
	}

	public function test_claim_webhook_body_matches_the_contract_exactly(): void {
		$payload = Credit_Webhook::claim_payload(
			array(
				'user_id'             => '42',
				'email'               => 'a@b.is',
				'first_name'          => 'Anna',
				'claim_url'           => 'https://x/my-account/?credit_claim_token=t',
				'expires_at'          => '2026-12-09T15:00:00Z',
				'order_count'         => '3',
				'estimated_amount'    => '1250.00',
				'pending_order_count' => '1',
				'pending_amount'      => '400.00',
				'currency'            => 'ISK',
				'token_id'            => 'abcdef012345',
			),
			'123',
			'https://x',
			'2026-12-02 15:00:00'
		);

		$this->assertSame(
			'{"action":"credit.claim_requested","store_id":"123","store_url":"https:\/\/x","timestamp":"2026-12-02 15:00:00","claim":{"user_id":42,"email":"a@b.is","first_name":"Anna","claim_url":"https:\/\/x\/my-account\/?credit_claim_token=t","expires_at":"2026-12-09T15:00:00Z","order_count":3,"estimated_amount":"1250.00","pending_order_count":1,"pending_amount":"400.00","currency":"ISK","token_id":"abcdef012345"}}',
			json_encode( $payload )
		);
		$this->assertArrayNotHasKey( 'row', $payload );
	}

	public function test_first_name_falls_back_to_billing_profile_then_order(): void {
		$this->seed_orders();
		$this->service->users[ self::UID ]->first_name = '';
		$this->service->user_meta_values[ self::UID ]  = array( 'billing_first_name' => 'Bára' );
		$this->assertSame( 'Bára', $this->service->request_claim( self::UID )['first_name'] );

		$this->service->user_meta_values = array();
		$this->service->orders[5]->first_name = 'Sigga';
		$this->assertSame( 'Sigga', $this->service->request_claim( self::UID )['first_name'], 'latest eligible order' );
	}

	public function test_nothing_sent_when_off_no_orders_or_nothing_would_earn(): void {
		$this->assertNull( $this->service->on_created_customer( self::UID ), 'no eligible orders' );

		$this->seed_orders();
		$GLOBALS['__seo_options'][ Settings::OPTION ]['claim_past_orders'] = false;
		$this->assertNull( $this->service->on_created_customer( self::UID ), 'setting off' );

		$GLOBALS['__seo_options'][ Settings::OPTION ]['claim_past_orders'] = true;
		$GLOBALS['__seo_options'][ Settings::OPTION ]['enabled']           = false;
		$this->assertNull( $this->service->on_created_customer( self::UID ), 'credit off' );

		$this->assertSame( array(), $this->service->sent );
		$this->assertSame( array(), $this->service->tokens );
	}

	public function test_account_creation_never_fails_because_of_the_claim(): void {
		$this->seed_orders();
		$this->service->throw_on_send = true;

		$this->assertNull( $this->service->on_created_customer( self::UID ) );
	}

	public function test_a_newer_account_creation_replaces_the_older_token(): void {
		$this->seed_orders();
		$this->service->raw = str_repeat( '1', 64 );
		$this->service->request_claim( self::UID );
		$this->service->raw = str_repeat( '2', 64 );
		$this->service->request_claim( self::UID );

		$this->assertSame( Claim_Service::RESULT_INVALID, $this->service->verify( self::UID, str_repeat( '1', 64 ) ) );
		$this->assertSame( Claim_Service::RESULT_OK, $this->service->verify( self::UID, str_repeat( '2', 64 ) ) );
	}

	// ----- Verify ---------------------------------------------------------

	public function test_verify_states(): void {
		$raw = str_repeat( 'ab', 32 );
		$this->assertSame( 'invalid', $this->service->verify( self::UID, $raw ), 'no token issued' );

		$this->service->issue_token( self::UID, self::EMAIL );
		$this->assertSame( 'ok', $this->service->verify( self::UID, $raw ) );
		$this->assertSame( 'invalid', $this->service->verify( self::UID, str_repeat( 'cd', 32 ) ), 'wrong token' );
		$this->assertSame( 'invalid', $this->service->verify( self::UID, 'short' ), 'malformed' );
		$this->assertSame( 'invalid', $this->service->verify( 43, $raw ), 'other user id' );
		$this->assertSame( 'invalid', $this->service->verify( 0, $raw ) );

		$this->service->clock += Claim_Service::TOKEN_TTL + 1;
		$this->assertSame( 'expired', $this->service->verify( self::UID, $raw ) );
		$this->service->clock -= Claim_Service::TOKEN_TTL + 1;

		$this->service->users[ self::UID ]->user_email = 'changed@example.com';
		$this->assertSame( 'invalid', $this->service->verify( self::UID, $raw ), 'bound to the email it was sent to' );
		$this->service->users[ self::UID ]->user_email = self::EMAIL;

		$this->service->tokens[ self::UID ]['used'] = 123;
		$this->assertSame( 'used', $this->service->verify( self::UID, $raw ) );
	}

	// ----- Link + redeem --------------------------------------------------

	public function test_link_opens_the_account_credit_page_and_carries_no_account_id(): void {
		$raw = str_repeat( 'ab', 32 );
		$this->assertSame( 'https://shop.example/my-account/?credit_claim_token=' . $raw, $this->service->claim_url( $raw ) );

		$GLOBALS['__seo_options']['storedash_storefront_url'] = 'https://store.example/';
		$this->assertSame( 'https://store.example/minar-sidur/inneign?credit_claim_token=' . $raw, $this->service->claim_url( $raw ), 'headless: the storefront credit page' );
	}

	public function test_redeem_claims_orders_for_the_logged_in_account_and_earns_each_once(): void {
		$GLOBALS['__seo_options'][ Settings::OPTION ]['expiry_days'] = 30;
		$this->seed_orders();
		$raw = str_repeat( 'ab', 32 );
		$this->service->issue_token( self::UID, self::EMAIL );

		$result = $this->service->redeem( self::UID, $raw, '1.2.3.4' );

		$this->assertSame(
			array(
				'status' => 'ok',
				'orders' => 3,
				'earned' => 2,
				'amount' => 300.0,
			),
			$result
		);
		$this->assertSame( self::UID, $this->service->orders[0]->customer_id );
		$this->assertSame( self::UID, $this->service->orders[1]->customer_id );
		$this->assertSame( self::UID, $this->service->orders[5]->customer_id, 'in-transit 106 is linked' );
		$this->assertNull( $this->ledger->find_by_idem( 'earn:106' ), '...but not earned by the claim' );
		$this->assertSame( 0, $this->service->orders[9]->customer_id, 'in transit from before credit was switched on: untouched' );
		$this->assertSame( 0, $this->service->orders[3]->customer_id, 'other email untouched' );
		$this->assertSame( 0, $this->service->orders[4]->customer_id, 'outside the window untouched' );

		$earn = $this->ledger->find_by_idem( 'earn:101' );
		$this->assertNotNull( $earn );
		$this->assertSame( self::UID, (int) $earn->user_id );
		$this->assertSame( 'anna@example.com', $earn->customer_key );
		$this->assertEquals( 100.0, (float) $earn->amount );
		$this->assertSame( gmdate( 'Y-m-d', time() + 30 * 86400 ), substr( $earn->expires_at, 0, 10 ), 'expiry counts from the claim' );
		$this->assertEquals( 200.0, (float) $this->ledger->find_by_idem( 'earn:102' )->amount );
		$this->assertSame( 300.0, $this->ledger->balance_for_user( self::UID ) );
		$this->assertNotEmpty( $this->service->tokens[ self::UID ]['used'] );

		$this->assertSame(
			array( array( 'claimed', 'earn:101' ), array( 'claimed', 'earn:102' ) ),
			$this->earn->events,
			'credit.claimed, never credit.earned: no per-order "you earned" email'
		);

		$again = $this->service->redeem( self::UID, $raw, '1.2.3.4' );
		$this->assertSame( 'used', $again['status'] );
		$this->assertCount( 2, $this->ledger->rows, 'earned once' );
		$this->assertCount( 2, $this->earn->events, 'no webhook on the second submit' );
	}

	/**
	 * MF-3: the person who opens the emailed link may not own the account the
	 * token was issued to (registration does not verify the email). Logged in as
	 * any other account — or logged out — the token does nothing.
	 */
	public function test_redeem_refuses_any_account_but_the_one_the_token_was_issued_to(): void {
		$this->seed_orders();
		$raw = str_repeat( 'ab', 32 );
		$this->service->issue_token( self::UID, self::EMAIL );
		$this->service->users[43] = (object) array(
			'ID'         => 43,
			'user_email' => 'mallory@example.com',
		);

		$this->assertSame( 'invalid', $this->service->redeem( 43, $raw, '' )['status'], 'logged in as another account' );
		$this->assertSame( 'invalid', $this->service->redeem( 0, $raw, '' )['status'], 'logged out' );

		$this->assertSame( 0, $this->service->orders[0]->customer_id, 'no order linked' );
		$this->assertSame( array(), $this->ledger->rows, 'nothing earned' );
		$this->assertSame( 0, $this->service->tokens[ self::UID ]['used'], 'the real owner can still use it' );
	}

	public function test_redeem_failures_leave_the_token_unused(): void {
		$raw = str_repeat( 'ab', 32 );
		$this->assertSame( 'invalid', $this->service->redeem( self::UID, $raw, '' )['status'], 'no token issued' );

		$this->service->issue_token( self::UID, self::EMAIL );
		$this->service->clock += Claim_Service::TOKEN_TTL + 1;
		$this->assertSame( 'expired', $this->service->redeem( self::UID, $raw, '' )['status'] );
		$this->service->clock -= Claim_Service::TOKEN_TTL + 1;

		$GLOBALS['__seo_options'][ Settings::OPTION ]['claim_past_orders'] = false;
		$this->assertSame( 'invalid', $this->service->redeem( self::UID, $raw, '' )['status'], 'setting switched off' );
		$this->assertSame( 0, $this->service->tokens[ self::UID ]['used'], 'a refused claim stays unused' );
	}

	/**
	 * Per account, not per IP: a headless storefront calls from one server IP
	 * for every shopper, so an IP bucket would lock the whole store out.
	 */
	public function test_redeem_is_rate_limited_per_account(): void {
		for ( $i = 0; $i < Claim_Service::RATE_MAX; $i++ ) {
			$this->assertNotNull( $this->service->redeem( self::UID, 'x', '9.9.9.9' ) );
		}
		$this->assertNull( $this->service->redeem( self::UID, 'x', '9.9.9.9' ) );
		$this->assertNull( $this->service->redeem( self::UID, 'x', '8.8.8.8' ), 'another IP does not reset the account' );
		$this->assertNotNull( $this->service->redeem( 43, 'x', '9.9.9.9' ), 'another account on the same IP is unaffected' );
		$this->assertSame( array( 'u' . self::UID, 'u43' ), array_keys( $this->service->hits ) );
	}

	public function test_redeem_without_an_account_falls_back_to_the_ip(): void {
		$this->assertSame( 'invalid', $this->service->redeem( 0, 'x', '9.9.9.9' )['status'] );
		$this->assertSame( 'invalid', $this->service->redeem( 0, 'x', '' )['status'], 'no account, no IP: not limited' );
		$this->assertSame( array( '9.9.9.9' => 1 ), $this->service->hits );
	}

	public function test_claim_is_idempotent(): void {
		$this->seed_orders();

		$first  = $this->service->claim( self::UID );
		$second = $this->service->claim( self::UID );

		$this->assertSame( 3, $first['orders'] );
		$this->assertSame( 2, $first['earned'] );
		$this->assertSame( 300.0, $first['amount'] );
		$this->assertSame( 0, $second['orders'], 'linked orders are no longer guest orders' );
		$this->assertCount( 2, $this->ledger->rows );
	}

	public function test_plain_earn_still_skips_orders_from_before_enabling(): void {
		$order              = $this->order( 101, 1000 );
		$order->customer_id = self::UID;

		$this->assertNull( $this->earn->maybe_earn( $order, Settings::get() ), 'created before enabled_at' );
		$this->assertSame( array(), $this->ledger->rows );
		$this->assertNotNull( $this->earn->maybe_earn( $order, Settings::get(), true ), 'the claim path covers it' );
		$this->assertSame( array( array( 'claimed', 'earn:101' ) ), $this->earn->events );
	}

	public function test_normal_account_earn_still_sends_credit_earned(): void {
		$order              = $this->order( 110, 1000, array( 'created' => '2026-11-30 10:00:00' ) );
		$order->customer_id = self::UID;

		$this->assertNotNull( $this->earn->maybe_earn( $order, Settings::get() ) );
		$this->assertSame( array( array( 'earned', 'earn:110' ) ), $this->earn->events );
	}

	// ----- WooCommerce 11 verified email ---------------------------------

	public function test_verified_email_claims_without_a_link_and_closes_the_pending_link(): void {
		$this->seed_orders();
		$this->service->issue_token( self::UID, self::EMAIL );

		$result = $this->service->on_email_verified( self::UID );

		$this->assertSame( 2, $result['earned'] );
		$this->assertSame( 300.0, $this->ledger->balance_for_user( self::UID ) );
		$this->assertSame( 'used', $this->service->verify( self::UID, str_repeat( 'ab', 32 ) ) );
		$this->assertSame( array( 'claimed', 'claimed' ), array_column( $this->earn->events, 0 ) );
	}

	public function test_verified_email_does_nothing_when_the_setting_is_off(): void {
		$this->seed_orders();
		$GLOBALS['__seo_options'][ Settings::OPTION ]['claim_past_orders'] = false;

		$this->assertNull( $this->service->on_email_verified( self::UID ) );
		$this->assertSame( 0, $this->service->orders[0]->customer_id );
		$this->assertSame( array(), $this->ledger->rows );
	}

	// ----- Controller -----------------------------------------------------

	private function controller( int $user_id, bool $consumer_key = false ): Claim_Test_Controller {
		$controller               = new Claim_Test_Controller( $this->service );
		$controller->user_id      = $user_id;
		$controller->consumer_key = $consumer_key;
		return $controller;
	}

	public function test_controller_claims_for_the_logged_in_account(): void {
		$this->seed_orders();
		$raw = str_repeat( 'ab', 32 );
		$this->service->issue_token( self::UID, self::EMAIL );

		$response = $this->controller( self::UID )->claim( new Claim_Test_Request( array( 'token' => strtoupper( $raw ) ) ) );

		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'status' => 'ok',
				'orders' => 3,
				'earned' => 2,
				'amount' => 300.0,
			),
			$response->get_data()
		);
	}

	public function test_controller_answers_400_with_the_reason(): void {
		$raw = str_repeat( 'ab', 32 );
		$this->service->issue_token( self::UID, self::EMAIL );

		$response = $this->controller( 43 )->claim( new Claim_Test_Request( array( 'token' => $raw ) ) );

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 'storedash_credit_claim_invalid', $response->get_error_code() );
		$this->assertSame( 400, $response->data['status'] );
		$this->assertSame( 'invalid', $response->data['claim_status'] );
	}

	public function test_controller_refuses_a_consumer_key_identity(): void {
		$this->seed_orders();
		$this->service->issue_token( self::UID, self::EMAIL );

		$response = $this->controller( self::UID, true )->claim( new Claim_Test_Request( array( 'token' => str_repeat( 'ab', 32 ) ) ) );

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 401, $response->data['status'] );
		$this->assertSame( 0, $this->service->orders[0]->customer_id );
	}

	public function test_controller_answers_429_when_rate_limited(): void {
		$this->service->hits[ 'u' . self::UID ] = Claim_Service::RATE_MAX;

		$response = $this->controller( self::UID )->claim( new Claim_Test_Request( array( 'token' => 'x' ) ) );

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 429, $response->data['status'] );

		$other = $this->controller( 43 )->claim( new Claim_Test_Request( array( 'token' => 'x' ) ) );
		$this->assertSame( 400, $other->data['status'], 'another account from the same IP is not limited' );
	}
}
