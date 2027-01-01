<?php
/**
 * WordPress / WooCommerce doubles for the account-email tests. Loaded only in
 * tests that run in their own PHP process.
 *
 * @package StoreDash\Tests
 */

// phpcs:disable

class SD_Mail_World {
	public static $filters    = array();
	public static $users      = array();
	public static $meta       = array();
	public static $transients = array();
	/** @var array[] [url, args] per HTTP call. */
	public static $posts = array();
	/** WP_Error, response array, or Throwable to throw. */
	public static $response;
}

class WP_User {
	public $ID         = 0;
	public $user_login = '';
	public $user_email = '';
	public $first_name = '';
	public $roles      = array( 'customer' );
}

class StoreDash_Customer_Tokens {
	public static function user_is_eligible( $user ): bool {
		return $user instanceof WP_User && ! array_diff( $user->roles, array( 'customer', 'subscriber' ) );
	}
}

class StoreDash_Headless_Account_Emails {
	const RESET_PATH   = '/endursetja-lykilord';
	const ACCOUNT_PATH = '/minar-sidur';
}

defined( 'DAY_IN_SECONDS' ) || define( 'DAY_IN_SECONDS', 86400 );

function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
	SD_Mail_World::$filters[ $hook ] = array( $callback, $priority, $args );
}
function apply_filters( $hook, $value ) {
	return $value;
}
function get_transient( $key ) {
	return SD_Mail_World::$transients[ $key ] ?? false;
}
function set_transient( $key, $value, $ttl = 0 ) {
	SD_Mail_World::$transients[ $key ] = $value;
	return true;
}
function get_user_by( $field, $value ) {
	return SD_Mail_World::$users[ $value ] ?? false;
}
function get_user_meta( $id, $key, $single = false ) {
	return SD_Mail_World::$meta[ $key ] ?? '';
}
function untrailingslashit( $value ) {
	return rtrim( $value, '/\\' );
}
function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component );
}
function wp_parse_str( $string, &$result ) {
	parse_str( $string, $result );
}
function network_site_url( $path = '' ) {
	return 'https://wp.shop.test/' . $path;
}
function wc_get_page_permalink( $page ) {
	return 'https://wp.shop.test/my-account/';
}
function wc_get_endpoint_url( $endpoint, $value, $permalink ) {
	return $permalink . $endpoint . '/';
}
function add_query_arg( array $args, $url ) {
	$pairs = array();
	foreach ( $args as $key => $value ) {
		$pairs[] = $key . '=' . $value;
	}
	return $url . '?' . implode( '&', $pairs );
}
function wp_remote_post( $url, $args ) {
	SD_Mail_World::$posts[] = array( $url, $args );
	if ( SD_Mail_World::$response instanceof Throwable ) {
		throw SD_Mail_World::$response;
	}
	return SD_Mail_World::$response;
}
function wp_remote_retrieve_response_code( $response ) {
	return $response['code'];
}
function wp_remote_retrieve_body( $response ) {
	return $response['body'];
}
