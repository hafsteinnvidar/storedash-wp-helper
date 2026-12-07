<?php
/**
 * Response contract of the two rewards-credit balance endpoints
 * (audit 2026-12-07 CI-6): `/credit/balance?email=` (merchant, rows by
 * customer key) and `/credit/me` (shopper, the account's own rows by user id)
 * answer with one shape. The exact JSON bytes are pinned here so the shared
 * builder behind both can never drift on one side only.
 *
 * Real controllers + Ledger logic on the in-memory ledger double.
 *
 * @package StoreDash\Tests\Credit
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Credit\Controllers\Credit_Balance_Controller;
use StoreDash\Credit\Ledger;
use StoreDash\Credit\Settings;

require_once __DIR__ . '/Credit_ControllersTest.php'; // Memory_Ledger, WP_REST_Request double, controller stubs + classes.

/** Request double that answers get_param() (the shared double always returns null). */
class Balance_Contract_Request extends WP_REST_Request {
	/** @var array */
	private $query = array();
	public function __construct( array $query = array() ) {
		parent::__construct( array() );
		$this->query = $query;
	}
	public function get_param( $key ) {
		return isset( $this->query[ $key ] ) ? $this->query[ $key ] : null;
	}
}

/**
 * @covers \StoreDash\Credit\Controllers\Credit_Balance_Controller
 * @covers \StoreDash\Credit\Controllers\Abstract_Credit_Controller
 */
class Balance_Payload_ContractTest extends TestCase {

	const EMAIL   = 'shopper@example.com';
	const USER_ID = 7;

	// Contract-B LedgerRow bytes for the seeded rows (newest first).
	const ROW_SPEND = '{"id":4,"store_id":"12","customer_email":"shopper@example.com","user_id":7,"type":"spend","amount":"-300.00","remaining":null,"currency":"ISK","order_id":31,"refund_id":null,"rule_id":null,"note":null,"expires_at":null,"created_at":"2026-09-11T12:00:00Z","revision":"1789128000000000"}';
	const ROW_GUEST = '{"id":3,"store_id":"12","customer_email":"shopper@example.com","user_id":null,"type":"earn","amount":"250.00","remaining":"250.00","currency":"ISK","order_id":20,"refund_id":null,"rule_id":null,"note":null,"expires_at":null,"created_at":"2026-09-11T12:00:00Z","revision":"1789128000000000"}';
	const ROW_GRANT = '{"id":2,"store_id":"12","customer_email":"shopper@example.com","user_id":7,"type":"manual","amount":"500.00","remaining":"500.00","currency":"ISK","order_id":null,"refund_id":null,"rule_id":null,"note":"Welcome","expires_at":null,"created_at":"2026-09-11T12:00:00Z","revision":"1789128000000000"}';
	const ROW_EARN  = '{"id":1,"store_id":"12","customer_email":"shopper@example.com","user_id":7,"type":"earn","amount":"1000.00","remaining":"700.00","currency":"ISK","order_id":30,"refund_id":null,"rule_id":"rule-1","note":null,"expires_at":"2026-12-31T23:59:59Z","created_at":"2026-09-11T12:00:00Z","revision":"1789128000000001"}';

	/** @var Memory_Ledger */
	private $ledger;
	/** @var array */
	private $options_before = array();
	/** @var int */
	private $decimals_before;

	protected function setUp(): void {
		$this->options_before  = $GLOBALS['__seo_options'];
		$this->decimals_before = $GLOBALS['__test_price_decimals'];

		$GLOBALS['__test_price_decimals'] = 0;
		$GLOBALS['__seo_options']         = array(
			Settings::OPTION   => array( 'enabled' => true ),
			'woodash_store_id' => '12',
		);
		$GLOBALS['sd_test_user_lookup']   = static function ( $field, $value ) {
			if ( ( 'id' === $field && self::USER_ID === (int) $value ) || ( 'email' === $field && self::EMAIL === strtolower( (string) $value ) ) ) {
				$user             = new stdClass();
				$user->ID         = self::USER_ID;
				$user->user_email = self::EMAIL;
				return $user;
			}
			return false;
		};
		$this->set_auth_flag( false );

		$this->ledger                 = new Memory_Ledger();
		$this->ledger->revision_clock = '1789128000000000';
	}

	protected function tearDown(): void {
		$GLOBALS['__seo_options']         = $this->options_before;
		$GLOBALS['__test_price_decimals'] = $this->decimals_before;
		unset( $GLOBALS['sd_test_user_lookup'], $GLOBALS['__credit_test_user_id'] );
		if ( class_exists( 'DK_Test_WP' ) ) {
			DK_Test_WP::$user_id = 0;
		}
		$this->set_auth_flag( false );
	}

	private function set_auth_flag( bool $value ): void {
		$prop = new ReflectionProperty( StoreDash_Auth_Handler::class, 'authenticated_here' );
		if ( PHP_VERSION_ID < 80100 ) {
			$prop->setAccessible( true );
		}
		$prop->setValue( null, $value );
	}

	/** Same seam as Credit_ControllersTest::act_as(). */
	private function act_as( int $id ): void {
		if ( ! function_exists( 'get_current_user_id' ) ) {
			function get_current_user_id() {
				return (int) ( $GLOBALS['__credit_test_user_id'] ?? 0 );
			}
		}
		$GLOBALS['__credit_test_user_id'] = $id;
		if ( class_exists( 'DK_Test_WP' ) ) {
			DK_Test_WP::$user_id = $id;
		}
	}

