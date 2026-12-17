<?php
/**
 * HTTP stubs for Wallet_Link, in ITS namespace: a global wp_remote_post() here
 * would stand in for the ones other suites define and break them.
 *
 * @package StoreDash\Tests\GiftCard
 */

namespace StoreDash\GiftCard;

function wp_remote_post( $url, $args = array() ) {
	$GLOBALS['__gc_wallet_post'] = array( $url, $args );
	return $GLOBALS['__gc_wallet_response'];
}

function wp_remote_retrieve_response_code( $response ) {
	return $response['response']['code'] ?? '';
}

function wp_remote_retrieve_body( $response ) {
	return $response['body'] ?? '';
}
