<?php
/**
 * Rewards credit REST controllers + rules mirror (store-credit ultra audit
 * 2026-11-30):
 * - MF-6: credit/me refuses an identity set by consumer-key auth;
 * - CI-2: grant/adjust amounts are rounded to the store's price decimals;
 * - CI-33: a replayed adjust returns the original row instead of 409;
 * - CI-6: a failed rule insert rolls the whole sync back and the controller
 *   answers non-2xx; rule names are cut by character, not byte;
 * - CI-19 (2026-12-24): so does a failed DELETE or COMMIT;
 * - CI-3: an explicit amount 0 means "apply nothing", only null/'' means max.
 *
 * Runs against the real Ledger logic (Memory_Ledger from LedgerTest.php).
 *
 * @package StoreDash\Tests\Credit
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Credit\Controllers\Credit_Balance_Controller;
use StoreDash\Credit\Controllers\Credit_Grant_Controller;
use StoreDash\Credit\Controllers\Credit_Sync_Controller;
use StoreDash\Credit\Engine\Credit_Request;
use StoreDash\Credit\Engine\Fee_Calculator;
use StoreDash\Credit\Ledger;
use StoreDash\Credit\Rules_Repository;
use StoreDash\Credit\Settings;

require_once __DIR__ . '/LedgerTest.php'; // Memory_Ledger.

// Guarded stubs; semantics match the other suites that define the same names.
if ( ! function_exists( 'add_action' ) ) {
	function add_action() {}
}
if ( ! function_exists( 'add_filter' ) ) {
	function add_filter() {}
}
if ( ! function_exists( 'get_user_by' ) ) {
	// Same seam as tests/Auth/Auth_Reentrancy_Test.php (whichever loads first wins).
	function get_user_by( $field, $user_id ) {
		if ( isset( $GLOBALS['sd_test_user_lookup'] ) ) {
			return call_user_func( $GLOBALS['sd_test_user_lookup'], $field, $user_id );
		}
		$user     = new stdClass();
		$user->ID = (int) $user_id;
		return $user;
	}
}
if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( $value ) {
		return is_string( $value ) ? trim( $value ) : $value;
	}
}
if ( ! function_exists( 'is_email' ) ) {
	function is_email( $email ) {
		return (bool) filter_var( (string) $email, FILTER_VALIDATE_EMAIL );
	}
}
if ( ! function_exists( 'rest_ensure_response' ) ) {
	function rest_ensure_response( $data ) {
		return $data;
	}
}
if ( ! function_exists( 'get_woocommerce_currency' ) ) {
	function get_woocommerce_currency() {
		return 'ISK';
	}
}
if ( ! defined( 'STOREDASH_VERSION' ) ) {
	define( 'STOREDASH_VERSION', '0.0.0-test' );
}
if ( ! class_exists( 'WP_REST_Request' ) ) {
	/** Minimal WP_REST_Request double: a JSON body. */
	class WP_REST_Request { // phpcs:ignore
		private $body;
		public function __construct( array $body = array() ) {
			$this->body = json_encode( $body );
		}
		public function get_body() {
			return $this->body;
		}
		public function get_params() {
			return array();
		}
		public function get_param( $key ) {
			return null;
		}
	}
}

/** wpdb double for Rules_Repository::replace_all(). */
class Credit_Rules_Test_WPDB {
	public $prefix     = 'wp_';
	public $last_error = '';
	public $queries    = array();
	public $inserted   = array();
	/** @var callable|null Returns false to fail an insert. */
	public $insert_hook = null;
	/** @var string Queries starting with this fail; '' = none. */
	public $fail_query = '';
	public function query( $sql ) {
		$this->queries[] = $sql;
		if ( '' !== $this->fail_query && 0 === strpos( $sql, $this->fail_query ) ) {
			$this->last_error = 'Lock wait timeout exceeded';
			return false;
		}
		$this->last_error = '';
		return 0 === strpos( $sql, 'DELETE' ) ? 0 : true; // 0 rows = an empty table, not a failure.
	}
	public function insert( $table, $data, $format = null ) {
		if ( $this->insert_hook && false === call_user_func( $this->insert_hook, $data ) ) {
			$this->last_error = 'Could not perform query because it contains invalid data.';
			return false;
		}
		$this->inserted[] = $data;
		return 1;
	}
}

