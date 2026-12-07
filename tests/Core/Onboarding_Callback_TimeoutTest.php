<?php
/**
 * The auth-callback timeout filter may raise a timeout, never lower it.
 *
 * `storedash.php` adds an `http_request_args` filter for requests to the
 * Storedash app's `woo-auth/callback` URL. WordPress applies that filter AFTER
 * the caller's own arguments are merged in. The request that matters is
 * WooCommerce core's key-delivery POST (WC_Auth::post_consumer_data()), which
 * asks for `'timeout' => 60`; the filter used to overwrite that with 30. When
 * the callback then took longer than 30s, WooCommerce treated it as failed and
 * deleted the API key it had just created.
 *
 * Runs in a child PHP process: the filter is a closure registered at file
 * scope of the plugin entry file, which also defines the plugin constants.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

/**
 * @coversNothing
 */
class Onboarding_Callback_TimeoutTest extends TestCase {

	const CALLBACK_URL = 'https://app.storedash.io/api/woo-auth/callback';

	/**
	 * Harness run in the child process. Loads the plugin entry file with the
	 * few WordPress functions it calls at file scope stubbed, then runs every
	 * `http_request_args` callback over the cases read from CASES.
	 */
	const HARNESS = <<<'PHP'
<?php
define( 'ABSPATH', '/' );

$GLOBALS['sd_filters'] = array();

function plugin_dir_path( $file ) {
	return dirname( $file ) . '/';
}
function plugin_dir_url( $file ) {
	return 'https://shop.example/wp-content/plugins/storedash/';
}
function register_activation_hook( $file, $callback ) {}
function register_deactivation_hook( $file, $callback ) {}
function add_action( $hook, $callback, $priority = 10, $args = 1 ) {}
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['sd_filters'][ $hook ][] = $callback;
}
function get_option( $name, $default = false ) {
	return $default;
}
class StoreDash_Helpers {
	public static function debug_log( $message, $context = array() ) {}
}

require ENTRY_FILE;

$callbacks = isset( $GLOBALS['sd_filters']['http_request_args'] ) ? $GLOBALS['sd_filters']['http_request_args'] : array();
$results   = array();
foreach ( CASES as $name => $case ) {
	$args = $case['args'];
	foreach ( $callbacks as $callback ) {
		$args = call_user_func( $callback, $args, $case['url'] );
	}
	$results[ $name ] = $args;
}

echo json_encode(
	array(
		'filters' => count( $callbacks ),
		'results' => $results,
	)
);
PHP;

	/**
	 * Run the entry file's `http_request_args` filter over the given cases.
	 *
	 * @param array<string, array{args: array, url: string}> $cases Cases by name.
	 * @return array{filters: int, results: array<string, array>}
	 */
	private function filter_request_args( array $cases ): array {
		$entry_file = dirname( __DIR__, 2 ) . '/storedash.php';
		$script     = str_replace(
			array( 'ENTRY_FILE', 'CASES' ),
			array( var_export( $entry_file, true ), var_export( $cases, true ) ),
			self::HARNESS
		);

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
		$this->assertSame( 1, $result['filters'], 'the entry file registers exactly one http_request_args filter' );

		return $result;
	}

	public function test_woocommerce_key_delivery_post_keeps_its_60s_timeout(): void {
		$result = $this->filter_request_args(
			array(
				'wc_auth' => array(
					'args' => array(
						'method'  => 'POST',
						'timeout' => 60,
					),
					'url'  => self::CALLBACK_URL,
				),
			)
		);

		$this->assertSame(
			array(
				'method'  => 'POST',
				'timeout' => 60,
			),
			$result['results']['wc_auth'],
			'WC_Auth::post_consumer_data() asks for 60s; the filter must not cut it to 30s'
		);
	}

	public function test_shorter_callback_timeouts_are_still_raised_to_30s(): void {
		$result = $this->filter_request_args(
			array(
				'diagnostics' => array(
					'args' => array( 'timeout' => 15 ),
					'url'  => self::CALLBACK_URL,
				),
				'wp_default'  => array(
					'args' => array( 'timeout' => 5 ),
					'url'  => self::CALLBACK_URL . '?store=1',
				),
				'no_timeout'  => array(
					'args' => array( 'method' => 'GET' ),
					'url'  => self::CALLBACK_URL,
				),
			)
		);

		$this->assertSame( array( 'timeout' => 30 ), $result['results']['diagnostics'] );
		$this->assertSame( array( 'timeout' => 30 ), $result['results']['wp_default'] );
		$this->assertSame(
			array(
				'method'  => 'GET',
				'timeout' => 30,
			),
			$result['results']['no_timeout']
		);
	}

	public function test_every_other_outbound_request_is_left_alone(): void {
		$cases = array(
			'other_app_path' => array(
				'args' => array( 'timeout' => 5 ),
				'url'  => 'https://app.storedash.io/api/woo-auth/health',
			),
			'other_host'     => array(
				'args' => array( 'timeout' => 5 ),
				'url'  => 'https://payments.example/woo-auth/callback',
			),
			'webhook'        => array(
				'args' => array(
					'timeout' => 3,
					'body'    => '{}',
				),
				'url'  => 'https://webhooks.example/abc',
			),
		);

		$result = $this->filter_request_args( $cases );

		foreach ( $cases as $name => $case ) {
			$this->assertSame( $case['args'], $result['results'][ $name ], $name );
		}
	}
}
