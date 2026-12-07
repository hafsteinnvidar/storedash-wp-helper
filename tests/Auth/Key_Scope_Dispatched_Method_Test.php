<?php
/**
 * A consumer key's read/write scope is enforced on the HTTP method WordPress
 * actually dispatches, not only on the raw request method.
 *
 * Hole this pins (helper audit 2026-12-07, MF-29): the scope was checked once,
 * inside `determine_current_user`, against `$_SERVER['REQUEST_METHOD']`.
 * WP_REST_Server::serve_request() then replaces the method with
 * `$_GET['_method']` or the `X-HTTP-Method-Override` header, so a READ-ONLY
 * key could send `GET /wp-json/storedash/v1/store-config?_method=POST` and
 * reach the POST handler (and every other storedash write). WooCommerce's own
 * re-check on `rest_pre_dispatch` only covers requests WooCommerce
 * authenticated (`wc/` routes), never storedash/v1.
 *
 * Invariants:
 *  1. read key  → dispatched GET/HEAD/OPTIONS pass, any dispatched write is 403.
 *  2. write key → dispatched writes pass, a dispatched read is 403.
 *  3. read_write key → every dispatched method passes, method override included.
 *  4. Requests this handler did NOT authenticate (cookie, WooCommerce core
 *     keys, other plugins) are never touched, whatever the method.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

// Shared stubs may already come from another Auth test when the suite runs
// as a whole; every stub here is guarded.
if ( ! function_exists( 'add_action' ) ) {
	function add_action() {}
}
if ( ! function_exists( 'add_filter' ) ) {
	function add_filter() {}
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
if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( $value ) {
		return $value;
	}
}
if ( ! function_exists( 'rest_get_url_prefix' ) ) {
	function rest_get_url_prefix() {
		return 'wp-json';
	}
}
if ( ! function_exists( 'trailingslashit' ) ) {
	function trailingslashit( $value ) {
		return rtrim( $value, '/' ) . '/';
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
if ( ! function_exists( 'user_can' ) ) {
	function user_can() {
		return true;
	}
}
if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can() {
		return true;
	}
}
if ( ! function_exists( 'get_user_by' ) ) {
	function get_user_by( $field, $user_id ) {
		$user     = new stdClass();
		$user->ID = (int) $user_id;
		return $user;
	}
}
if ( ! class_exists( 'StoreDash_Helpers' ) ) {
	class StoreDash_Helpers {
		public static function get_server_var( $key, $type = 'text' ) {
			return isset( $_SERVER[ $key ] ) ? $_SERVER[ $key ] : '';
		}
		public static function log_message( $message, $level = 'info' ) {}
		public static function debug_log( $message, $context = array() ) {}
	}
}
if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public $code;
		public $message;
		public $data;
		public function __construct( $code = '', $message = '', $data = '' ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}
		public function get_error_code() {
			return $this->code;
		}
	}
}

/** Minimal $wpdb stand-in: WooCommerce API key rows by hashed consumer key. */
class SD_Scope_Test_WPDB {
	public $prefix = 'wp_';
	public $rows   = array();
	private $last_hashed_key = '';
	public function prepare( $query, ...$args ) {
		$this->last_hashed_key = (string) $args[0];
		return $query;
	}
	public function get_row( $query ) {
		return isset( $this->rows[ $this->last_hashed_key ] ) ? $this->rows[ $this->last_hashed_key ] : null;
	}
}

/**
 * Stand-in for the WP_REST_Request the REST server dispatches: the final
 * route and the final method (after `?_method=` / X-HTTP-Method-Override).
 */
class SD_Scope_Test_REST_Request {
	private $route;
	private $method;
	public function __construct( string $route, string $method ) {
		$this->route  = $route;
		$this->method = $method;
	}
	public function get_route() {
		return $this->route;
	}
	public function get_method() {
		return $this->method;
	}
}

require_once __DIR__ . '/../../inc/core/class-storedash-rest-route.php';
require_once __DIR__ . '/../../inc/core/class-storedash-auth-handler.php';

/**
 * @covers StoreDash_Auth_Handler::guard_route_scope
 * @covers StoreDash_Auth_Handler::authenticate_api_keys_for_storedash
 */
class Key_Scope_Dispatched_Method_Test extends TestCase {

	const STORE_CONFIG = '/storedash/v1/store-config';

