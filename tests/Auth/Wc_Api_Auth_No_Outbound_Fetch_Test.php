<?php
/**
 * The auth handler must never fetch a URL a logged-out visitor chose.
 *
 * Hole this pins (helper audit 2026-12-07, MF-16): the handler hooked
 * `woocommerce_api_auth` with a debug callback that ran
 * `wp_remote_get( $_GET['callback_url'] )`. WooCommerce fires
 * `do_action( 'woocommerce_api_' . $_GET['wc-api'] )` on `parse_request` for
 * ANY visitor, with no login (LegacyRestApiStub::maybe_process_wc_api_query_var(),
 * and the Legacy REST API extension does the same). So
 * `GET /?wc-api=auth&app_name=StoreDash&callback_url=<any url>` made the store
 * request that URL — loopback, private network and cloud metadata hosts
 * included, because `wp_remote_get()` does not reject unsafe URLs.
 *
 * The real store-connect flow is WooCommerce's own `/wc-auth/v1/authorize`
 * (WC_Auth), which never fires `woocommerce_api_auth`, so nothing legitimate
 * depends on that hook.
 *
 * Runs the handler in a child PHP process: the hooks are registered by the
 * handler's constructor at file load, and inside the suite `add_action()` is
 * already a no-op stub owned by whichever test file loaded first — a fresh
 * process is the only way to see what the handler really registers.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

/**
 * @covers StoreDash_Auth_Handler
 */
class Wc_Api_Auth_No_Outbound_Fetch_Test extends TestCase {

	/**
	 * Harness run in the child process. Records every hook the handler
	 * registers and every outbound HTTP call, then dispatches the public
	 * `wc-api=auth` request the way WooCommerce does.
	 */
	const HARNESS = <<<'PHP'
<?php
define( 'ABSPATH', '/' );

$GLOBALS['sd_hooks'] = array();
$GLOBALS['sd_http']  = array();

function add_action( $hook, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['sd_hooks'][ $hook ][] = $callback;
}
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['sd_hooks'][ $hook ][] = $callback;
}
function wp_unslash( $value ) {
	return $value;
}
function sanitize_text_field( $value ) {
	return is_string( $value ) ? trim( $value ) : $value;
}
function absint( $value ) {
	return abs( (int) $value );
}
// The real esc_url_raw() only strips disallowed protocols: http://<private ip>/ survives.
function esc_url_raw( $value ) {
	return $value;
}
function is_wp_error( $thing ) {
	return false;
}
function wp_remote_retrieve_response_code( $response ) {
	return 200;
}
function sd_record_http( $url ) {
	$GLOBALS['sd_http'][] = $url;
	return array( 'response' => array( 'code' => 200 ) );
}
function wp_remote_get( $url, $args = array() ) {
	return sd_record_http( $url );
}
function wp_remote_post( $url, $args = array() ) {
	return sd_record_http( $url );
}
function wp_remote_head( $url, $args = array() ) {
	return sd_record_http( $url );
}
function wp_remote_request( $url, $args = array() ) {
	return sd_record_http( $url );
}
function wp_safe_remote_get( $url, $args = array() ) {
	return sd_record_http( $url );
}
function wp_safe_remote_post( $url, $args = array() ) {
	return sd_record_http( $url );
}
function wp_safe_remote_request( $url, $args = array() ) {
	return sd_record_http( $url );
}
class StoreDash_Helpers {
	public static function get_server_var( $key, $type = 'text' ) {
		return isset( $_SERVER[ $key ] ) ? $_SERVER[ $key ] : '';
	}
	public static function log_message( $message, $level = 'info' ) {}
	public static function debug_log( $message, $context = array() ) {}
}

// Self-instantiates at file scope, so the constructor's hooks are recorded.
require HANDLER_FILE;

// Logged-out visitor: GET /?wc-api=auth&app_name=StoreDash&callback_url=<attacker url>.
$_GET = array(
	'wc-api'       => 'auth',
	'app_name'     => 'StoreDash',
	'callback_url' => rawurlencode( 'http://169.254.169.254/latest/meta-data/' ),
);

// WooCommerce: do_action( 'woocommerce_api_' . $api_request ) — no auth check.
$callbacks = isset( $GLOBALS['sd_hooks']['woocommerce_api_auth'] ) ? $GLOBALS['sd_hooks']['woocommerce_api_auth'] : array();
foreach ( $callbacks as $callback ) {
	call_user_func( $callback );
}

echo json_encode(
	array(
		'hooks' => array_keys( $GLOBALS['sd_hooks'] ),
		'http'  => $GLOBALS['sd_http'],
	)
);
PHP;

	/**
	 * Load the real handler in a clean PHP process and replay the request.
	 *
	 * @return array{hooks: string[], http: string[]}
	 */
	private function dispatch_public_wc_api_auth_request(): array {
		$handler_file = dirname( __DIR__, 2 ) . '/inc/core/class-storedash-auth-handler.php';
		$script       = str_replace( 'HANDLER_FILE', var_export( $handler_file, true ), self::HARNESS );

		$process = proc_open(
			array( PHP_BINARY ),
			array(
				0 => array( 'pipe', 'r' ),
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes
		);
		$this->assertIsResource( $process, 'could not start the child PHP process' );

		fwrite( $pipes[0], $script );
		fclose( $pipes[0] );
		$stdout = stream_get_contents( $pipes[1] );
		$stderr = stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$exit_code = proc_close( $process );

		$this->assertSame( 0, $exit_code, "child process failed:\n$stdout\n$stderr" );

		$result = json_decode( $stdout, true );
		$this->assertIsArray( $result, "child process printed no JSON:\n$stdout\n$stderr" );

		return $result;
	}

	public function test_logged_out_wc_api_auth_request_does_not_fetch_the_callback_url(): void {
		$result = $this->dispatch_public_wc_api_auth_request();

		$this->assertSame(
			array(),
			$result['http'],
			'an unauthenticated ?wc-api=auth request must not trigger an outbound HTTP fetch to a visitor-chosen URL'
		);
		$this->assertNotContains(
			'woocommerce_api_auth',
			$result['hooks'],
			'the handler must not hook woocommerce_api_auth (public: reachable via ?wc-api=auth)'
		);
	}

	public function test_the_authentication_hooks_are_still_registered(): void {
		$result = $this->dispatch_public_wc_api_auth_request();

		// Guards the other direction: the consumer-key auth, the route-scope
		// guard and the store-config route must survive any cleanup here.
		foreach ( array( 'determine_current_user', 'rest_pre_dispatch', 'rest_api_init' ) as $hook ) {
			$this->assertContains( $hook, $result['hooks'], "$hook must stay hooked" );
		}
	}
}
