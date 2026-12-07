<?php
/**
 * Base class for the wp-admin Storedash page suites.
 *
 * Loads the real admin classes over tests/Admin/fixtures/admin-stubs.php.
 * That fixture defines global WordPress doubles (a working hook system, the
 * REST server bootstrap, HTTP, kses, AJAX) which must not leak into the other
 * suites, so EVERY concrete class extending this one must carry:
 *
 *     @runTestsInSeparateProcesses
 *     @preserveGlobalState disabled
 *
 * @package StoreDash\Tests\Admin
 */

use PHPUnit\Framework\TestCase;

abstract class Admin_Test_Case extends TestCase {

	/** @var Admin_Test_Wpdb */
	protected $wpdb;

	protected function setUp(): void {
		$GLOBALS['__admin'] = array(
			'hooks'         => array(),
			'fired'         => array(),
			'filters'       => array(),
			'nonce_ok'      => true,
			'caps'          => array( 'manage_woocommerce' ),
			'http_posts'    => array(),
			'http_gets'     => array(),
			'http_response' => array( 'response' => array( 'code' => 200 ) ),
			'enqueued'      => array(),
			'localized'     => array(),
			'cart_table'    => 'wp_storedash_carts',
		);
		$GLOBALS['__seo_options']  = array();
		$GLOBALS['wp_rest_server'] = null;
		unset( $GLOBALS['__test_ssl_verify'] );

		require_once __DIR__ . '/fixtures/admin-stubs.php';
		require_once self::plugin_path( 'inc/admin/class-admin-components.php' );
		require_once self::plugin_path( 'inc/admin/class-admin-assets.php' );
		require_once self::plugin_path( 'inc/admin/class-storedash-admin.php' );

		$this->wpdb      = new Admin_Test_Wpdb();
		$GLOBALS['wpdb'] = $this->wpdb;
	}

	protected static function plugin_path( string $relative ): string {
		return dirname( __DIR__, 2 ) . '/' . $relative;
	}

	/**
	 * The admin page controller. Its constructor only registers hooks.
	 */
	protected function admin(): StoreDash_Admin {
		return new StoreDash_Admin();
	}

	/**
	 * Call a private method of the admin page controller.
	 *
	 * @param StoreDash_Admin $admin  Controller.
	 * @param string          $method Method name.
	 * @param mixed           ...$args Arguments.
	 * @return mixed
	 */
	protected function call_private( StoreDash_Admin $admin, string $method, ...$args ) {
		$reflection = new ReflectionMethod( StoreDash_Admin::class, $method );
		if ( PHP_VERSION_ID < 80100 ) {
			$reflection->setAccessible( true );
		}
		return $reflection->invokeArgs( $admin, $args );
	}

	/**
	 * Run an AJAX handler and return what it sent: the wp_send_json_*()
	 * doubles throw instead of printing JSON and dying.
	 *
	 * @param StoreDash_Admin $admin  Controller.
	 * @param string          $method Public handler method.
	 * @return array{success: bool, data: mixed}
	 */
	protected function run_ajax( StoreDash_Admin $admin, string $method ): array {
		try {
			$admin->$method();
		} catch ( Admin_Test_Json_Response $response ) {
			return array(
				'success' => $response->success,
				'data'    => $response->data,
			);
		}
		$this->fail( "$method() returned without sending a JSON response" );
	}

	/**
	 * Names of the admin-ajax actions the controller registered, without the
	 * `wp_ajax_` prefix.
	 *
	 * @return string[]
	 */
	protected function registered_ajax_actions(): array {
		$actions = array();
		foreach ( array_keys( $GLOBALS['__admin']['hooks'] ) as $hook ) {
			if ( 0 === strpos( $hook, 'wp_ajax_' ) ) {
				$actions[] = substr( $hook, strlen( 'wp_ajax_' ) );
			}
		}
		sort( $actions );
		return $actions;
	}
}
