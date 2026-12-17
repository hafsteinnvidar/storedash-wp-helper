<?php
/**
 * "Add to Apple Wallet" link for a gift card code the shopper just typed.
 *
 * Storedash makes the Wallet card and the link to it; this asks for the link,
 * signed like every other call to Storedash (hex HMAC-SHA256 over the exact
 * JSON bytes, `X-WooDash-Signature`). The raw code travels in the body, so
 * never log the payload.
 *
 * @package StoreDash\GiftCard
 * @since   1.40.0
 */

namespace StoreDash\GiftCard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Asks Storedash for a Wallet link.
 *
 * @since 1.40.0
 */
class Wallet_Link {

	/**
	 * Option overriding the default endpoint (empty = no Wallet link).
	 */
	const URL_OPTION = 'storedash_gift_card_wallet_url';

	/**
	 * Default endpoint (woo-dash).
	 */
	const DEFAULT_URL = 'https://app.storedash.io/api/wallet/apple/gift-card';

	/**
	 * Seconds to wait: the shopper is waiting for their balance meanwhile.
	 */
	const TIMEOUT = 4;

	/**
	 * Request body.
	 *
	 * Pure — unit tested.
	 *
	 * @param string $store_id   Storedash store id.
	 * @param int    $card_id    Card id.
	 * @param string $normalized Normalized code.
	 * @param int    $now        Unix time; Storedash refuses old requests.
	 * @return array
	 */
	public static function payload( string $store_id, int $card_id, string $normalized, int $now ): array {
		return array(
			'store_id'   => (int) $store_id,
			'wp_card_id' => $card_id,
			'code'       => Code::format( $normalized ),
			'timestamp'  => $now,
		);
	}

	/**
	 * Link for a card, or null when there is none to show. Never an error: the
	 * balance is the answer, the Wallet button is a bonus.
	 *
	 * @param object $card       Card DB row.
	 * @param string $normalized Normalized code.
	 * @return string|null
	 */
	public function get( $card, string $normalized ) {
		$secret = (string) get_option( 'woodash_webhook_secret', '' );
		$url    = \StoreDash_Helpers::resolve_webhook_url( self::URL_OPTION, self::DEFAULT_URL );
		if ( '' === $secret || '' === $url ) {
			return null;
		}

		$body     = wp_json_encode( self::payload( (string) get_option( 'woodash_store_id', '' ), (int) $card->id, $normalized, time() ) );
		$response = wp_remote_post(
			$url,
			array(
				'body'      => $body,
				'headers'   => array(
					'Content-Type'        => 'application/json',
					'X-WooDash-Signature' => hash_hmac( 'sha256', $body, $secret ),
				),
				'timeout'   => self::TIMEOUT,
				'sslverify' => true,
			)
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			\StoreDash_Helpers::log_message(
				'Gift card Wallet link not available: ' . ( is_wp_error( $response ) ? $response->get_error_message() : 'HTTP ' . (int) wp_remote_retrieve_response_code( $response ) ),
				'warning',
				array( 'card_id' => (int) $card->id )
			);
			return null;
		}

		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$link = is_array( $data ) && is_string( $data['url'] ?? null ) ? $data['url'] : '';
		return preg_match( '#^https?://#', $link ) ? $link : null;
	}
}
