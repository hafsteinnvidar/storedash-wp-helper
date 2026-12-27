<?php
/**
 * `POST /credit/grant` and `POST /credit/adjust` — manual credit (contract B).
 *
 * @package StoreDash\Credit\Controllers
 * @since   1.17.0
 */

namespace StoreDash\Credit\Controllers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use StoreDash\Credit\Credit_Webhook;
use StoreDash\Credit\Ledger;
use StoreDash\Credit\Money;
use WP_REST_Request;

/**
 * Grant / adjust controller.
 *
 * @since 1.17.0
 */
class Credit_Grant_Controller extends Abstract_Credit_Controller {

	/**
	 * The account an email belongs to. Credit belongs to accounts only, so a
	 * merchant grant / adjust for an email with no account is refused.
	 *
	 * @param string $customer_key Customer key.
	 * @return int|\WP_Error User id, or 400 `storedash_credit_no_account`.
	 */
	protected function account_for( string $customer_key ) {
		$user_id = (int) $this->user_id_for( $customer_key );
		if ( $user_id <= 0 ) {
			return $this->error( 'storedash_credit_no_account', 'This customer has no account on the store yet', 400 );
		}
		return $user_id;
	}

	/**
	 * Grant credit (type=manual, amount > 0).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function grant( WP_REST_Request $request ) {
		$data = $this->body( $request );

		$key = $this->customer_key_from_email( $data['email'] ?? '' );
		if ( is_wp_error( $key ) ) {
			return $key;
		}
		$user_id = $this->account_for( $key );
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		// Round to store price decimals like every other credit source, so no
		// unspendable sub-unit residue is ever granted (audit 2026-11-30 CI-2).
		$amount = isset( $data['amount'] ) ? Money::round( (float) $data['amount'], 'nearest', wc_get_price_decimals() ) : 0.0;
		if ( $amount <= 0 ) {
			return $this->error( 'storedash_credit_invalid_amount', 'amount must be greater than zero' );
		}

		$idem = isset( $data['idem_key'] ) ? trim( (string) $data['idem_key'] ) : '';
		if ( '' === $idem ) {
			return $this->error( 'storedash_credit_missing_idem', 'idem_key is required' );
		}

		$expires_at = null;
		if ( ! empty( $data['expires_at'] ) && is_string( $data['expires_at'] ) ) {
			$ts = strtotime( $data['expires_at'] );
			if ( false === $ts ) {
				return $this->error( 'storedash_credit_invalid_expiry', 'expires_at must be an ISO-8601 datetime' );
			}
			$expires_at = gmdate( 'Y-m-d H:i:s', $ts );
		}

		$result = $this->ledger->add_credit(
			array(
				'customer_key' => $key,
				'user_id'      => $user_id,
				'amount'       => $amount,
				'expires_at'   => $expires_at,
				'note'         => isset( $data['note'] ) ? sanitize_text_field( (string) $data['note'] ) : null,
				'idem_key'     => 'grant:' . $idem,
				'type'         => Ledger::TYPE_MANUAL,
			)
		);

		if ( is_wp_error( $result ) ) {
			return $this->error( $result->get_error_code(), $result->get_error_message(), 500 );
		}

		if ( ! empty( $result['created'] ) ) {
			Credit_Webhook::send( 'granted', $result['row'] );
		}

		return rest_ensure_response( array( 'row' => $this->format_row( $result['row'] ) ) );
	}

	/**
	 * Adjust credit down (type=adjust, amount < 0, capped at the balance).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function adjust( WP_REST_Request $request ) {
		$data = $this->body( $request );

		$key = $this->customer_key_from_email( $data['email'] ?? '' );
		if ( is_wp_error( $key ) ) {
			return $key;
		}
		$user_id = $this->account_for( $key );
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}

		$amount = isset( $data['amount'] ) ? (float) $data['amount'] : 0.0;
		if ( $amount >= 0 ) {
			return $this->error( 'storedash_credit_invalid_amount', 'amount must be negative' );
		}
		// Round to store price decimals like grant() (audit 2026-11-30 CI-2).
		$abs_amount = Money::round( abs( $amount ), 'nearest', wc_get_price_decimals() );
		if ( $abs_amount <= 0 ) {
			return $this->error( 'storedash_credit_invalid_amount', 'amount rounds to zero at the store price decimals' );
		}

		$idem = isset( $data['idem_key'] ) ? trim( (string) $data['idem_key'] ) : '';
		if ( '' === $idem ) {
			return $this->error( 'storedash_credit_missing_idem', 'idem_key is required' );
		}

		$note = isset( $data['note'] ) ? sanitize_text_field( (string) $data['note'] ) : '';
		if ( '' === $note ) {
			return $this->error( 'storedash_credit_missing_note', 'note is required' );
		}

		// Replay of an adjust that already ran: return the original row before
		// the balance pre-check, which would 409 once the first run zeroed it
		// (audit 2026-11-30 CI-33). No webhook — it went out the first time.
		$existing = $this->ledger->find_by_idem( 'adjust:' . $idem );
		if ( $existing ) {
			return rest_ensure_response( array( 'row' => $this->format_row( $existing ) ) );
		}

		// Cap at the account's balance (the one the shopper sees and spends) so
		// an adjust can never push a customer negative.
		$balance = $this->ledger->balance_for_user( $user_id );
		$take    = min( $abs_amount, $balance );
		if ( $take <= 0 ) {
			// The same call may have emptied the balance since the check above (CI-22).
			$existing = $this->ledger->find_by_idem( 'adjust:' . $idem );
			if ( $existing ) {
				return rest_ensure_response( array( 'row' => $this->format_row( $existing ) ) );
			}
			return $this->error( 'storedash_credit_insufficient', 'Customer has no rewards credit to adjust', 409 );
		}

		$result = $this->ledger->consume_for_user(
			$user_id,
			$key,
			$take,
			array(
				'idem_key' => 'adjust:' . $idem,
				'type'     => Ledger::TYPE_ADJUST,
				'note'     => $note,
			)
		);

		if ( is_wp_error( $result ) ) {
			$status = 'storedash_credit_insufficient' === $result->get_error_code() ? 409 : 500;
			return $this->error( $result->get_error_code(), $result->get_error_message(), $status );
		}

		if ( ! empty( $result['created'] ) ) {
			Credit_Webhook::send( 'adjusted', $result['row'], $result['affected'] );
		}

		return rest_ensure_response( array( 'row' => $this->format_row( $result['row'] ) ) );
	}
}