	protected function setUp(): void {
		$GLOBALS['wpdb'] = new SD_Scope_Test_WPDB();
		unset( $GLOBALS['wp'], $GLOBALS['sd_test_user_lookup'], $_GET['rest_route'] );
		$_SERVER['REQUEST_URI']    = '/wp-json/storedash/v1/store-config';
		$_SERVER['REQUEST_METHOD'] = 'GET';
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] );
		$this->reset_handler_flag();
	}

	protected function tearDown(): void {
		$this->reset_handler_flag();
	}

	/** The "authenticated here" flag is static; clear it between tests. */
	private function reset_handler_flag(): void {
		$prop = new ReflectionProperty( StoreDash_Auth_Handler::class, 'authenticated_here' );
		if ( PHP_VERSION_ID < 80100 ) {
			$prop->setAccessible( true );
		}
		$prop->setValue( null, false );
	}

	/**
	 * Register a key row with the given scope and send it as Basic auth.
	 *
	 * @return string The Authorization header value (to re-send the same key).
	 */
	private function arm_key( string $permissions, int $user_id = 42 ): string {
		$ck = 'ck_' . uniqid( '', true );
		$cs = 'cs_secret';

		$row                  = new stdClass();
		$row->key_id          = 1;
		$row->user_id         = $user_id;
		$row->permissions     = $permissions;
		$row->consumer_secret = $cs;

		$GLOBALS['wpdb']->rows[ wc_api_hash( $ck ) ] = $row;
		$_SERVER['HTTP_AUTHORIZATION']               = 'Basic ' . base64_encode( $ck . ':' . $cs );

		return $_SERVER['HTTP_AUTHORIZATION'];
	}

	/** Authenticate the armed key on a raw request method, as determine_current_user does. */
	private function authenticate( string $raw_method ) {
		$_SERVER['REQUEST_METHOD'] = $raw_method;
		return StoreDash_Auth_Handler::instance()->authenticate_api_keys_for_storedash( false );
	}

	/** What rest_pre_dispatch returns for the dispatched route + method. */
	private function dispatch( string $method, string $route = self::STORE_CONFIG ) {
		return StoreDash_Auth_Handler::instance()->guard_route_scope( null, null, new SD_Scope_Test_REST_Request( $route, $method ) );
	}

	private function assertRefused( $result, string $message ): void {
		$this->assertInstanceOf( WP_Error::class, $result, $message );
		$this->assertSame( 'storedash_rest_forbidden', $result->get_error_code() );
		$this->assertSame( 403, $result->data['status'] );
	}

	// ----- the hole ------------------------------------------------------

	/**
	 * GET /wp-json/storedash/v1/store-config?_method=POST with a read-only key.
	 *
	 * @dataProvider write_methods
	 */
	public function test_read_key_cannot_reach_a_write_handler_via_method_override( string $dispatched ): void {
		$this->arm_key( 'read' );
		$this->assertSame( 42, $this->authenticate( 'GET' ), 'a read key authenticates on a raw GET' );

		$this->assertRefused( $this->dispatch( $dispatched ), "read-only key must not reach a $dispatched handler" );
	}

	/**
	 * POST /wp-json/storedash/v1/...?_method=GET with a write-only key.
	 *
	 * @dataProvider read_methods
	 */
	public function test_write_key_cannot_reach_a_read_handler_via_method_override( string $dispatched ): void {
		$this->arm_key( 'write' );
		$this->assertSame( 42, $this->authenticate( 'POST' ), 'a write key authenticates on a raw POST' );

		$this->assertRefused( $this->dispatch( $dispatched ), "write-only key must not reach a $dispatched handler" );
	}

	public function test_scope_is_still_enforced_when_the_key_comes_from_the_request_cache(): void {
		$this->arm_key( 'read' );
		$this->assertSame( 42, $this->authenticate( 'GET' ) );
		// determine_current_user fires again in the same request: cache hit.
		$this->assertSame( 42, $this->authenticate( 'GET' ) );

		$this->assertRefused( $this->dispatch( 'POST' ), 'a cached read-only key must stay read-only' );
		$this->assertNull( $this->dispatch( 'GET' ) );
	}

	public function test_scope_follows_the_key_that_authenticated_last(): void {
		$read_header = $this->arm_key( 'read' );
		$this->assertSame( 42, $this->authenticate( 'GET' ) );

		$this->arm_key( 'read_write', 43 );
		$this->assertSame( 43, $this->authenticate( 'GET' ) );
		$this->assertNull( $this->dispatch( 'POST' ), 'the read_write key must not inherit the earlier read scope' );

		// Back to the read key, now answered from the request cache.
		$_SERVER['HTTP_AUTHORIZATION'] = $read_header;
		$this->assertSame( 42, $this->authenticate( 'GET' ) );
		$this->assertRefused( $this->dispatch( 'POST' ), 'the read key must not inherit the read_write scope' );
	}

	// ----- what must keep working ----------------------------------------

	/**
	 * @dataProvider all_methods
	 */
	public function test_read_write_key_passes_every_dispatched_method( string $dispatched ): void {
		// Raw POST + X-HTTP-Method-Override: PUT, raw GET + ?_method=DELETE, ...
		foreach ( array( 'GET', 'POST' ) as $raw_method ) {
			$this->reset_handler_flag();
			$this->arm_key( 'read_write' );
			$this->assertSame( 42, $this->authenticate( $raw_method ) );

			$this->assertNull( $this->dispatch( $dispatched ), "read_write key, raw $raw_method, dispatched $dispatched" );
			$this->assertNull( $this->dispatch( $dispatched, '/woodash/v1/products' ) );
		}
	}

	/**
	 * @dataProvider read_methods
	 */
	public function test_read_key_passes_every_read_method( string $method ): void {
		$this->arm_key( 'read' );
		$this->assertSame( 42, $this->authenticate( $method ) );

		$this->assertNull( $this->dispatch( $method ) );
		$this->assertNull( $this->dispatch( $method, '/storedash/v1/status' ) );
	}

	/**
	 * @dataProvider write_methods
	 */
	public function test_write_key_passes_every_write_method( string $method ): void {
		$this->arm_key( 'write' );
		$this->assertSame( 42, $this->authenticate( $method ) );

		$this->assertNull( $this->dispatch( $method ) );
		// Raw POST carrying X-HTTP-Method-Override: PUT / PATCH / DELETE.
		$this->assertNull( $this->dispatch( 'DELETE' ) );
	}

	public function test_dispatched_method_is_matched_case_insensitively(): void {
		$this->arm_key( 'read' );
		$this->assertSame( 42, $this->authenticate( 'GET' ) );

		$this->assertNull( $this->dispatch( 'get' ) );
		$this->assertRefused( $this->dispatch( 'post' ), 'lower-case method must not slip past the scope' );
	}

	/**
	 * @dataProvider all_methods
	 */
	public function test_requests_this_handler_did_not_authenticate_are_never_touched( string $dispatched ): void {
		// Cookie auth, WooCommerce core key auth, the customer token bridge,
		// another plugin's route: this handler never set the user.
		foreach ( array( self::STORE_CONFIG, '/wc/v3/orders', '/wp/v2/posts', '/other-plugin/v1/things' ) as $route ) {
			$this->assertNull( $this->dispatch( $dispatched, $route ), "$dispatched $route must pass untouched" );
		}
	}

	public function test_a_refused_raw_method_never_authenticates_so_the_guard_stays_out(): void {
		// Raw POST with a read key: refused at authentication (unchanged), so
		// the request is anonymous and the routes' permission_callback 401s it.
		$this->arm_key( 'read' );
		$this->assertFalse( $this->authenticate( 'POST' ) );
		$this->assertFalse( StoreDash_Auth_Handler::authenticated_here() );

		$this->assertNull( $this->dispatch( 'POST' ), 'no second rejection for a request this handler did not authenticate' );
	}

	public function test_scope_check_never_overrides_an_existing_short_circuit(): void {
		$this->arm_key( 'read' );
		$this->assertSame( 42, $this->authenticate( 'GET' ) );

		$existing = new WP_Error( 'other', 'already decided' );
		$this->assertSame(
			$existing,
			StoreDash_Auth_Handler::instance()->guard_route_scope( $existing, null, new SD_Scope_Test_REST_Request( self::STORE_CONFIG, 'POST' ) )
		);
	}

	// ----- providers -----------------------------------------------------

	public function read_methods(): array {
		return array(
			'GET'     => array( 'GET' ),
			'HEAD'    => array( 'HEAD' ),
			'OPTIONS' => array( 'OPTIONS' ),
		);
	}

	public function write_methods(): array {
		return array(
			'POST'   => array( 'POST' ),
			'PUT'    => array( 'PUT' ),
			'PATCH'  => array( 'PATCH' ),
			'DELETE' => array( 'DELETE' ),
		);
	}

	public function all_methods(): array {
		return array_merge( $this->read_methods(), $this->write_methods() );
	}
}
