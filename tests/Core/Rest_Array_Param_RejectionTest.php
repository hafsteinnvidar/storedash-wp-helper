<?php
/**
 * An array where a REST route expects one text value (`?email[]=x`, or a JSON
 * array) must be answered with WordPress's ordinary 400 "invalid parameter" —
 * not crash inside a string-only WordPress function (is_email(),
 * sanitize_email(), esc_url_raw()), which on PHP 8 is a fatal error before the
 * route's permission check even runs.
 *
 * Covers the routes in inc/api/ that hand a raw parameter to such a function:
 * - GET  smart-coupons/credits      `email`
 * - POST customer-auth/register     `email`
 * - POST settings                   `storedash_storefront_url`
 *
 * Every text value keeps behaving exactly as before.
 *
 * Every test runs in its own PHP process: the fixture defines global
 * WordPress doubles that must not leak into other suites.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

/**
 * @covers StoreDash_API_Smart_Coupons
 * @covers StoreDash_API_Customer_Auth
 * @covers StoreDash_API
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class Rest_Array_Param_RejectionTest extends TestCase {

	const REJECTED = '400 rest_invalid_param';

	protected function setUp(): void {
		require_once __DIR__ . '/fixtures/rest-param-stubs.php';
		$GLOBALS['sd_test_routes'] = array();
	}

	/**
	 * What WordPress does with one parameter of a matched route, in its own
	 * order: WP_REST_Request::has_valid_params() (validate_callback), then
	 * ::sanitize_params() (sanitize_callback). Both run before the route's
	 * permission_callback.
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

	private function register_smart_coupons(): string {
		require_once __DIR__ . '/../../inc/api/smart-coupons.php';
		( new StoreDash_API_Smart_Coupons() )->register_routes();
		return '/smart-coupons/credits';
	}

	private function register_customer_auth(): string {
		require_once __DIR__ . '/../../inc/api/customer-auth.php';
		StoreDash_API_Customer_Auth::instance()->register_routes();
		return '/customer-auth/register';
	}

	private function register_settings(): string {
		require_once __DIR__ . '/../../inc/api/api.php';
		// Only the core routes: skip the constructor's feature wiring.
		$api = ( new ReflectionClass( 'StoreDash_API' ) )->newInstanceWithoutConstructor();
		$api->register_core_routes();
		return '/settings';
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
	public function test_smart_coupons_email_array_is_a_plain_400( $value ): void {
		$route = $this->register_smart_coupons();

		$this->assertSame( self::REJECTED, $this->dispatch_param( $route, 'email', $value ) );
	}

	/**
	 * @dataProvider non_text_values
	 */
	public function test_customer_register_email_array_is_a_plain_400( $value ): void {
		$route = $this->register_customer_auth();

		$this->assertSame( self::REJECTED, $this->dispatch_param( $route, 'email', $value ) );
	}

	/**
	 * @dataProvider non_text_values
	 */
	public function test_settings_storefront_url_array_is_a_plain_400( $value ): void {
		$route = $this->register_settings();

		$this->assertSame( self::REJECTED, $this->dispatch_param( $route, 'storedash_storefront_url', $value ) );
	}

	public function test_smart_coupons_email_text_behaves_as_before(): void {
		$route = $this->register_smart_coupons();

		// Valid address: accepted and handed on untouched (no sanitizer here).
		$this->assertSame( 'shopper@example.com', $this->dispatch_param( $route, 'email', 'shopper@example.com' ) );
		$this->assertSame( 'Shopper+tag@Example.COM', $this->dispatch_param( $route, 'email', 'Shopper+tag@Example.COM' ) );
		// Not an address: the same 400 as before.
		$this->assertSame( self::REJECTED, $this->dispatch_param( $route, 'email', 'not-an-email' ) );
		$this->assertSame( self::REJECTED, $this->dispatch_param( $route, 'email', '' ) );
		$this->assertSame( self::REJECTED, $this->dispatch_param( $route, 'email', 'a@b' ) );
	}

	public function test_customer_register_email_text_behaves_as_before(): void {
		$route = $this->register_customer_auth();

		$this->assertSame( 'shopper@example.com', $this->dispatch_param( $route, 'email', 'shopper@example.com' ) );
		// Sanitised, never rejected at this layer: WooCommerce reports a bad
		// address to the shopper in its own words.
		$this->assertSame( 'shopper@example.com', $this->dispatch_param( $route, 'email', ' shopper@example.com ' ) );
		$this->assertSame( '', $this->dispatch_param( $route, 'email', 'not-an-email' ) );
		$this->assertSame( '', $this->dispatch_param( $route, 'email', '' ) );
	}

	public function test_settings_storefront_url_text_behaves_as_before(): void {
		$route = $this->register_settings();

		$this->assertSame( 'https://shop.example.com', $this->dispatch_param( $route, 'storedash_storefront_url', 'https://shop.example.com' ) );
		$this->assertSame( 'https://shop.example.com/', $this->dispatch_param( $route, 'storedash_storefront_url', ' https://shop.example.com/' ) );
		$this->assertSame( 'http://shop.example.com', $this->dispatch_param( $route, 'storedash_storefront_url', 'shop.example.com' ) );
		// Empty string = "clear the storefront URL": still accepted.
		$this->assertSame( '', $this->dispatch_param( $route, 'storedash_storefront_url', '' ) );
	}

	public function test_only_the_array_guard_was_added_to_the_route_arguments(): void {
		$smart    = $this->register_smart_coupons();
		$register = $this->register_customer_auth();
		$settings = $this->register_settings();

		$email = $GLOBALS['sd_test_routes'][ $smart ]['args']['email'];
		$this->assertTrue( $email['required'] );
		$this->assertArrayNotHasKey( 'sanitize_callback', $email );

		$email = $GLOBALS['sd_test_routes'][ $register ]['args']['email'];
		$this->assertTrue( $email['required'] );
		$this->assertSame( 'string', $email['type'] );
		$this->assertSame( 'sanitize_email', $email['sanitize_callback'] );

		$url = $GLOBALS['sd_test_routes'][ $settings ]['args']['storedash_storefront_url'];
		$this->assertArrayNotHasKey( 'required', $url );
		$this->assertSame( 'string', $url['type'] );
		$this->assertSame( 'esc_url_raw', $url['sanitize_callback'] );
	}
}
