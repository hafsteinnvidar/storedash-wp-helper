<?php
/**
 * WordPress doubles for the inbound `woodash_webhook` receiver tests.
 *
 * Loaded from setUp() of tests that run in their own PHP process, so these
 * global functions never leak into the other suites.
 *
 * Seams:
 * - $GLOBALS['sd_test_transients'][ <key> ] = array( 'value' => …, 'ttl' => … )
 * - $GLOBALS['sd_test_json']                = the one JSON answer sent, as
 *                                             array( 'success' => bool, 'data' => …, 'status' => int|null )
 * - $GLOBALS['__seo_options']               = options (shared bootstrap store)
 *
 * @package StoreDash\Tests
 */

if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}
if ( ! function_exists( 'add_action' ) ) {
	function add_action() {}
}
if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( $value ) {
		return is_string( $value ) ? stripslashes( $value ) : $value;
	}
}
if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( $value ) {
		return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $value ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags
	}
}
if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( $key ) {
		return isset( $GLOBALS['sd_test_transients'][ $key ] ) ? $GLOBALS['sd_test_transients'][ $key ]['value'] : false;
	}
}
if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( $key, $value, $ttl = 0 ) {
		$GLOBALS['sd_test_transients'][ $key ] = array(
			'value' => $value,
			'ttl'   => $ttl,
		);
		return true;
	}
}
if ( ! function_exists( 'wp_send_json_error' ) ) {
	// WordPress ends the request here; the receiver also returns right after.
	function wp_send_json_error( $data = null, $status = null ) {
		$GLOBALS['sd_test_json'][] = array(
			'success' => false,
			'data'    => $data,
			'status'  => $status,
		);
	}
}
if ( ! function_exists( 'wp_send_json_success' ) ) {
	function wp_send_json_success( $data = null, $status = null ) {
		$GLOBALS['sd_test_json'][] = array(
			'success' => true,
			'data'    => $data,
			'status'  => $status,
		);
	}
}
