<?php
/**
 * Gift card balance check by code (storefront "check your gift card" page).
 *
 * Called by a storefront SERVER with the store's consumer key, never by a
 * browser. Wrong codes are rate limited per shopper.
 *
 * @package StoreDash\GiftCard\Controllers
 * @since   1.40.0
 */

namespace StoreDash\GiftCard\Controllers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use StoreDash\Credit\Money;
use StoreDash\GiftCard\Card_Ledger;
use StoreDash\GiftCard\Code;
use StoreDash\GiftCard\Engine\Rate_Limiter;
use StoreDash\GiftCard\Settings;
use StoreDash\GiftCard\Wallet_Link;
use WP_REST_Request;

/**
 * `POST /gift-cards/lookup`.
 *
 * @since 1.40.0
 */
class Gift_Card_Lookup_Controller extends Abstract_Gift_Card_Controller {

	/**
	 * Brute-force guard, shared with checkout.
	 *
	 * @var Rate_Limiter
	 */
	protected $limiter;

	/**
	 * Wallet link source.
	 *
	 * @var Wallet_Link
	 */
	protected $wallet;

	/**
	 * Constructor.
	 *
	 * @param Card_Ledger|null  $ledger  Card store.
	 * @param Rate_Limiter|null $limiter Limiter.
	 * @param Wallet_Link|null  $wallet  Wallet link source.
	 */
	public function __construct( $ledger = null, $limiter = null, $wallet = null ) {
		parent::__construct( $ledger );
		$this->limiter = $limiter ? $limiter : new Rate_Limiter();
		$this->wallet  = $wallet ? $wallet : new Wallet_Link();
	}

	/**
	 * Body `{ code }` → `{ balance, currency, last4, apple_wallet_url }`.
	 *
	 * An empty card answers with balance 0 (that is what the shopper came to
	 * find out). Unknown and disabled cards get the same generic error as at
	 * checkout: never say whether a code exists.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function lookup( WP_REST_Request $request ) {
		if ( ! Settings::is_enabled() ) {
			return $this->error( 'storedash_gift_card_disabled', __( 'Gift cards are not available right now.', 'storedash' ) );
		}

		$keys = $this->limiter->keys_for_ip( $this->shopper_ip() );
		if ( $this->limiter->is_limited( $keys ) ) {
			return $this->error( 'storedash_gift_card_rate_limited', __( 'Too many attempts. Please wait a few minutes and try again.', 'storedash' ), 429 );
		}

		$body = $this->body( $request );
		$code = Code::normalize( $body['code'] ?? '' );
		$card = $this->ledger->find_card_by_code( $code );
		if ( ! $card || Card_Ledger::STATUS_ACTIVE !== $card->status ) {
			$this->limiter->record_failure( $keys );
			if ( ! $card ) {
				Code::check_key_fingerprint();
			}
			return $this->error( 'storedash_gift_card_invalid', __( 'This gift card code is not valid.', 'storedash' ) );
		}

		return rest_ensure_response(
			array(
				'balance'          => Money::to_decimal_string( $card->balance, wc_get_price_decimals() ),
				'currency'         => (string) $card->currency,
				'last4'            => (string) $card->code_last4,
				'apple_wallet_url' => (float) $card->balance > 0 ? $this->wallet->get( $card, $code ) : null,
			)
		);
	}

	/**
	 * The shopper's IP, forwarded by the storefront in X-StoreDash-Client-IP
	 * (same convention as customer-auth and waitlist). Safe to trust: the
	 * caller passed consumer-key auth and it only buckets rate limits.
	 *
	 * @return string Valid IP, the calling server's when the header is missing.
	 */
	protected function shopper_ip(): string {
		$raw = isset( $_SERVER['HTTP_X_STOREDASH_CLIENT_IP'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_STOREDASH_CLIENT_IP'] ) ) : '';
		$ip  = filter_var( $raw, FILTER_VALIDATE_IP );
		if ( $ip ) {
			return $ip;
		}
		return class_exists( '\WC_Geolocation' ) ? (string) \WC_Geolocation::get_ip_address() : '';
	}
}
