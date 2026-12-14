<?php
/**
 * Rewards credit REST routes (contract B).
 *
 * Every route except `/credit/me` and `/credit/claim` requires
 * `manage_woocommerce` (consumer-key auth via StoreDash_Auth_Handler).
 * `/credit/me` is authenticated by the X-StoreDash-Customer token through
 * StoreDash_Customer_Auth_Bridge and only requires a logged-in user.
 * `/credit/claim` (POST) needs the same logged-in customer AND the emailed
 * one-time token: the token proves the email, the login proves the account
 * (rate limited per account).
 *
 * @package StoreDash\Credit
 * @since   1.17.0
 */

namespace StoreDash\Credit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use StoreDash\Core\Base_Permissions;
use StoreDash\Credit\Controllers\Credit_Balance_Controller;
use StoreDash\Credit\Controllers\Credit_Claim_Controller;
use StoreDash\Credit\Controllers\Credit_Grant_Controller;
use StoreDash\Credit\Controllers\Credit_Ledger_Controller;
use StoreDash\Credit\Controllers\Credit_Sync_Controller;
use StoreDash\Credit\Engine\Claim_Service;
use WP_REST_Server;

/**
 * Registers `storedash/v1/credit/*`.
 *
 * @since 1.17.0
 */
class Route_Registry {

	/**
	 * Lazily-created controllers.
	 *
	 * @var array
	 */
	protected $controllers = array();

	/**
	 * Permissions.
	 *
	 * @var Base_Permissions
	 */
	protected $permissions;

	/**
	 * Claim service (shared with Credit_Manager's hooks).
	 *
	 * @var Claim_Service|null
	 */
	protected $claim_service;

	/**
	 * Constructor.
	 *
	 * @param Claim_Service|null $claim_service Claim service.
	 */
	public function __construct( $claim_service = null ) {
		$this->permissions   = new Base_Permissions();
		$this->claim_service = $claim_service;
	}

	/**
	 * Controller factory.
	 *
	 * @param string $name sync|balance|ledger|grant|claim.
	 * @return object|null
	 */
	protected function get_controller( string $name ) {
		if ( isset( $this->controllers[ $name ] ) ) {
			return $this->controllers[ $name ];
		}
		switch ( $name ) {
			case 'sync':
				$this->controllers[ $name ] = new Credit_Sync_Controller();
				break;
			case 'balance':
				$this->controllers[ $name ] = new Credit_Balance_Controller();
				break;
			case 'ledger':
				$this->controllers[ $name ] = new Credit_Ledger_Controller();
				break;
			case 'grant':
				$this->controllers[ $name ] = new Credit_Grant_Controller();
				break;
			case 'claim':
				$this->controllers[ $name ] = new Credit_Claim_Controller( $this->claim_service );
				break;
			default:
				return null;
		}
		return $this->controllers[ $name ];
	}

	/**
	 * Register routes.
	 *
	 * @param string $namespace REST namespace.
	 */
	public function register_routes( string $namespace = 'storedash/v1' ): void {
		$manage = array( $this->permissions, 'check_permission' );

		register_rest_route(
			$namespace,
			'/credit/sync',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => function ( $request ) {
					return $this->get_controller( 'sync' )->sync( $request );
				},
				'permission_callback' => $manage,
			)
		);

		register_rest_route(
			$namespace,
			'/credit/balance',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => function ( $request ) {
					return $this->get_controller( 'balance' )->balance( $request );
				},
				'permission_callback' => $manage,
				'args'                => array(
					'email' => array(
						'description'       => 'Customer email.',
						'type'              => 'string',
						'required'          => true,
						// sanitize_email() fatals on an array (email[]=x): plain 400 instead.
						'validate_callback' => function ( $value ) {
							return is_scalar( $value );
						},
						'sanitize_callback' => 'sanitize_email',
					),
				),
			)
		);

		register_rest_route(
			$namespace,
			'/credit/ledger',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => function ( $request ) {
					return $this->get_controller( 'ledger' )->feed( $request );
				},
				'permission_callback' => $manage,
				'args'                => array(
					'since'          => array(
						'description'       => 'ISO-8601 datetime; only rows created at or after it.',
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'since_revision' => array(
						'description'       => 'Row revision (UNIX microseconds); rows inserted or changed at or after it, ordered by (revision, id). Takes precedence over since.',
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'after_id'       => array(
						'description'       => 'Keyset tie-break with since_revision: rows AT since_revision only when their id is above this.',
						'type'              => 'integer',
						'default'           => 0,
						'sanitize_callback' => 'absint',
					),
					'page'           => array(
						'type'              => 'integer',
						'default'           => 1,
						'sanitize_callback' => 'absint',
					),
					'per_page'       => array(
						'type'              => 'integer',
						'default'           => 200,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			$namespace,
			'/credit/grant',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => function ( $request ) {
					return $this->get_controller( 'grant' )->grant( $request );
				},
				'permission_callback' => $manage,
			)
		);

		register_rest_route(
			$namespace,
			'/credit/adjust',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => function ( $request ) {
					return $this->get_controller( 'grant' )->adjust( $request );
				},
				'permission_callback' => $manage,
			)
		);

		// Customer-facing: authenticated by the X-StoreDash-Customer token (see
		// StoreDash_Customer_Auth_Bridge) or a normal WP login cookie.
		register_rest_route(
			$namespace,
			'/credit/me',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => function ( $request ) {
					return $this->get_controller( 'balance' )->me( $request );
				},
				'permission_callback' => function () {
					return is_user_logged_in();
				},
			)
		);

		// Claim past orders: the emailed token, redeemed by the logged-in account
		// it was issued to (customer token or WP login). POST only — opening a
		// link must never act (mail scanners prefetch links).
		register_rest_route(
			$namespace,
			'/credit/claim',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => function ( $request ) {
					return $this->get_controller( 'claim' )->claim( $request );
				},
				'permission_callback' => function () {
					return is_user_logged_in();
				},
				'args'                => array(
					'token' => array(
						'type'              => 'string',
						'required'          => true,
						'validate_callback' => static function ( $value ) {
							return is_string( $value );
						},
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
	}
}
