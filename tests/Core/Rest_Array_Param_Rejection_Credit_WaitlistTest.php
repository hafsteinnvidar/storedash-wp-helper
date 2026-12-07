<?php
/**
 * Same rule as Rest_Array_Param_RejectionTest, for the two routes outside
 * inc/api/ that hand a raw `email` parameter to sanitize_email():
 * - GET  credit/balance      `email`
 * - POST waitlist/entries    `customer_email`
 *
 * An array (`?email[]=x`, or a JSON array) must get WordPress's ordinary 400
 * "invalid parameter", not a PHP error inside sanitize_email() (a fatal
 * TypeError on PHP 8, raised before the route's permission check). Every text
 * value keeps behaving exactly as before.
 *
 * Every test runs in its own PHP process: the fixture defines global
 * WordPress doubles that must not leak into other suites.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

/**
 * @covers StoreDash\Credit\Route_Registry
 * @covers StoreDash\Services\Waitlist\Waitlist_API
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class Rest_Array_Param_Rejection_Credit_WaitlistTest extends TestCase {

	const REJECTED = '400 rest_invalid_param';

	protected function setUp(): void {
		require_once __DIR__ . '/fixtures/rest-param-stubs.php';
		$GLOBALS['sd_test_routes'] = array();
	}

	/**
	 * WordPress's order for one parameter: validate_callback (skipped for
	 * null), then sanitize_callback. Both run before permission_callback.
	 *
	 * @return mixed self::REJECTED, or the value the route callback receives.
	 */
	private function dispatch_param( string $route, string $key, $value ) {
		$this->assertArrayHasKey( $route, $GLOBALS['sd_test_routes'] );
		$arg = $GLOBALS['sd_test_routes'][ $route ]['args'][ $key ];

		if ( null !== $value && ! empty( $arg['validate_callback'] ) ) {
			$valid = call_user_func( $arg['validate_callback'], $value, null, $key );
			if ( false === $valid || $valid instanceof WP_Error ) {
				return self::REJECTED;
			}
		}

		if ( ! empty( $arg['sanitize_callback'] ) ) {
			$value = call_user_func( $arg['sanitize_callback'], $value, null, $key );
		}

		return $value;
	}

	private function register_credit(): string {
		require_once __DIR__ . '/../../inc/Credit/Route_Registry.php';
		// Only the route table: skip the constructor's permission wiring.
		$registry = ( new ReflectionClass( 'StoreDash\Credit\Route_Registry' ) )->newInstanceWithoutConstructor();
		$registry->register_routes();
		return '/credit/balance';
	}

	private function register_waitlist(): string {
		foreach ( array( 'MINUTE_IN_SECONDS' => 60, 'HOUR_IN_SECONDS' => 3600, 'DAY_IN_SECONDS' => 86400 ) as $name => $seconds ) {
			if ( ! defined( $name ) ) {
				define( $name, $seconds );
			}
		}
		require_once __DIR__ . '/../../inc/services/waitlist/class-waitlist-api.php';
		( new StoreDash\Services\Waitlist\Waitlist_API() )->register_routes();
		return '/waitlist/entries';
	}

	public function non_text_values(): array {
		return array(
			'query array (email[]=x)' => array( array( 'x' ) ),
			'empty array'             => array( array() ),
			'nested array'            => array( array( 'a' => array( 'b' => 'c' ) ) ),
			'json object'             => array( array( 'email' => 'shopper@example.com' ) ),
		);
	}

	/**
	 * @dataProvider non_text_values
	 */
	public function test_credit_balance_email_array_is_a_plain_400( $value ): void {
		$route = $this->register_credit();

		$this->assertSame( self::REJECTED, $this->dispatch_param( $route, 'email', $value ) );
	}

	/**
	 * @dataProvider non_text_values
	 */
	public function test_waitlist_entry_email_array_is_a_plain_400( $value ): void {
		$route = $this->register_waitlist();

		$this->assertSame( self::REJECTED, $this->dispatch_param( $route, 'customer_email', $value ) );
	}

	public function test_credit_balance_email_text_behaves_as_before(): void {
		$route = $this->register_credit();

		$this->assertSame( 'shopper@example.com', $this->dispatch_param( $route, 'email', 'shopper@example.com' ) );
		$this->assertSame( 'shopper@example.com', $this->dispatch_param( $route, 'email', ' shopper@example.com ' ) );
		// Sanitised to '', never rejected at this layer: the controller answers.
		$this->assertSame( '', $this->dispatch_param( $route, 'email', 'not-an-email' ) );
		$this->assertSame( '', $this->dispatch_param( $route, 'email', '' ) );
	}

	public function test_waitlist_entry_email_text_behaves_as_before(): void {
		$route = $this->register_waitlist();

		$this->assertSame( 'shopper@example.com', $this->dispatch_param( $route, 'customer_email', 'shopper@example.com' ) );
		$this->assertSame( '', $this->dispatch_param( $route, 'customer_email', 'not-an-email' ) );
		// '' is the default for an SMS-only signup: still accepted.
		$this->assertSame( '', $this->dispatch_param( $route, 'customer_email', '' ) );
	}

	public function test_only_the_array_guard_was_added_to_the_route_arguments(): void {
		$credit   = $this->register_credit();
		$waitlist = $this->register_waitlist();

		$email = $GLOBALS['sd_test_routes'][ $credit ]['args']['email'];
		$this->assertTrue( $email['required'] );
		$this->assertSame( 'string', $email['type'] );
		$this->assertSame( 'sanitize_email', $email['sanitize_callback'] );

		$email = $GLOBALS['sd_test_routes'][ $waitlist ]['args']['customer_email'];
		$this->assertFalse( $email['required'] );
		$this->assertSame( 'string', $email['type'] );
		$this->assertSame( 100, $email['maxLength'] );
		$this->assertSame( '', $email['default'] );
		$this->assertSame( 'sanitize_email', $email['sanitize_callback'] );
	}
}
