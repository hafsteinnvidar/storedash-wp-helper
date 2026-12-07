<?php
/**
 * WooCommerce doubles for the variation-enrichment webhook tests.
 *
 * Loaded from setUp() of tests that run in their own PHP process (after
 * webhook-destination-stubs.php), so these classes never leak into the other
 * suites — several of them rely on the WooCommerce REST controllers NOT
 * existing, or define their own WP_REST_Request double.
 *
 * Seams:
 * - $GLOBALS['sd_test_variation_response'] = what the variations controller
 *   returns: a WP_REST_Response, an array, anything else, or a Throwable to throw.
 * - $GLOBALS['sd_test_variation_calls']    = every prepare_object_for_response()
 *   call, as array( 'id' => …, 'method' => …, 'context' => … ).
 *
 * @package StoreDash\Tests
 */

if ( ! class_exists( 'WC_Product_Variation' ) ) {
	class WC_Product_Variation extends WC_Product { // phpcs:ignore
	}
}

if ( ! class_exists( 'WP_REST_Request' ) ) {
	/** Only what the payload modifier puts on the inner request. */
	class WP_REST_Request { // phpcs:ignore
		public $method;
		public $params = array();

		public function __construct( $method = '', $route = '' ) {
			$this->method = $method;
		}

		public function set_param( $key, $value ) {
			$this->params[ $key ] = $value;
		}
	}
}

if ( ! class_exists( 'WC_REST_Product_Variations_Controller' ) ) {
	/** Stands in for WooCommerce's variations REST controller. */
	class WC_REST_Product_Variations_Controller { // phpcs:ignore
		public function prepare_object_for_response( $variation, $request ) {
			$GLOBALS['sd_test_variation_calls'][] = array(
				'id'      => $variation->get_id(),
				'method'  => $request->method,
				'context' => $request->params['context'] ?? null,
			);

			$response = $GLOBALS['sd_test_variation_response'] ?? null;
			if ( $response instanceof \Throwable ) {
				throw $response;
			}
			return $response;
		}
	}
}
