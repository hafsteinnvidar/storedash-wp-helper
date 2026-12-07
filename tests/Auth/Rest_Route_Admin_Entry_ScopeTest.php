<?php
/**
 * A customer token must not log anyone in on wp-admin entry scripts.
 *
 * Hole this pins (helper audit 2026-12-07, CI-48): StoreDash_REST_Route::current()
 * reported a Store API route for requests WordPress never sends to the REST
 * API — `/wp-admin/admin-ajax.php?rest_route=/wc/store/v1/cart` and
 * `/wp-admin/admin-post.php/wp-json/wc/store/v1/cart`. The customer-token
 * bridge is deliberately not gated on REST_REQUEST, and its second lock
 * (`rest_pre_dispatch`) never runs there, so a (stolen) customer token ran
 * every `wp_ajax_*` / `admin_post_*` handler as that customer.
 *
 * WordPress itself never serves the REST API from a wp-admin entry script:
 * admin-ajax.php and admin-post.php never call wp(), and rest_api_loaded()
 * returns early when WP_ADMIN is defined. The resolver now says the same.
 *
 * The second half is the safety net for the change: every request shape a
 * real client uses (pretty permalinks, `?rest_route=`, PATHINFO permalinks,
 * sub-directory installs, the resolved query var) must resolve exactly as it
 * did before, and still log the token's user in on the Store API.
 *
 * Not covered here, and still open: a `/wp-json/` segment in the middle of a
 * front-end page path (e.g. `/my-account/edit-account/wp-json/wc/store/v1`).
 *
 * Runs in a child PHP process because WP_ADMIN is a constant and the bridge
 * keeps static state.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/Core/fixtures/child-php-runner.php';

/**
 * @covers StoreDash_REST_Route::current
 * @covers StoreDash_Customer_Auth_Bridge::authenticate_customer
 */
class Rest_Route_Admin_Entry_ScopeTest extends TestCase {

	use SD_Runs_Child_Php;

	const HARNESS = __DIR__ . '/fixtures/rest-route-entry-harness.php';

	/** Request shapes real clients send to the front controller. */
	private function real_rest_requests(): array {
		return array(
			'pretty permalinks'              => array( 'uri' => '/wp-json/wc/store/v1/cart' ),
			'pretty permalinks, query'       => array( 'uri' => '/wp-json/wc/store/v1/cart/add-item?id=5&quantity=1' ),
			'sub-directory install'          => array( 'uri' => '/shop/wp-json/wc/store/v1/checkout' ),
			'plain permalinks'               => array(
				'uri'        => '/?rest_route=/wc/store/v1/cart',
				'rest_route' => '/wc/store/v1/cart',
			),
			'plain permalinks, index.php'    => array(
				'uri'        => '/index.php?rest_route=/wc/store/v1/cart',
				'rest_route' => '/wc/store/v1/cart',
			),
			'plain permalinks, sub-directory' => array(
				'uri'        => '/shop/?rest_route=/wc/store/v1/cart',
				'rest_route' => '/wc/store/v1/cart',
			),
			'pathinfo permalinks'            => array( 'uri' => '/index.php/wp-json/wc/store/v1/cart' ),
			'resolved query var'             => array(
				'uri'       => '/wp-json/wc/store/v1/cart',
				'query_var' => '/wc/store/v1/cart',
			),
			'credit balance route'           => array( 'uri' => '/wp-json/storedash/v1/credit/me' ),
		);
	}

	public function test_front_controller_rest_requests_resolve_and_log_in_exactly_as_before(): void {
		$result = $this->run_child_php(
			self::HARNESS,
			array(
				'wp_admin' => false,
				'cases'    => $this->real_rest_requests(),
			)
		);

		$expected_routes = array(
			'pretty permalinks'               => '/wc/store/v1/cart',
			'pretty permalinks, query'        => '/wc/store/v1/cart/add-item',
			'sub-directory install'           => '/wc/store/v1/checkout',
			'plain permalinks'                => '/wc/store/v1/cart',
			'plain permalinks, index.php'     => '/wc/store/v1/cart',
			'plain permalinks, sub-directory' => '/wc/store/v1/cart',
			'pathinfo permalinks'             => '/wc/store/v1/cart',
			'resolved query var'              => '/wc/store/v1/cart',
			'credit balance route'            => '/storedash/v1/credit/me',
		);

		foreach ( $expected_routes as $name => $route ) {
			$this->assertSame( $route, $result[ $name ]['route'], "$name: resolved route" );
			$this->assertSame( 7, $result[ $name ]['logged_in'], "$name: the token's user must still be logged in" );
		}
	}

	public function test_consumer_key_routes_resolve_exactly_as_before_on_the_front_controller(): void {
		$result = $this->run_child_php(
			self::HARNESS,
			array(
				'wp_admin' => false,
				'cases'    => array(
					'pretty'    => array( 'uri' => '/wp-json/storedash/v1/status?per_page=5' ),
					'plain'     => array(
						'uri'        => '/index.php?rest_route=/storedash/v1/status',
						'rest_route' => '/storedash/v1/status',
					),
					'query var' => array(
						'uri'       => '/wp-json/storedash/v1/orders/notes/bulk',
						'query_var' => '/storedash/v1/orders/notes/bulk',
					),
				),
			)
		);

		$this->assertSame( '/storedash/v1/status', $result['pretty']['route'] );
		$this->assertSame( '/storedash/v1/status', $result['plain']['route'] );
		$this->assertSame( '/storedash/v1/orders/notes/bulk', $result['query var']['route'] );

		// A customer token never reaches a consumer-key route.
		$this->assertFalse( $result['pretty']['logged_in'] );
		$this->assertFalse( $result['plain']['logged_in'] );
		$this->assertFalse( $result['query var']['logged_in'] );
	}

	public function test_wp_admin_entry_scripts_are_never_a_rest_request(): void {
		$result = $this->run_child_php(
			self::HARNESS,
			array(
				'wp_admin' => true,
				'cases'    => array(
					'admin-ajax, rest_route'     => array(
						'uri'        => '/wp-admin/admin-ajax.php?action=anything&rest_route=/wc/store/v1/cart',
						'rest_route' => '/wc/store/v1/cart',
					),
					'admin-post, rest_route'     => array(
						'uri'        => '/wp-admin/admin-post.php?rest_route=/wc/store/v1/cart',
						'rest_route' => '/wc/store/v1/cart',
					),
					'admin-ajax, pathinfo'       => array( 'uri' => '/wp-admin/admin-ajax.php/wp-json/wc/store/v1/cart' ),
					'admin screen, query var'    => array(
						'uri'       => '/wp-admin/edit.php?rest_route=/wc/store/v1/cart',
						'query_var' => '/wc/store/v1/cart',
					),
					'admin-ajax, credit balance' => array(
						'uri'        => '/wp-admin/admin-ajax.php?rest_route=/storedash/v1/credit/me',
						'rest_route' => '/storedash/v1/credit/me',
					),
				),
			)
		);

		foreach ( $result as $name => $outcome ) {
			$this->assertSame( '', $outcome['route'], "$name: must not look like a REST request" );
			$this->assertFalse( $outcome['logged_in'], "$name: the token must not log anyone in" );
		}
	}
}
