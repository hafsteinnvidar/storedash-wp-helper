<?php
/**
 * Child-process harness for Client_Ip_ResolutionTest.
 *
 * tests/bootstrap.php replaces StoreDash_Helpers with a stub whose
 * get_client_ip() always answers 127.0.0.1, so the real resolver can only be
 * loaded in a fresh process.
 *
 * argv[1] (JSON): { "filters"?: { hook: value }, "cases": { name: { $_SERVER key: value } } }
 *
 * @package StoreDash\Tests
 */

define( 'ABSPATH', '/' );

$config             = json_decode( $argv[1], true );
$GLOBALS['filters'] = isset( $config['filters'] ) ? $config['filters'] : array();

function sanitize_text_field( $value ) {
	return is_string( $value ) ? trim( $value ) : $value;
}
function wp_unslash( $value ) {
	return $value;
}
function apply_filters( $hook, $value ) {
	return array_key_exists( $hook, $GLOBALS['filters'] ) ? $GLOBALS['filters'][ $hook ] : $value;
}

require dirname( __DIR__, 3 ) . '/inc/core/class-storedash-helpers.php';

$headers = array( 'REMOTE_ADDR', 'HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP' );

$out = array();
foreach ( $config['cases'] as $name => $server ) {
	foreach ( $headers as $key ) {
		unset( $_SERVER[ $key ] );
	}
	foreach ( $server as $key => $value ) {
		$_SERVER[ $key ] = $value;
	}
	$out[ $name ] = StoreDash_Helpers::get_client_ip();
}

echo json_encode( $out );
