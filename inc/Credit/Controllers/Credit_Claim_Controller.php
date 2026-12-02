<?php
/**
 * `GET /credit/claim?uid=&token=` — public claim link (rewards credit for past
 * guest orders). Always answers with a 302 to the account credit page;
 * `?credit_claim=invalid|expired|used` when the link did not work. 429 when
 * the IP is over the rate limit.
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
 * Claim link controller.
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
	 * Handle the link.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function claim( WP_REST_Request $request ) {
		$url = $this->service->handle_link(
			(int) $request->get_param( 'uid' ),
			strtolower( trim( (string) $request->get_param( 'token' ) ) ),
			(string) \StoreDash_Helpers::get_client_ip()
		);
		if ( null === $url ) {
			return new WP_Error( 'storedash_rate_limited', __( 'Too many attempts. Please try again shortly.', 'storedash' ), array( 'status' => 429 ) );
		}

		$response = new WP_REST_Response( null, 302 );
		$response->header( 'Location', $url );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}
}
