<?php
/**
 * Route-scope tests for the customer token bridge (security audit 2026-10-13
 * #42; store-credit audit 2026-11-30 CI-17 + MF-6).
 *
 * Invariants:
 *  1. A customer token only authenticates on /wc/store/, on
 *     /storedash/v1/credit/me (+ sub-paths) and on /storedash/v1/credit/claim
 *     (exact). Every other route — other
 *     storedash routes, wp/v2, query-string decoys — is never resolved.
 *  2. guard_route_scope() 403s only requests THIS bridge resolved, only when
 *     the dispatched route is outside the allowlist, and never overrides an
 *     existing short-circuit.
 *  3. MF-6: a junk token + a valid consumer key on credit/me resolves to the
 *     key owner through StoreDash_Auth_Handler, and authenticated_here() is
 *     what lets credit/me refuse it. A valid token never sets that flag.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

// Shared stubs may already come from the other Auth suites; every stub is guarded.
if ( ! function_exists( 'add_action' ) ) {
	function add_action() {}
}
if ( ! function_exists( 'add_filter' ) ) {
	function add_filter() {}
}
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value ) {
		return $value;
	}
}
if ( ! defined( 'REST_REQUEST' ) ) {
	define( 'REST_REQUEST', true );
}
if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( $value ) {
		return $value;
	}
}
if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( $value ) {
		return is_string( $value ) ? trim( $value ) : $value;
	}
}
if ( ! function_exists( 'rest_get_url_prefix' ) ) {
	function rest_get_url_prefix() {
		return 'wp-json';
	}
}
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
	}
}
if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = 'default' ) {
		return $text;
	}
}
if ( ! function_exists( 'wc_api_hash' ) ) {
	function wc_api_hash( $key ) {
		return 'hashed_' . $key;
	}
}
if ( ! function_exists( 'get_user_by' ) ) {
	// Same seam as tests/Auth/Auth_Reentrancy_Test.php, so whichever loads first works.
	function get_user_by( $field, $user_id ) {
		if ( isset( $GLOBALS['sd_test_user_lookup'] ) ) {
			return call_user_func( $GLOBALS['sd_test_user_lookup'], $field, $user_id );
		}
		$user     = new stdClass();
		$user->ID = (int) $user_id;
		return $user;
	}
}

/** wpdb double: get_row() answers by the first value bound in prepare(). */
class SD_Bridge_Test_WPDB {
	public $prefix  = 'wp_';
	public $rows    = array();
	private $bound  = '';
	public function prepare( $query, ...$args ) {
		$this->bound = (string) $args[0];
		return $query;
	}
	public function get_row( $query ) {
		return isset( $this->rows[ $this->bound ] ) ? $this->rows[ $this->bound ] : null;
	}
	public function update() {
		return 1;
	}
	public function delete() {
		return 1;
	}
}

/** Minimal stand-in for WP_REST_Request: only get_route() is read. */
class SD_Bridge_Test_REST_Request {
	private $route;
	public function __construct( string $route ) {
		$this->route = $route;
	}
	public function get_route() {
		return $this->route;
	}
}

require_once __DIR__ . '/../../inc/core/class-storedash-rest-route.php';
require_once __DIR__ . '/../../inc/core/class-storedash-auth-handler.php';
require_once __DIR__ . '/../../inc/core/class-storedash-customer-tokens.php';
require_once __DIR__ . '/../../inc/core/class-storedash-customer-auth-bridge.php';

/**
 * @covers StoreDash_Customer_Auth_Bridge
 * @covers StoreDash_Auth_Handler::authenticated_here
 */
class Customer_Auth_Bridge_Scope_Test extends TestCase {