require_once __DIR__ . '/../../inc/core/class-storedash-rest-route.php';
require_once __DIR__ . '/../../inc/core/class-storedash-auth-handler.php';
require_once __DIR__ . '/../../inc/Credit/Settings.php';
require_once __DIR__ . '/../../inc/Credit/Credit_Webhook.php';
require_once __DIR__ . '/../../inc/Credit/Rules_Repository.php';
require_once __DIR__ . '/../../inc/Credit/Engine/Customer_Resolver.php';
require_once __DIR__ . '/../../inc/Credit/Engine/Credit_Request.php';
require_once __DIR__ . '/../../inc/Credit/Engine/Fee_Calculator.php';
require_once __DIR__ . '/../../inc/Credit/Controllers/Abstract_Credit_Controller.php';
require_once __DIR__ . '/../../inc/Credit/Controllers/Credit_Balance_Controller.php';
require_once __DIR__ . '/../../inc/Credit/Controllers/Credit_Grant_Controller.php';
require_once __DIR__ . '/../../inc/Credit/Controllers/Credit_Sync_Controller.php';

/**
 * @covers \StoreDash\Credit\Controllers\Credit_Balance_Controller::me
 * @covers \StoreDash\Credit\Controllers\Credit_Grant_Controller
 * @covers \StoreDash\Credit\Controllers\Credit_Sync_Controller
 * @covers \StoreDash\Credit\Rules_Repository
 * @covers \StoreDash\Credit\Engine\Credit_Request::normalize_amount
 */
class Credit_ControllersTest extends TestCase {

	/** @var Memory_Ledger */
	private $ledger;
	/** @var mixed */
	private $saved_wpdb;
	/** @var int */
	private $saved_decimals;

	protected function setUp(): void {
		$this->ledger         = new Memory_Ledger();
		$this->saved_wpdb     = $GLOBALS['wpdb'] ?? null;
		$this->saved_decimals = $GLOBALS['__test_price_decimals'];
		$GLOBALS['__seo_options'] = array();
		// Accounts: 7 = shopper@example.com, 8 = a@example.com. Any other email has none.
		$GLOBALS['sd_test_user_lookup'] = static function ( $field, $value ) {
			$accounts = array(
				7 => 'shopper@example.com',
				8 => 'a@example.com',
			);
			foreach ( $accounts as $id => $email ) {
				if ( ( 'id' === $field && $id === (int) $value ) || ( 'email' === $field && strtolower( (string) $value ) === $email ) ) {
					$user             = new stdClass();
					$user->ID         = $id;
					$user->user_email = $email;
					return $user;
				}
			}
			return false;
		};
		$this->set_auth_flag( false );
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb']                  = $this->saved_wpdb;
		$GLOBALS['__test_price_decimals'] = $this->saved_decimals;
		$GLOBALS['__seo_options']         = array();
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

	/**
	 * Make get_current_user_id() return $id. Declared at run time (not file
	 * scope) so the DK suite's own stub keeps winning in a full run; drive
	 * whichever one is active.
	 */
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

	private function seed_credit( string $email, float $amount, $user_id = 'auto' ): void {
		$user = 'auto' === $user_id ? get_user_by( 'email', $email ) : null;
		$this->ledger->add_credit(
			array(
				'customer_key' => Ledger::customer_key( $email ),
				'user_id'      => 'auto' === $user_id ? ( $user ? (int) $user->ID : null ) : $user_id,
				'idem_key'     => 'seed:' . uniqid( '', true ),
				'amount'       => $amount,
				'type'         => Ledger::TYPE_MANUAL,
			)
		);
	}

	// ----- MF-6: credit/me ------------------------------------------------

	public function test_mf6_me_refuses_an_identity_set_by_consumer_key_auth(): void {
		$this->seed_credit( 'shopper@example.com', 500 );
		$this->act_as( 7 );
		$this->set_auth_flag( true ); // StoreDash_Auth_Handler resolved the user.

		$result = ( new Credit_Balance_Controller( $this->ledger ) )->me( new WP_REST_Request() );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'storedash_credit_unauthorized', $result->get_error_code() );
		$this->assertSame( 401, $result->data['status'] );
	}

	public function test_mf6_me_still_answers_for_a_token_or_cookie_identity(): void {
		$this->seed_credit( 'shopper@example.com', 500 );
		$this->act_as( 7 );

		$result = ( new Credit_Balance_Controller( $this->ledger ) )->me( new WP_REST_Request() );

		$this->assertIsArray( $result );
		$this->assertSame( 'shopper@example.com', $result['email'] );
		$this->assertSame( '500.00', $result['balance'] );
	}

	// ----- CI-2: rounding -------------------------------------------------

	public function test_ci2_grant_rounds_to_price_decimals(): void {
		$GLOBALS['__test_price_decimals'] = 0;

		$result = ( new Credit_Grant_Controller( $this->ledger ) )->grant(
			new WP_REST_Request( array( 'email' => 'a@example.com', 'amount' => 100.5, 'idem_key' => 'g1' ) )
		);

		$this->assertIsArray( $result );
		$this->assertSame( 101.0, $this->ledger->balance( 'a@example.com' ) );
	}

