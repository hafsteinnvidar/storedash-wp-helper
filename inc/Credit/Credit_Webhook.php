<?php
/**
 * Rewards credit outbound webhook (contract D).
 *
 * Fired after every ledger write so Storedash can mirror the ledger. Signed
 * exactly like the cart webhooks: hex HMAC-SHA256 over the exact JSON bytes
 * with the store's webhook secret, in `X-WooDash-Signature`. Fire-and-forget:
 * a lost delivery is repaired by storedash-sync's reconcile job, which pages
 * GET credit/ledger?since_revision= and upserts through the same mirror path.
 *
 * @package StoreDash\Credit
 * @since   1.17.0
 */

namespace StoreDash\Credit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sends `credit.*` events.
 *
 * @since 1.17.0
 */
class Credit_Webhook {

	/**
	 * Option overriding the default Hookdeck endpoint.
	 */
	const URL_OPTION = 'storedash_credit_webhook_url';

	/**
	 * Default Hookdeck source URL for credit events.
	 */
	const DEFAULT_URL = 'https://webhooks.storedash.io/qruffal2hfp3sy';

	/**
	 * Map of ledger result → webhook action.
	 *
	 * @param string $event Logical event: earned|spent|reversed|expired|granted|adjusted|released.
	 * @return string
	 */
	public static function action_name( string $event ): string {
		return 'credit.' . $event;
	}

	/**
	 * Send a ledger event.
	 *
	 * `rekeyed` = the row moved to the account's new email (customer_key changed,
	 * revision bumped, nothing else). It never means new credit.
	 * `claimed` = an earn row written by a past-orders claim: mirrored like
	 * `earned`, but no per-order "you earned" email.
	 *
	 * @param string $event    Logical event (earned|claimed|spent|reversed|expired|granted|adjusted|released|rekeyed).
	 * @param object $row      Ledger row (DB object).
	 * @param array  $affected Earn rows whose `remaining` changed: [{id, remaining, revision}].
	 * @return bool Whether a request was dispatched.
	 */
	public static function send( string $event, $row, array $affected = array() ): bool {
		if ( ! $row || ! \StoreDash_Helpers::is_store_connected() ) {
			return false;
		}

		$url = \StoreDash_Helpers::resolve_webhook_url( self::URL_OPTION, self::DEFAULT_URL );
		if ( '' === $url ) {
			return false;
		}

		return self::post(
			$url,
			self::ledger_payload(
				$event,
				$row,
				$affected,
				(string) get_option( 'woodash_store_id', '' ),
				get_site_url(),
				current_time( 'mysql', true ),
				wc_get_price_decimals()
			)
		);
	}

	/**
	 * Body of a ledger event.
	 *
	 * Pure — unit tested; the shape is the contract with storedash-sync's
	 * store_credit receiver.
	 *
	 * @param string $event     Logical event, see send().
	 * @param object $row       Ledger row (DB object).
	 * @param array  $affected  Earn rows whose `remaining` changed: [{id, remaining, revision}].
	 * @param string $store_id  Store id.
	 * @param string $store_url Store URL.
	 * @param string $timestamp UTC "Y-m-d H:i:s".
	 * @param int    $decimals  Store price decimals.
	 * @return array
	 */
	public static function ledger_payload( string $event, $row, array $affected, string $store_id, string $store_url, string $timestamp, int $decimals ): array {
		$affected_out = array();
		foreach ( $affected as $item ) {
			if ( ! isset( $item['id'] ) ) {
				continue;
			}
			$entry = array(
				'id'        => (int) $item['id'],
				'remaining' => Money::to_decimal_string( $item['remaining'] ?? 0, $decimals ),
			);
			if ( isset( $item['revision'] ) && '' !== (string) $item['revision'] ) {
				$entry['revision'] = (string) $item['revision']; // Mirror's stale-write guard.
			}
			$affected_out[] = $entry;
		}

		return array(
			'action'    => self::action_name( $event ),
			'store_id'  => $store_id,
			'store_url' => $store_url,
			'timestamp' => $timestamp,
			'row'       => Money::format_row( $row, $store_id, $decimals ),
			'affected'  => $affected_out,
		);
	}

