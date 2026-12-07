<?php
/**
 * Child-process harness for Rest_Route_Admin_Entry_ScopeTest.
 *
 * Loads the REAL route resolver and customer-token bridge and answers, for a
 * list of requests: which REST route does the resolver report, and does the
 * bridge log the token's user in?
 *
 * argv[1] (JSON): { "wp_admin": bool, "cases": { name: { "uri": string,
 * "rest_route"?: string, "query_var"?: string } } }
 *
 * @package StoreDash\Tests
 */

define( 'ABSPATH', '/' );

$config = json_decode( $argv[1], true );

if ( ! empty( $config['wp_admin'] ) ) {
	// What wp-admin/admin.php, admin-ajax.php and admin-post.php do.
	define( 'WP_ADMIN', true );
}

function add_filter() {}
function add_action() {}
function wp_unslash( $value ) {
	return $value;
}
function sanitize_text_field( $value ) {
	return is_string( $value ) ? trim( $value ) : $value;
}
function rest_get_url_prefix() {
	return 'wp-json';
}
function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component );
}
function __( $text ) {
	return $text;
}
function get_user_by( $field, $id ) {
	$user        = new stdClass();
	$user->ID    = (int) $id;
	$user->roles = array( 'customer' );
	return $user;
}

/** Token store stand-in: one valid token, owned by user 7. */
class StoreDash_Customer_Tokens {
	public static function resolve( $token ) {
		return 'good-token' === $token ? 7 : false;
	}
	public static function user_is_eligible( $user ) {
		return true;
	}
}

$root = dirname( __DIR__, 3 );
require $root . '/inc/core/class-storedash-rest-route.php';
require $root . '/inc/core/class-storedash-customer-auth-bridge.php';

$bridge   = StoreDash_Customer_Auth_Bridge::instance();
$resolved = new ReflectionProperty( StoreDash_Customer_Auth_Bridge::class, 'resolved' );
if ( PHP_VERSION_ID < 80100 ) {
	$resolved->setAccessible( true );
}

$out = array();
foreach ( $config['cases'] as $name => $case ) {
	unset( $GLOBALS['wp'], $_GET['rest_route'] );
	$resolved->setValue( null, null );

	$_SERVER['REQUEST_URI']               = $case['uri'];
	$_SERVER['HTTP_X_STOREDASH_CUSTOMER'] = 'good-token';
	if ( isset( $case['rest_route'] ) ) {
		$_GET['rest_route'] = $case['rest_route'];
	}
	if ( isset( $case['query_var'] ) ) {
		$GLOBALS['wp']             = new stdClass();
		$GLOBALS['wp']->query_vars = array( 'rest_route' => $case['query_var'] );
	}

	$out[ $name ] = array(
		'route'     => StoreDash_REST_Route::current(),
		'logged_in' => $bridge->authenticate_customer( false ),
	);
}

echo json_encode( $out );