	/**
	 * The account: an expiring earn (partly spent on order 31) and a
	 * never-expiring grant. Under the same email: one unclaimed guest row.
	 */
	private function seed(): void {
		$this->ledger->add_credit(
			array(
				'customer_key' => self::EMAIL,
				'user_id'      => self::USER_ID,
				'idem_key'     => 'earn:30',
				'amount'       => 1000,
				'type'         => Ledger::TYPE_EARN,
				'order_id'     => 30,
				'rule_id'      => 'rule-1',
				'expires_at'   => '2026-12-31 23:59:59',
			)
		);
		$this->ledger->add_credit(
			array(
				'customer_key' => self::EMAIL,
				'user_id'      => self::USER_ID,
				'idem_key'     => 'grant:1',
				'amount'       => 500,
				'type'         => Ledger::TYPE_MANUAL,
				'note'         => 'Welcome',
			)
		);
		$this->ledger->add_credit(
			array(
				'customer_key' => self::EMAIL,
				'user_id'      => null,
				'idem_key'     => 'earn:20',
				'amount'       => 250,
				'type'         => Ledger::TYPE_EARN,
				'order_id'     => 20,
			)
		);
		$spent = $this->ledger->consume_for_user(
			self::USER_ID,
			self::EMAIL,
			300.0,
			array(
				'idem_key' => 'spend:31',
				'order_id' => 31,
			)
		);
		$this->assertNotInstanceOf( WP_Error::class, $spent );
	}

	private function balance_json(): string {
		$result = ( new Credit_Balance_Controller( $this->ledger ) )->balance( new Balance_Contract_Request( array( 'email' => 'Shopper@Example.com' ) ) );
		$this->assertIsArray( $result );
		return (string) json_encode( $result );
	}

	private function me_json(): string {
		$this->act_as( self::USER_ID );
		$result = ( new Credit_Balance_Controller( $this->ledger ) )->me( new Balance_Contract_Request() );
		$this->assertIsArray( $result );
		return (string) json_encode( $result );
	}

	public function test_balance_by_email_response_bytes(): void {
		$this->seed();

		$this->assertSame(
			'{"enabled":true,"email":"shopper@example.com","currency":' . json_encode( get_woocommerce_currency() ) . ',"balance":"1450.00","expiring_next":{"amount":"700.00","at":"2026-12-31T23:59:59Z"},"entries":['
				. self::ROW_SPEND . ',' . self::ROW_GUEST . ',' . self::ROW_GRANT . ',' . self::ROW_EARN . ']}',
			$this->balance_json()
		);
	}

	public function test_me_response_bytes(): void {
		$this->seed();

		$this->assertSame(
			'{"enabled":true,"email":"shopper@example.com","currency":' . json_encode( get_woocommerce_currency() ) . ',"balance":"1200.00","expiring_next":{"amount":"700.00","at":"2026-12-31T23:59:59Z"},"entries":['
				. self::ROW_SPEND . ',' . self::ROW_GRANT . ',' . self::ROW_EARN . ']}',
			$this->me_json()
		);
	}

	public function test_empty_ledger_response_bytes_are_the_same_on_both_endpoints(): void {
		$expected = '{"enabled":true,"email":"shopper@example.com","currency":' . json_encode( get_woocommerce_currency() ) . ',"balance":"0.00","expiring_next":null,"entries":[]}';

		$this->assertSame( $expected, $this->balance_json() );
		$this->assertSame( $expected, $this->me_json() );
	}

	public function test_both_endpoints_share_one_shape_and_differ_only_by_row_scope(): void {
		$this->seed();

		$balance = json_decode( $this->balance_json(), true );
		$me      = json_decode( $this->me_json(), true );

		$keys = array( 'enabled', 'email', 'currency', 'balance', 'expiring_next', 'entries' );
		$this->assertSame( $keys, array_keys( $balance ) );
		$this->assertSame( $keys, array_keys( $me ) );
		$this->assertSame( array( 'amount', 'at' ), array_keys( $balance['expiring_next'] ) );
		$this->assertSame( array( 'amount', 'at' ), array_keys( $me['expiring_next'] ) );

		// By email: the guest row under the same email counts. By account: it does not.
		$this->assertSame( '1450.00', $balance['balance'] );
		$this->assertSame( '1200.00', $me['balance'] );
		$this->assertCount( 4, $balance['entries'] );
		$this->assertCount( 3, $me['entries'] );
		$this->assertSame( $balance['expiring_next'], $me['expiring_next'] );
	}

	public function test_entries_are_capped_at_fifty_on_both_endpoints(): void {
		for ( $i = 1; $i <= 55; $i++ ) {
			$this->ledger->add_credit(
				array(
					'customer_key' => self::EMAIL,
					'user_id'      => self::USER_ID,
					'idem_key'     => 'grant:' . $i,
					'amount'       => 10,
					'type'         => Ledger::TYPE_MANUAL,
				)
			);
		}

		$balance = json_decode( $this->balance_json(), true );
		$me      = json_decode( $this->me_json(), true );

		$this->assertCount( 50, $balance['entries'] );
		$this->assertCount( 50, $me['entries'] );
		$this->assertSame( '550.00', $balance['balance'] );
		$this->assertSame( '550.00', $me['balance'] );
		$this->assertSame( $balance, $me );
	}
}
