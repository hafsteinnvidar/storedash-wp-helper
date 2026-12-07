<?php
/**
 * Headless checkout `parse_request` fallback: route matching on the raw
 * request URI, and no fatal on URIs WordPress cannot split into a path.
 *
 * The fallback runs on every front-end request (it is not gated on headless
 * mode) and the module declares strict_types. For a REQUEST_URI that starts
 * with `//`, wp_parse_url() returns null (no path, e.g. `//shop`) or false
 * (unparseable, e.g. `//?utm_source=x`); trimming that used to throw an
 * uncaught TypeError and turn the page into a 500.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

// Every stub is guarded: other suites may have defined them first when the
// whole suite runs.
if ( ! function_exists( 'add_action' ) ) {
	function add_action() {}
}
if ( ! function_exists( 'add_filter' ) ) {
	function add_filter() {}
}
if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( $value ) {
		return is_string( $value ) ? stripslashes( $value ) : $value;
	}
}
if ( ! function_exists( 'wp_parse_url' ) ) {
	/**
	 * Mirrors core's wp_parse_url(): scheme-relative (`//…`) and root-relative
	 * (`/…`) inputs get a placeholder prefix before parse_url(); a parse
	 * failure returns false and a missing component returns null.
	 */
	function wp_parse_url( $url, $component = -1 ) {
		$to_unset = array();
		$url      = (string) $url;

		if ( 0 === strpos( $url, '//' ) ) {
			$to_unset[] = 'scheme';
			$url        = 'placeholder:' . $url;
		} elseif ( 0 === strpos( $url, '/' ) ) {
			$to_unset[] = 'scheme';
			$to_unset[] = 'host';
			$url        = 'placeholder://placeholder' . $url;
		}

		$parts = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		if ( false === $parts ) {
			return false;
		}
		foreach ( $to_unset as $key ) {
			unset( $parts[ $key ] );
		}
		if ( -1 === $component ) {
			return $parts;
		}

		$keys = array(
			PHP_URL_SCHEME   => 'scheme',
			PHP_URL_HOST     => 'host',
			PHP_URL_PORT     => 'port',
			PHP_URL_USER     => 'user',
			PHP_URL_PASS     => 'pass',
			PHP_URL_PATH     => 'path',
			PHP_URL_QUERY    => 'query',
			PHP_URL_FRAGMENT => 'fragment',
		);
		return isset( $keys[ $component ], $parts[ $keys[ $component ] ] ) ? $parts[ $keys[ $component ] ] : null;
	}
}

require_once __DIR__ . '/../../inc/modules/headless-checkout.php';

/**
 * @covers StoreDash_Headless_Checkout::parse_request_fallback
 */
class Headless_Checkout_Parse_Request_FallbackTest extends TestCase {

	/**
	 * @var string|null
	 */
	private $original_request_uri;

	protected function setUp(): void {
		$this->original_request_uri = isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : null;
	}

	protected function tearDown(): void {
		if ( null === $this->original_request_uri ) {
			unset( $_SERVER['REQUEST_URI'] );
		} else {
			$_SERVER['REQUEST_URI'] = $this->original_request_uri;
		}
	}

	/**
	 * Runs the fallback for a request URI and returns the query vars it set.
	 *
	 * @param string|null $uri REQUEST_URI, or null for "not set".
	 * @return array
	 */
	private function query_vars_for( $uri ): array {
		if ( null === $uri ) {
			unset( $_SERVER['REQUEST_URI'] );
		} else {
			$_SERVER['REQUEST_URI'] = $uri;
		}
		$wp             = new stdClass();
		$wp->query_vars = array();

		StoreDash_Headless_Checkout::instance()->parse_request_fallback( $wp );

		return $wp->query_vars;
	}

	/**
	 * @return array<string, array{0:string}>
	 */
	public function unparseable_uris(): array {
		return array(
			'bare //'                    => array( '//' ),
			'// with query'              => array( '//?utm_source=x' ),
			'// + one segment (no path)' => array( '//shop' ),
			'// + file and query'        => array( '//xmlrpc.php?rsd' ),
			'triple slash'               => array( '///x' ),
		);
	}

	/**
	 * @dataProvider unparseable_uris
	 */
	public function test_uri_without_a_parseable_path_falls_through_without_fatal( string $uri ): void {
		// No route matched: the request is left for WordPress untouched.
		$this->assertSame( array(), $this->query_vars_for( $uri ) );
	}

	/**
	 * @return array<string, array{0:string, 1:array}>
	 */
	public function routed_uris(): array {
		$enter = array( 'storedash_checkout_enter' => '1' );
		$go    = array( 'storedash_checkout_go' => '1' );

		return array(
			'enter'                     => array( '/storedash-checkout/enter', $enter ),
			'enter, trailing slash'     => array( '/storedash-checkout/enter/', $enter ),
			'enter, signed query'       => array( '/storedash-checkout/enter?ct=a.b.c&sid=s1&ts=1700000000&sig=abc', $enter ),
			'go'                        => array( '/storedash-checkout/go', $go ),
			'go, trailing slash'        => array( '/storedash-checkout/go/', $go ),
			'go, query'                 => array( '/storedash-checkout/go?x=1', $go ),
			'double slash before route' => array( '//storedash-checkout/enter', array() ),
			'sub-directory install'     => array( '/shop/storedash-checkout/enter', array() ),
			'other page'                => array( '/shop/', array() ),
			'home with query'           => array( '/?utm_source=x', array() ),
			'home'                      => array( '/', array() ),
			'empty'                     => array( '', array() ),
		);
	}

	/**
	 * Pins today's routing so the type guard cannot change it.
	 *
	 * @dataProvider routed_uris
	 */
	public function test_parseable_uris_route_exactly_as_before( string $uri, array $expected ): void {
		$this->assertSame( $expected, $this->query_vars_for( $uri ) );
	}

	public function test_missing_request_uri_matches_nothing(): void {
		$this->assertSame( array(), $this->query_vars_for( null ) );
	}
}
