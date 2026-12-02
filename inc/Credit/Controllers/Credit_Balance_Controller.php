<?php
/**
 * `GET /credit/balance?email=` (consumer key) and `GET /credit/me`
 * (customer token) — contract B.
 *
 * @package StoreDash\Credit\Controllers
 * @since   1.17.0
 */

namespace StoreDash\Credit\Controllers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use StoreDash\Credit\Engine\Customer_Resolver;
use WP_REST_Request;

/**
 * Balance controller.
 *
 * @since 1.17.0
 */
class Credit_Balance_Controller extends Abstract_Credit_Controller {

	/**
	 * Balance for an arbitrary customer email.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function balance( WP_REST_Request $request ) {
		$key = $this->customer_key_from_email( $request->get_param( 'email' ) );
		if ( is_wp_error( $key ) ) {
			return $key;
		}
		return rest_ensure_response( $this->balance_payload( $key ) );
	}

	/**
	 * Balance for the authenticated customer.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function me( WP_REST_Request $request ) {
		// Customer identity only (token or WP login cookie). A consumer-key
		// identity is the key owner, never the shopper (audit 2026-11-30 MF-6).
		if ( class_exists( '\StoreDash_Auth_Handler' ) && \StoreDash_Auth_Handler::authenticated_here() ) {
			return $this->error( 'storedash_credit_unauthorized', 'Authentication required', 401 );
		}
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return $this->error( 'storedash_credit_unauthorized', 'Authentication required', 401 );
		}
		$key = Customer_Resolver::key_for_user( $user_id );
		if ( '' === $key ) {
			return $this->error( 'storedash_credit_no_email', 'Customer has no email', 400 );
		}
		// The account's own rows only (by user id): guest credit under the same
		// email is not this account's until claimed (audit 2026-12-02 MF-5),
		// and an account email change never strands the balance (MF-8).
		return rest_ensure_response( $this->balance_payload_for_user( $user_id, $key ) );
	}
}
