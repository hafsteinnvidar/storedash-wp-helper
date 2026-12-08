<?php
/**
 * Diagnostics → "REST API Endpoints Health".
 *
 * Pins:
 * - The list only names routes the plugin really registers, with the right
 *   HTTP method and public/authenticated flag. It is checked against the
 *   register_rest_route() calls in inc/ (Registered_Route_Scanner), so a
 *   healthy store never shows a "Not Found" row or a failed health check for
 *   a route that does not exist.
 * - Looking a route up initialises the REST API the way WordPress does: the
 *   `rest_api_init` action fires once, with the REST server as its argument.
 *   It used to be fired by hand first, with no argument — every plugin's REST
 *   callback then ran twice, once receiving '' instead of the server.
 *
 * @package StoreDash\Tests\Admin
 */

require_once __DIR__ . '/Admin_Test_Case.php';
require_once __DIR__ . '/Registered_Route_Scanner.php';

/**
 * @covers StoreDash_Admin
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class Admin_Endpoint_HealthTest extends Admin_Test_Case {

	/**
	 * Routes the plugin's code registers: route => [ methods, public, files ].
	 */
	private function routes_in_source(): array {
		$scan = Registered_Route_Scanner::scan( self::plugin_path( 'inc' ) );
		$this->assertGreaterThan( 40, count( $scan['routes'] ), 'the scanner should find the plugin\'s REST routes' );
		return $scan['routes'];
	}

	/**
	 * Make the REST API register every route the plugin's code registers, as
	 * on a healthy store, plus a callback from "another plugin" that records
	 * what `rest_api_init` handed it.
	 *
	 * @return ArrayObject Arguments the third-party callback received, one per run.
	 */
	private function boot_rest_api_like_a_healthy_store(): ArrayObject {
		$routes   = array_keys( $this->routes_in_source() );
		$received = new ArrayObject();

		add_action(
			'rest_api_init',
			static function ( $server ) use ( $routes, $received ) {
				$received[] = $server;
				foreach ( $routes as $route ) {
					register_rest_route( 'storedash/v1', substr( $route, strlen( '/storedash/v1' ) ), array() );
				}
			}
		);

		return $received;
	}

	public function test_every_listed_endpoint_is_a_route_the_plugin_registers(): void {
		$registered = $this->routes_in_source();
		$endpoints  = $this->call_private( $this->admin(), 'get_storedash_endpoints' );

		$this->assertNotEmpty( $endpoints );

		$not_registered = array();
		foreach ( $endpoints as $endpoint ) {
			if ( ! isset( $registered[ $endpoint['route'] ] ) ) {
				$not_registered[] = $endpoint['method'] . ' ' . $endpoint['route'];
			}
		}

		$this->assertSame( array(), $not_registered, 'the health list names routes that no register_rest_route() call creates' );
	}

	public function test_listed_method_and_auth_flag_match_the_registration(): void {
		$registered = $this->routes_in_source();

		foreach ( $this->call_private( $this->admin(), 'get_storedash_endpoints' ) as $endpoint ) {
			if ( ! isset( $registered[ $endpoint['route'] ] ) ) {
				continue; // Reported by the test above.
			}
			$route = $registered[ $endpoint['route'] ];

			$this->assertContains( $endpoint['method'], $route['methods'], $endpoint['route'] . ' is not registered for ' . $endpoint['method'] );
			$this->assertSame( ! $route['public'], $endpoint['auth_required'], $endpoint['route'] . ': auth flag does not match its permission callback' );
		}
	}

	public function test_listed_routes_are_unique(): void {
		$routes = array_column( $this->call_private( $this->admin(), 'get_storedash_endpoints' ), 'route' );

		$this->assertSame( $routes, array_values( array_unique( $routes ) ) );
	}

	public function test_health_check_reports_no_issues_on_a_healthy_store(): void {
		$this->boot_rest_api_like_a_healthy_store();

		$result = $this->run_ajax( $this->admin(), 'ajax_check_endpoints' );

		$this->assertTrue( $result['success'] );
		$summary = $result['data']['summary'];
		$this->assertSame( 0, $summary['unhealthy'], 'every listed endpoint should be healthy: ' . wp_json_encode( $result['data']['results'] ) );
		$this->assertSame( $summary['total'], $summary['healthy'] );
		$this->assertGreaterThan( 0, $summary['total'] );
		$this->assertStringNotContainsString( 'Not Found', $result['data']['html'] );
		$this->assertStringNotContainsString( 'Route not registered', $result['data']['html'] );
	}

	public function test_health_check_is_the_same_with_woocommerce_subscriptions_active(): void {
		// The list used to carry a /subscriptions row that was only hidden
		// while WooCommerce Subscriptions was absent.
		// An anonymous class, not stdClass: PHP < 8.3 refuses to alias an internal class.
		if ( ! class_exists( 'WC_Subscriptions', false ) ) {
			class_alias( get_class( new class() {} ), 'WC_Subscriptions' );
		}
		$this->boot_rest_api_like_a_healthy_store();

		$result = $this->run_ajax( $this->admin(), 'ajax_check_endpoints' );

		$this->assertSame( 0, $result['data']['summary']['unhealthy'] );
	}

	public function test_only_the_public_ping_endpoint_is_actually_requested(): void {
		$this->boot_rest_api_like_a_healthy_store();

		$this->run_ajax( $this->admin(), 'ajax_check_endpoints' );

		$this->assertSame(
			array( 'https://shop.test/wp-json/storedash/v1/ping' ),
			array_column( $GLOBALS['__admin']['http_gets'], 'url' )
		);
		$this->assertSame( array(), $GLOBALS['__admin']['http_posts'], 'the health check must never POST' );
	}

	public function test_health_check_flags_a_listed_route_that_is_missing(): void {
		// Nothing registered at all: every row must be reported, none requested.
		$result = $this->run_ajax( $this->admin(), 'ajax_check_endpoints' );

		$summary = $result['data']['summary'];
		$this->assertSame( 0, $summary['healthy'] );
		$this->assertSame( $summary['total'], $summary['unhealthy'] );
		$this->assertSame( array(), $GLOBALS['__admin']['http_gets'] );
	}

	public function test_route_lookup_fires_rest_api_init_once_with_the_rest_server(): void {
		$received = $this->boot_rest_api_like_a_healthy_store();
		$admin    = $this->admin();

		$this->assertTrue( $this->call_private( $admin, 'is_route_registered', '/storedash/v1/ping' ) );
		$this->assertFalse( $this->call_private( $admin, 'is_route_registered', '/storedash/v1/does-not-exist' ) );

		$this->assertCount( 1, $received, 'a rest_api_init callback must run once per request' );
		$this->assertInstanceOf( Admin_Test_REST_Server::class, $received[0], 'rest_api_init callbacks must receive the REST server' );
		$this->assertSame( 1, did_action( 'rest_api_init' ) );
	}

	public function test_route_lookup_does_not_fire_rest_api_init_again_once_initialised(): void {
		$received = $this->boot_rest_api_like_a_healthy_store();
		rest_get_server(); // A REST request: WordPress already initialised the API.
		$this->assertCount( 1, $received );

		$this->assertTrue( $this->call_private( $this->admin(), 'is_route_registered', '/storedash/v1/status' ) );

		$this->assertCount( 1, $received );
		$this->assertSame( 1, did_action( 'rest_api_init' ) );
	}

	public function test_rendering_the_table_initialises_the_rest_api_once(): void {
		$received = $this->boot_rest_api_like_a_healthy_store();

		ob_start();
		$this->call_private( $this->admin(), 'render_endpoints_table' );
		$html = ob_get_clean();

		$this->assertCount( 1, $received );
		$this->assertStringContainsString( 'Registered', $html );
		$this->assertStringNotContainsString( 'Not Found', $html );
	}
}
