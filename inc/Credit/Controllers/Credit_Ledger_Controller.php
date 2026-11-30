<?php
/**
 * `GET /credit/ledger?since=&page=&per_page=` — reconciliation feed (contract B).
 * `GET /credit/ledger?since_revision=&after_id=&per_page=` — rows inserted OR
 * changed since a revision, ordered by (revision, id); what storedash-sync's
 * credit reconcile job pages. The response echoes `since_revision` so a caller
 * can tell this helper apart from an older one that ignores the param.
 *
 * @package StoreDash\Credit\Controllers
 * @since   1.17.0
 */

namespace StoreDash\Credit\Controllers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_REST_Request;

/**
 * Ledger feed controller.
 *
 * @since 1.17.0
 */
class Credit_Ledger_Controller extends Abstract_Credit_Controller {

	/**
	 * Paged rows created since a moment.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function feed( WP_REST_Request $request ) {
		$since_revision = $request->get_param( 'since_revision' );
		if ( null !== $since_revision && '' !== (string) $since_revision ) {
			return $this->feed_by_revision( $request, trim( (string) $since_revision ) );
		}

		$since = (string) $request->get_param( 'since' );
		if ( '' !== $since ) {
			$ts = strtotime( $since );
			if ( false === $ts ) {
				return $this->error( 'storedash_credit_invalid_since', 'since must be an ISO-8601 datetime' );
			}
			$since = gmdate( 'Y-m-d H:i:s', $ts );
		}

		$page     = max( 1, (int) $request->get_param( 'page' ) );
		$per_page = (int) $request->get_param( 'per_page' );
		$per_page = $per_page > 0 ? min( 500, $per_page ) : 200;

		$feed = $this->ledger->feed( $since, $page, $per_page );

		return rest_ensure_response(
			array(
				'rows'     => array_map( array( $this, 'format_row' ), $feed['rows'] ),
				'total'    => (int) $feed['total'],
				'page'     => $page,
				'per_page' => $per_page,
			)
		);
	}

	/**
	 * Paged rows at/after a revision (keyset via after_id).
	 *
	 * @param WP_REST_Request $request        Request.
	 * @param string          $since_revision Raw since_revision.
	 * @return \WP_REST_Response|\WP_Error
	 */
	protected function feed_by_revision( WP_REST_Request $request, string $since_revision ) {
		if ( ! preg_match( '/^[0-9]{1,19}$/', $since_revision ) ) {
			return $this->error( 'storedash_credit_invalid_since_revision', 'since_revision must be a non-negative integer' );
		}
		$since_revision = ltrim( $since_revision, '0' );
		$since_revision = '' === $since_revision ? '0' : $since_revision;

		$after_id = max( 0, (int) $request->get_param( 'after_id' ) );
		$page     = max( 1, (int) $request->get_param( 'page' ) );
		$per_page = (int) $request->get_param( 'per_page' );
		$per_page = $per_page > 0 ? min( 500, $per_page ) : 200;

		$feed = $this->ledger->feed_since_revision( $since_revision, $after_id, $page, $per_page );

		return rest_ensure_response(
			array(
				'rows'           => array_map( array( $this, 'format_row' ), $feed['rows'] ),
				'total'          => (int) $feed['total'],
				'page'           => $page,
				'per_page'       => $per_page,
				'since_revision' => $since_revision,
				'after_id'       => $after_id,
			)
		);
	}
}
