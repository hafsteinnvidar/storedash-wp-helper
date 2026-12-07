<?php
/**
 * Posturinn auto-shipment suppression only registers passes that can still run.
 *
 * The suppression file is `require_once`d from the helper's bootstrap, which
 * runs on `plugins_loaded` priority 20. WooCommerce fires `woocommerce_loaded`
 * from its own `plugins_loaded` priority -1 callback, i.e. BEFORE this file is
 * loaded, so a callback added to `woocommerce_loaded` here can never run. The
 * two passes that do the work are `plugins_loaded` 999 and `init` 1 — this test
 * pins those and fails if a registration on an already-fired action comes back.
 *
 * Runs in a child PHP process: the hooks are registered by the constructor at
 * file load, and inside the suite `add_action()` is a stub owned by whichever
 * test file loaded first.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

/**
 * @covers StoreDash_Disable_Posturinn_Auto
 */
class Posturinn_Disable_Auto_HooksTest extends TestCase {

	/**
	 * Harness run in the child process. Records every hook the class registers.
	 */
	const HARNESS = <<<'PHP'
<?php
define( 'ABSPATH', '/' );

$GLOBALS['sd_hooks'] = array();

function add_action( $hook, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['sd_hooks'][] = array(
		'hook'     => $hook,
		'method'   => is_array( $callback ) ? $callback[1] : $callback,
		'priority' => $priority,
	);
}
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
	add_action( $hook, $callback, $priority, $args );
}

// Self-instantiates at file scope, so the constructor's hooks are recorded.
require CLASS_FILE;

echo json_encode(
	array(
		'hooks'    => $GLOBALS['sd_hooks'],
		'constant' => defined( 'WOODASH_DISABLE_POSTURINN_AUTO' ) && WOODASH_DISABLE_POSTURINN_AUTO,
	)
);
PHP;

	/**
	 * Load the real class in a clean PHP process and record what it registers.
	 *
	 * @return array{hooks: array<int, array<string, mixed>>, constant: bool}
	 */
	private function load_in_child_process(): array {
		$class_file = dirname( __DIR__, 2 ) . '/inc/integrations/posturinn/class-posturinn-disable-auto.php';
		$script     = str_replace( 'CLASS_FILE', var_export( $class_file, true ), self::HARNESS );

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

	public function test_registers_no_pass_on_the_already_fired_woocommerce_loaded_action(): void {
		$result = $this->load_in_child_process();

		$this->assertNotContains(
			'woocommerce_loaded',
			array_column( $result['hooks'], 'hook' ),
			'woocommerce_loaded fires on plugins_loaded -1, before the helper loads this file on plugins_loaded 20 — a callback added to it never runs'
		);
	}

	public function test_keeps_the_two_suppression_passes_that_do_run(): void {
		$result = $this->load_in_child_process();

		$this->assertSame(
			array(
				array(
					'hook'     => 'init',
					'method'   => 'disable_automatic_shipments',
					'priority' => 1,
				),
				array(
					'hook'     => 'plugins_loaded',
					'method'   => 'disable_automatic_shipments',
					'priority' => 999,
				),
			),
			$result['hooks']
		);
		$this->assertTrue( $result['constant'], 'WOODASH_DISABLE_POSTURINN_AUTO must stay defined' );
	}
}
