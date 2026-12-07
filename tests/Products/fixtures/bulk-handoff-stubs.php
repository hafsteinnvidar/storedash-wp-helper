<?php
/**
 * Doubles for the WooCommerce hand-off in Products_Bulk_Controller::apply_item().
 *
 * Loaded ONLY from tests that run in their own process: other suites define
 * their own WP_REST_Request stub, and the first one loaded wins.
 *
 * @package StoreDash\Tests
 */

if ( ! class_exists( 'WP_REST_Request' ) ) {
	/**
	 * Records what apply_item() puts on the inner request.
	 */
	class WP_REST_Request { // phpcs:ignore
		public $method;
		public $route;
		public $url_params   = array();
		public $query_params = array();
		public $body_params  = array();

		public function __construct( $method = '', $route = '' ) {
			$this->method = $method;
			$this->route  = $route;
		}
		public function set_url_params( $params ) {
			$this->url_params = $params;
		}
		public function set_query_params( $params ) {
			$this->query_params = $params;
		}
		public function set_body_params( $params ) {
			$this->body_params = $params;
		}
	}
}

if ( ! class_exists( 'Bulk_Test_WC_Controller' ) ) {
	/**
	 * Stands in for WC_REST_Products_Controller / WC_REST_Product_Variations_Controller.
	 */
	class Bulk_Test_WC_Controller {
		/** @var WP_REST_Request[] */
		public $requests = array();
		/** @var mixed What update_item() returns. */
		public $response = null;

		public function update_item( $request ) {
			$this->requests[] = $request;
			return $this->response;
		}
	}
}