	/**
	 * Body of the `credit.claim_requested` event (non-ledger: no `row`).
	 *
	 * Pure — unit tested; the shape is the cross-repo contract (plan
	 * rewards-credit-accounts-only-claim-2026-12-02).
	 *
	 * `pending_order_count` / `pending_amount` (additive, 2026-12-14): the part
	 * of order_count / estimated_amount still in transit — earned when those
	 * orders reach the earn status, not on the claim. Absent → 0.
	 *
	 * @param array  $claim     { user_id, email, first_name, claim_url, expires_at, order_count, estimated_amount, pending_order_count?, pending_amount?, currency, token_id }.
	 * @param string $store_id  Store id.
	 * @param string $store_url Store URL.
	 * @param string $timestamp UTC "Y-m-d H:i:s".
	 * @return array
	 */
	public static function claim_payload( array $claim, string $store_id, string $store_url, string $timestamp ): array {
		return array(
			'action'    => self::action_name( 'claim_requested' ),
			'store_id'  => $store_id,
			'store_url' => $store_url,
			'timestamp' => $timestamp,
			'claim'     => array(
				'user_id'             => (int) $claim['user_id'],
				'email'               => (string) $claim['email'],
				'first_name'          => (string) $claim['first_name'],
				'claim_url'           => (string) $claim['claim_url'],
				'expires_at'          => (string) $claim['expires_at'],
				'order_count'         => (int) $claim['order_count'],
				'estimated_amount'    => (string) $claim['estimated_amount'],
				'pending_order_count' => (int) ( $claim['pending_order_count'] ?? 0 ),
				'pending_amount'      => (string) ( $claim['pending_amount'] ?? '0' ),
				'currency'            => (string) $claim['currency'],
				'token_id'            => (string) $claim['token_id'],
			),
		);
	}

	/**
	 * Send `credit.claim_requested` (Storedash emails the claim link).
	 *
	 * @param array $claim See claim_payload().
	 * @return bool Whether a request was dispatched.
	 */
	public static function send_claim_requested( array $claim ): bool {
		if ( ! \StoreDash_Helpers::is_store_connected() ) {
			return false;
		}
		$url = \StoreDash_Helpers::resolve_webhook_url( self::URL_OPTION, self::DEFAULT_URL );
		if ( '' === $url ) {
			return false;
		}
		return self::post(
			$url,
			self::claim_payload( $claim, (string) get_option( 'woodash_store_id', '' ), get_site_url(), current_time( 'mysql', true ) )
		);
	}

	/**
	 * Sign and post a payload (fire-and-forget).
	 *
	 * @param string $url     Endpoint.
	 * @param array  $payload Body.
	 * @return bool Whether a request was dispatched.
	 */
	protected static function post( string $url, array $payload ): bool {
		// Sign the EXACT bytes that are sent so the Go receiver's HMAC matches.
		$body    = wp_json_encode( $payload );
		$headers = array( 'Content-Type' => 'application/json' );

		$secret = (string) get_option( 'woodash_webhook_secret', '' );
		if ( '' !== $secret ) {
			$headers['X-WooDash-Signature'] = hash_hmac( 'sha256', $body, $secret );
		}

		$response = wp_remote_post(
			$url,
			array(
				'body'      => $body,
				'headers'   => $headers,
				'timeout'   => 10,
				'blocking'  => false,
				'sslverify' => true,
			)
		);

		if ( is_wp_error( $response ) ) {
			\StoreDash_Helpers::log_message( 'Rewards credit webhook dispatch failed: ' . $response->get_error_message(), 'error', array( 'action' => $payload['action'] ) );
			return false;
		}

		return true;
	}
}