	protected function setUp(): void {
		$GLOBALS['wpdb'] = new SD_Bridge_Test_WPDB();
		unset( $GLOBALS['wp'], $_GET['rest_route'], $GLOBALS['sd_test_user_lookup'] );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		unset(
			$_SERVER['HTTP_AUTHORIZATION'],
			$_SERVER['REDIRECT_HTTP_AUTHORIZATION'],
			$_SERVER[ StoreDash_Customer_Auth_Bridge::HEADER ]
		);
		$this->set_static( StoreDash_Customer_Auth_Bridge::class, 'resolved', null );
		$this->set_static( StoreDash_Auth_Handler::class, 'authenticated_here', false );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['sd_test_user_lookup'], $_SERVER[ StoreDash_Customer_Auth_Bridge::HEADER ], $_SERVER['HTTP_AUTHORIZATION'] );
		$this->set_static( StoreDash_Customer_Auth_Bridge::class, 'resolved', null );
		$this->set_static( StoreDash_Auth_Handler::class, 'authenticated_here', false );
	}

	/** Both flags are request-scoped statics; reset them between tests. */
	private function set_static( string $class, string $name, $value ): void {
		$prop = new ReflectionProperty( $class, $name );
		if ( PHP_VERSION_ID < 80100 ) {
			$prop->setAccessible( true );
		}
		$prop->setValue( null, $value );
	}

	/**
	 * Pretend the token already resolved to $user_id this request. The route
	 * gate in authenticate_customer() runs BEFORE the memo, so this isolates
	 * the scope decision from the token lookup.
	 */
	private function token_resolved_as( int $user_id ): void {
		$this->set_static( StoreDash_Customer_Auth_Bridge::class, 'resolved', $user_id );
	}

	private function arm_consumer_key( int $user_id ): void {
		$ck = 'ck_' . uniqid( '', true );
		$cs = 'cs_secret';

		$row                  = new stdClass();
		$row->key_id          = 1;
		$row->user_id         = $user_id;
		$row->permissions     = 'read_write';
		$row->consumer_secret = $cs;

		$GLOBALS['wpdb']->rows[ wc_api_hash( $ck ) ] = $row;
		$_SERVER['HTTP_AUTHORIZATION']               = 'Basic ' . base64_encode( $ck . ':' . $cs );

		$GLOBALS['sd_test_user_lookup'] = static function ( $field, $id ) {
			$user     = new stdClass();
			$user->ID = (int) $id;
			return $user;
		};
	}

	// ----- authenticate_customer(): route scope --------------------------

	/**
	 * @dataProvider allowed_routes
	 */
	public function test_token_resolves_on_allowlisted_routes( string $uri ): void {
		$_SERVER['REQUEST_URI'] = $uri;
		$this->token_resolved_as( 7 );

		$this->assertSame( 7, StoreDash_Customer_Auth_Bridge::instance()->authenticate_customer( false ) );
	}

	public function allowed_routes(): array {
		return array(
			'store api cart'       => array( '/wp-json/wc/store/v1/cart' ),
			'store api checkout'   => array( '/wp-json/wc/store/v1/checkout?x=1' ),
			'credit/me'            => array( '/wp-json/storedash/v1/credit/me' ),
			'credit/me sub-path'   => array( '/wp-json/storedash/v1/credit/me/history' ),
			'credit/claim'         => array( '/wp-json/storedash/v1/credit/claim' ),
		);
	}

	/**
	 * @dataProvider refused_routes
	 */
	public function test_token_does_not_resolve_outside_the_allowlist( string $uri ): void {
		$_SERVER['REQUEST_URI'] = $uri;
		$this->token_resolved_as( 7 );

		$this->assertFalse(
			StoreDash_Customer_Auth_Bridge::instance()->authenticate_customer( false ),
			"$uri must not carry a customer token"
		);
	}

	public function refused_routes(): array {
		return array(
			'other credit route'          => array( '/wp-json/storedash/v1/credit/balance' ),
			'credit/me prefix collision'  => array( '/wp-json/storedash/v1/credit/mexico' ),
			'credit/claim sub-path'       => array( '/wp-json/storedash/v1/credit/claim/x' ),
			'credit/claim prefix'         => array( '/wp-json/storedash/v1/credit/claims' ),
			'core users'                  => array( '/wp-json/wp/v2/users' ),
			'query string decoy'          => array( '/wp-json/wp/v2/users?x=/wp-json/wc/store/' ),
			'credit/me decoy in query'    => array( '/wp-json/wp/v2/users?x=/wp-json/storedash/v1/credit/me' ),
			'wc v3 admin api'             => array( '/wp-json/wc/v3/orders' ),
			'not a REST request at all'   => array( '/?x=/wp-json/wc/store/v1/cart' ),
		);
	}

	public function test_rest_route_override_to_core_is_refused(): void {
		$_SERVER['REQUEST_URI'] = '/wp-json/wc/store/v1/cart?rest_route=/wp/v2/users';
		$_GET['rest_route']     = '/wp/v2/users';
		$this->token_resolved_as( 7 );

		$this->assertFalse( StoreDash_Customer_Auth_Bridge::instance()->authenticate_customer( false ) );
	}

	public function test_never_overrides_an_existing_user(): void {
		$_SERVER['REQUEST_URI'] = '/wp-json/wc/store/v1/cart';
		$this->token_resolved_as( 7 );

		$this->assertSame( 3, StoreDash_Customer_Auth_Bridge::instance()->authenticate_customer( 3 ) );
	}

	public function test_unknown_token_does_not_resolve(): void {
		$_SERVER['REQUEST_URI']                               = '/wp-json/storedash/v1/credit/me';
		$_SERVER[ StoreDash_Customer_Auth_Bridge::HEADER ] = 'junk-or-revoked-token';

		$this->assertFalse( StoreDash_Customer_Auth_Bridge::instance()->authenticate_customer( false ) );
	}

	// ----- guard_route_scope() -------------------------------------------

	public function test_guard_passes_when_the_bridge_did_not_resolve(): void {
		$bridge = StoreDash_Customer_Auth_Bridge::instance();

		$this->assertNull( $bridge->guard_route_scope( null, null, new SD_Bridge_Test_REST_Request( '/wp/v2/users' ) ) );
	}

	public function test_guard_allows_allowlisted_routes_and_blocks_the_rest_after_resolving(): void {
		$this->token_resolved_as( 7 );
		$bridge = StoreDash_Customer_Auth_Bridge::instance();

		foreach ( array( '/wc/store/v1/cart', '/storedash/v1/credit/me', '/storedash/v1/credit/me/x', '/storedash/v1/credit/claim' ) as $route ) {
			$this->assertNull( $bridge->guard_route_scope( null, null, new SD_Bridge_Test_REST_Request( $route ) ), "$route must pass" );
		}

		foreach ( array( '/storedash/v1/credit/balance', '/storedash/v1/credit/mexico', '/storedash/v1/credit/claims', '/wp/v2/users', '/wc/v3/orders', '' ) as $route ) {
			$blocked = $bridge->guard_route_scope( null, null, new SD_Bridge_Test_REST_Request( $route ) );
			$this->assertInstanceOf( WP_Error::class, $blocked, "$route must be refused" );
			$this->assertSame( 'storedash_customer_token_forbidden', $blocked->get_error_code() );
			$this->assertSame( 403, $blocked->data['status'] );
		}
	}

	public function test_guard_never_overrides_an_existing_short_circuit(): void {
		$this->token_resolved_as( 7 );
		$existing = new WP_Error( 'other', 'already decided' );

		$this->assertSame(
			$existing,
			StoreDash_Customer_Auth_Bridge::instance()->guard_route_scope( $existing, null, new SD_Bridge_Test_REST_Request( '/wp/v2/users' ) )
		);
	}

	// ----- MF-6: consumer key behind a failed token on credit/me ----------

	/**
	 * Replays WordPress's two determine_current_user passes for
	 * GET /storedash/v1/credit/me with a junk token AND a valid consumer key
	 * (what a headless storefront sends). Pass 1 (WP::init, REST_REQUEST not yet defined
	 * in production) — the bridge fails the token. Pass 2 (WP_REST_Server
	 * clears user 0 and re-resolves) — the handler accepts the key and the
	 * bridge passes the key owner through. authenticated_here() is the signal
	 * Credit_Balance_Controller::me() uses to refuse that identity.
	 */
	public function test_failed_token_plus_consumer_key_is_flagged_as_consumer_key_identity(): void {
		$_SERVER['REQUEST_URI']                            = '/wp-json/storedash/v1/credit/me';
		$_SERVER[ StoreDash_Customer_Auth_Bridge::HEADER ] = 'junk-or-revoked-token';
		$this->arm_consumer_key( 42 );

		$bridge  = StoreDash_Customer_Auth_Bridge::instance();
		$handler = StoreDash_Auth_Handler::instance();

		$this->assertFalse( $bridge->authenticate_customer( false ), 'token must not resolve' );

		$user_id = $handler->authenticate_api_keys_for_storedash( false );
		$user_id = $bridge->authenticate_customer( $user_id );

		$this->assertSame( 42, $user_id, 'the key owner is the current user' );
		$this->assertTrue( StoreDash_Auth_Handler::authenticated_here(), 'credit/me must be able to see it came from the consumer key' );
	}

	public function test_valid_token_plus_consumer_key_never_sets_the_flag(): void {
		$_SERVER['REQUEST_URI'] = '/wp-json/storedash/v1/credit/me';
		$this->arm_consumer_key( 42 );
		$this->token_resolved_as( 7 );

		$bridge  = StoreDash_Customer_Auth_Bridge::instance();
		$handler = StoreDash_Auth_Handler::instance();

		// Init pass: the bridge resolves the token; the handler then sees a user and stands down.
		$user_id = $handler->authenticate_api_keys_for_storedash( $bridge->authenticate_customer( false ) );

		$this->assertSame( 7, $user_id );
		$this->assertFalse( StoreDash_Auth_Handler::authenticated_here() );
	}
}
