<?php
/**
 * `POST /credit/claim` — redeem a "claim past orders" token for the logged-in
 * customer (headless storefronts; classic stores use Claim_Form).
 *
 * The account is the authenticated user (customer token via
 * StoreDash_Customer_Auth_Bridge, or a WP login), never a request param, so the
 * emailed token only works for the account it was issued to.
 *
 * 200 `{ status: "ok", orders, earned, amount }`; 400 `storedash_credit_claim_invalid|expired|used`
 * (data.claim_status = the same word); 500 `storedash_credit_claim_failed` (some
 * orders are not done yet, the same link works again); 429 when the account is
 * over the rate limit.
 *
 * @package StoreDash\Credit\Controllers
 * @since   1.37.0
 */

namespace StoreDash\Credit\Controllers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use StoreDash\Credit\Engine\Claim_Service;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Claim controller.
 *
 * @since 1.37.0
 */
class Credit_Claim_Controller {

	/**
	 * Claim service.
	 *
	 * @var Claim_Service
	 */
	protected $service;

	/**
	 * Constructor.
	 *
	 * @param Claim_Service|null $service Claim service.
	 */
	public function __construct( $service = null ) {
		$this->service = $service ? $service : new Claim_Service();
	}

	/**
	 * Redeem the token for the current user.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function claim( WP_REST_Request $request ) {
		// Customer identity only (token or WP login), as /credit/me: a
		// consumer-key identity is the key owner, never the shopper (audit
		// 2026-11-30 MF-6).
		if ( $this->authenticated_by_consumer_key() ) {
			return new WP_Error( 'storedash_credit_unauthorized', __( 'Authentication required', 'storedash' ), array( 'status' => 401 ) );
		}

		$result = $this->service->redeem(
			(int) $this->current_user_id(),
			strtolower( trim( (string) $request->get_param( 'token' ) ) ),
			(string) \StoreDash_Helpers::get_client_ip()
		);
		if ( null === $result ) {
			return new WP_Error( 'storedash_rate_limited', __( 'Too many attempts. Please try again shortly.', 'storedash' ), array( 'status' => 429 ) );
		}

		if ( Claim_Service::RESULT_OK !== $result['status'] ) {
			return new WP_Error(
				'storedash_credit_claim_' . $result['status'],
				self::failure_message( $result['status'] ),
				array(
					'status'       => Claim_Service::RESULT_FAILED === $result['status'] ? 500 : 400,
					'claim_status' => $result['status'],
				)
			);
		}

		$response = new WP_REST_Response(
			array(
				'status' => Claim_Service::RESULT_OK,
				'orders' => (int) $result['orders'],
				'earned' => (int) $result['earned'],
				'amount' => (float) $result['amount'],
			),
			200
		);
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * Shopper-facing reason a claim did not run.
	 *
	 * @param string $status invalid|expired|used|failed.
	 * @return string
	 */
	public static function failure_message( string $status ): string {
		switch ( $status ) {
			case Claim_Service::RESULT_EXPIRED:
				return __( 'This claim link has expired.', 'storedash' );
			case Claim_Service::RESULT_USED:
				return __( 'This claim link has already been used.', 'storedash' );
			case Claim_Service::RESULT_FAILED:
				return __( 'Some orders could not be added. Please open the link again.', 'storedash' );
			default:
				return __( 'This claim link is not valid for the account you are logged in to.', 'storedash' );
		}
	}

	/**
	 * Authenticated user id (seam for tests).
	 *
	 * @return int
	 */
	protected function current_user_id(): int {
		return (int) get_current_user_id();
	}

	/**
	 * Whether StoreDash_Auth_Handler (consumer key) set the current user (seam for tests).
	 *
	 * @return bool
	 */
	protected function authenticated_by_consumer_key(): bool {
		return class_exists( '\StoreDash_Auth_Handler' ) && \StoreDash_Auth_Handler::authenticated_here();
	}
}
