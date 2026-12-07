<?php
/**
 * The emails controller registers exactly one route set, on `storedash/v1`.
 *
 * Pins the REST contract the dashboard reads (`GET|POST|PUT|PATCH
 * /wp-json/storedash/v1/emails`) so the registration code can be simplified
 * without changing what WordPress is told: same namespace, same route, same
 * methods, same callbacks, same permission callbacks, same args schema.
 *
 * Runs in a child PHP process: inside the suite `register_rest_route()` and
 * `WP_REST_Server` belong to whichever test file loaded first, so a fresh
 * process is the only way to see exactly what the controller registers.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

/**
 * @covers StoreDash_API_Emails
 */
class Emails_Controller_Route_RegistrationTest extends TestCase {

	/**
	 * Harness run in the child process. Records every register_rest_route() call.
	 */
	const HARNESS = <<<'PHP'
<?php
define( 'ABSPATH', '/' );

$GLOBALS['sd_routes'] = array();

class WP_REST_Server {
	const READABLE = 'GET';
	const EDITABLE = 'POST, PUT, PATCH';
}

function register_rest_route( $namespace, $route, $args = array(), $override = false ) {
	foreach ( $args as $index => $handler ) {
		foreach ( array( 'callback', 'permission_callback' ) as $key ) {
			if ( isset( $handler[ $key ] ) && is_array( $handler[ $key ] ) ) {
				$args[ $index ][ $key ] = get_class( $handler[ $key ][0] ) . '::' . $handler[ $key ][1];
			}
		}
	}
	$GLOBALS['sd_routes'][] = array(
		'namespace' => $namespace,
		'route'     => $route,
		'args'      => $args,
		'override'  => $override,
	);
}

require CONTROLLER_FILE;

$controller = new StoreDash_API_Emails();
$controller->register_routes();

echo json_encode( $GLOBALS['sd_routes'] );
PHP;

	/**
	 * Load the real controller in a clean PHP process and record its routes.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function registered_routes(): array {
		$controller_file = dirname( __DIR__, 2 ) . '/inc/api/emails.php';
		$script          = str_replace( 'CONTROLLER_FILE', var_export( $controller_file, true ), self::HARNESS );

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

	public function test_registers_the_emails_route_once_on_the_storedash_namespace(): void {
		$this->assertSame(
			array(
				array(
					'namespace' => 'storedash/v1',
					'route'     => '/emails',
					'args'      => array(
						array(
							'methods'             => 'GET',
							'callback'            => 'StoreDash_API_Emails::get_emails',
							'permission_callback' => 'StoreDash_API_Emails::get_items_permissions_check',
						),
						array(
							'methods'             => 'POST, PUT, PATCH',
							'callback'            => 'StoreDash_API_Emails::update_emails',
							'permission_callback' => 'StoreDash_API_Emails::update_items_permissions_check',
							'args'                => array(
								'emails' => array(
									'required' => true,
									'type'     => 'array',
									'items'    => array(
										'type'       => 'object',
										'properties' => array(
											'id'      => array(
												'type'     => 'string',
												'required' => true,
											),
											'enabled' => array(
												'type'     => 'boolean',
												'required' => true,
											),
										),
									),
								),
							),
						),
					),
					'override'  => false,
				),
			),
			$this->registered_routes()
		);
	}
}