	public function test_ci2_grant_that_rounds_to_zero_is_rejected(): void {
		$GLOBALS['__test_price_decimals'] = 0;

		$result = ( new Credit_Grant_Controller( $this->ledger ) )->grant(
			new WP_REST_Request( array( 'email' => 'a@example.com', 'amount' => 0.4, 'idem_key' => 'g1' ) )
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'storedash_credit_invalid_amount', $result->get_error_code() );
		$this->assertSame( 0.0, $this->ledger->balance( 'a@example.com' ) );
	}

	public function test_ci2_adjust_rounds_the_amount_to_price_decimals(): void {
		$GLOBALS['__test_price_decimals'] = 0;
		$this->seed_credit( 'a@example.com', 100 );

		$result = ( new Credit_Grant_Controller( $this->ledger ) )->adjust(
			new WP_REST_Request( array( 'email' => 'a@example.com', 'amount' => -10.4, 'idem_key' => 'a1', 'note' => 'fix' ) )
		);

		$this->assertIsArray( $result );
		$this->assertSame( 90.0, $this->ledger->balance( 'a@example.com' ) );
	}

	// ----- CI-33: adjust replay ------------------------------------------

	public function test_ci33_replayed_zero_out_adjust_returns_the_original_row(): void {
		$this->seed_credit( 'a@example.com', 50 );
		$controller = new Credit_Grant_Controller( $this->ledger );
		$body       = array( 'email' => 'a@example.com', 'amount' => -80, 'idem_key' => 'same', 'note' => 'zero out' );

		$first  = $controller->adjust( new WP_REST_Request( $body ) );
		$replay = $controller->adjust( new WP_REST_Request( $body ) );

		$this->assertIsArray( $first );
		$this->assertSame( 0.0, $this->ledger->balance( 'a@example.com' ) );
		$this->assertIsArray( $replay, 'replay must not 409' );
		$this->assertSame( $first['row'], $replay['row'] );
	}

	public function test_ci22_adjust_emptied_by_the_same_call_in_parallel_returns_its_row(): void {
		$ledger = new class() extends Memory_Ledger {
			/** @var callable|null Runs once, right before the balance pre-check. */
			public $winner = null;

			public function balance_for_user( int $user_id ): float {
				if ( $this->winner ) {
					$winner       = $this->winner;
					$this->winner = null;
					$winner( $user_id );
				}
				return parent::balance_for_user( $user_id );
			}
		};
		$this->ledger = $ledger;
		$this->seed_credit( 'a@example.com', 50 );
		$ledger->winner = static function ( $user_id ) use ( $ledger ) {
			$ledger->consume_for_user( $user_id, 'a@example.com', 50, array( 'idem_key' => 'adjust:same', 'type' => Ledger::TYPE_ADJUST ) );
		};

		$result = ( new Credit_Grant_Controller( $ledger ) )->adjust(
			new WP_REST_Request( array( 'email' => 'a@example.com', 'amount' => -50, 'idem_key' => 'same', 'note' => 'n' ) )
		);

		$this->assertIsArray( $result, 'not a 409: the adjust went through' );
		$this->assertCount( 2, $ledger->rows );
	}

	public function test_ci33_new_adjust_on_empty_balance_still_409s(): void {
		$result = ( new Credit_Grant_Controller( $this->ledger ) )->adjust(
			new WP_REST_Request( array( 'email' => 'a@example.com', 'amount' => -5, 'idem_key' => 'fresh', 'note' => 'n' ) )
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'storedash_credit_insufficient', $result->get_error_code() );
		$this->assertSame( 409, $result->data['status'] );
	}

	// ----- CI-6: rules sync ----------------------------------------------

	private static function rule( string $id, string $name = 'Rule' ): array {
		return array(
			'supabase_id' => $id,
			'name'        => $name,
			'kind'        => 'percent',
			'value'       => 5,
		);
	}

