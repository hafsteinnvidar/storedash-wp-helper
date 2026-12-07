<?php
/**
 * WordPress doubles for the REST argument tests (routes in inc/api/).
 *
 * Loaded from setUp() of tests that run in their own PHP process, so these
 * global functions never leak into the other suites.
 *
 * Seams:
 * - $GLOBALS['sd_test_routes'][ <route> ] = the args register_rest_route() got
 *
 * is_email(), sanitize_email() and esc_url_raw() open exactly like WordPress
 * core (wp-includes/formatting.php): with a string-only PHP function
 * (strlen() / ltrim()) on the raw value and no is_string() guard. That is what
 * turns an array-valued parameter into a PHP error.
 *
 * @package StoreDash\Tests
 */

if ( ! function_exists( 'add_action' ) ) {
	function add_action() {}
}
if ( ! function_exists( 'add_filter' ) ) {
	function add_filter() {}
}
if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( $cap = '' ) {
		return 'manage_woocommerce' === $cap;
	}
}
if ( ! class_exists( 'WP_REST_Server' ) ) {
	class WP_REST_Server { // phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound
		const READABLE  = 'GET';
		const CREATABLE = 'POST';
		const EDITABLE  = 'POST, PUT, PATCH';
		const DELETABLE = 'DELETE';
	}
}
if ( ! function_exists( 'register_rest_route' ) ) {
	function register_rest_route( $route_namespace, $route, $args = array() ) {
		$GLOBALS['sd_test_routes'][ $route ] = $args;
		return true;
	}
}
if ( ! function_exists( 'is_email' ) ) {
	function is_email( $email ) {
		if ( strlen( $email ) < 6 ) {
			return false;
		}
		return false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : false;
	}
}
if ( ! function_exists( 'sanitize_email' ) ) {
	function sanitize_email( $email ) {
		if ( strlen( $email ) < 6 ) {
			return '';
		}
		$email = preg_replace( '/[^a-zA-Z0-9.!#$%&\'*+\/=?^_`{|}~@-]/', '', $email );
		return false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : '';
	}
}
if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( $url ) {
		if ( '' === $url ) {
			return $url;
		}
		$url = str_replace( ' ', '%20', ltrim( $url ) );
		return preg_match( '#^[a-z][a-z0-9+.-]*:#i', $url ) ? $url : 'http://' . $url;
	}
}