	public function test_ci6_failed_insert_rolls_back_and_sync_answers_500(): void {
		$wpdb              = new Credit_Rules_Test_WPDB();
		$wpdb->insert_hook = static function ( $data ) {
			return 'bad' !== $data['supabase_id'];
		};
		$GLOBALS['wpdb'] = $wpdb;
		$before          = get_option( Settings::OPTION, null );

		$result = ( new Credit_Sync_Controller( null, $this->ledger ) )->sync(
			new WP_REST_Request(
				array(
					'settings' => array( 'enabled' => true, 'max_spend_pct' => 12 ),
					'rules'    => array( self::rule( 'ok-1' ), self::rule( 'bad' ), self::rule( 'ok-2' ) ),
				)
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'storedash_credit_rules_failed', $result->get_error_code() );
		$this->assertSame( 500, $result->data['status'] );
		$this->assertSame( 'ROLLBACK', end( $wpdb->queries ) );
		$this->assertNotContains( 'COMMIT', $wpdb->queries );
		$this->assertSame( $before, get_option( Settings::OPTION, null ), 'CI-3: settings untouched when the rules roll back' );
	}

	public function test_ci6_clean_sync_commits_and_reports_every_rule(): void {
		$wpdb            = new Credit_Rules_Test_WPDB();
		$GLOBALS['wpdb'] = $wpdb;

		$result = ( new Credit_Sync_Controller( null, $this->ledger ) )->sync(
			new WP_REST_Request(
				array(
					'settings' => array( 'enabled' => true ),
					'rules'    => array( self::rule( 'ok-1' ), self::rule( 'ok-2' ) ),
				)
			)
		);

		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'] );
		$this->assertSame( 2, $result['rules_synced'] );
		$this->assertSame( 'COMMIT', end( $wpdb->queries ) );
	}

	/** The silent case: nothing in the payload can hit the UNIQUE key of a row the DELETE left behind. */
	public static function failing_replace_queries(): array {
		return array(
			'delete, last rule removed' => array( 'DELETE', array() ),
			'delete, all rules new'     => array( 'DELETE', array( self::rule( 'new-1' ) ) ),
			'commit'                    => array( 'COMMIT', array( self::rule( 'ok-1' ) ) ),
		);
	}

	/** @dataProvider failing_replace_queries */
	public function test_ci19_failed_delete_or_commit_rolls_back_and_sync_answers_500( string $query, array $rules ): void {
		$wpdb                    = new Credit_Rules_Test_WPDB();
		$wpdb->fail_query        = $query;
		$GLOBALS['wpdb']         = $wpdb;
		$before                  = get_option( Settings::OPTION, null );
		StoreDash_Helpers::$logs = array();

		$result = ( new Credit_Sync_Controller( null, $this->ledger ) )->sync(
			new WP_REST_Request(
				array(
					'settings' => array( 'enabled' => true, 'max_spend_pct' => 12 ),
					'rules'    => $rules,
				)
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'storedash_credit_rules_failed', $result->get_error_code() );
		$this->assertSame( 500, $result->data['status'] );
		$this->assertSame( 'ROLLBACK', end( $wpdb->queries ) );
		$this->assertStringContainsString( 'Lock wait timeout', StoreDash_Helpers::$logs[0]['message'], 'error read before ROLLBACK clears it' );
		$this->assertSame( $before, get_option( Settings::OPTION, null ), 'settings untouched' );
	}

	public function test_ci19_empty_rule_list_on_an_empty_table_still_succeeds(): void {
		$wpdb            = new Credit_Rules_Test_WPDB();
		$GLOBALS['wpdb'] = $wpdb;

		$this->assertSame( 0, ( new Rules_Repository() )->replace_all( array() ) );
		$this->assertSame( 'COMMIT', end( $wpdb->queries ) );
	}

	public function test_ci6_long_multibyte_name_is_cut_by_character(): void {
		$name = str_repeat( 'Þ', 200 ); // 400 bytes.
		$rule = Rules_Repository::normalize( self::rule( 'x', $name ) );

		$this->assertSame( 191, mb_strlen( $rule['name'] ) );
		$this->assertTrue( mb_check_encoding( $rule['name'], 'UTF-8' ) );
	}

	// ----- CI-3: amount 0 ------------------------------------------------

	public function test_ci3_explicit_zero_applies_nothing_and_empty_applies_max(): void {
		$max = 300.0;

		$this->assertSame( '0', Credit_Request::normalize_amount( 0 ) );
		$this->assertSame( '0', Credit_Request::normalize_amount( '0' ) );
		$this->assertSame( '0', Credit_Request::normalize_amount( -5 ) );
		$this->assertSame( 0.0, Fee_Calculator::applied( $max, Credit_Request::normalize_amount( 0.0 ), 0 ) );

		$this->assertNull( Credit_Request::normalize_amount( null ) );
		$this->assertNull( Credit_Request::normalize_amount( '' ) );
		$this->assertSame( $max, Fee_Calculator::applied( $max, Credit_Request::normalize_amount( null ), 0 ) );

		$this->assertSame( '120.5', Credit_Request::normalize_amount( '120.5' ) );
		$this->assertSame( 120.0, Fee_Calculator::applied( $max, Credit_Request::normalize_amount( '120.5' ), 0 ) );
	}
}
