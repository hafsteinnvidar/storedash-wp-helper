<?php
/**
 * WordPress doubles for the shipment-tracking legacy-fallback test.
 *
 * Loaded from setUp() of a test that runs in its own PHP process. Deliberately
 * does NOT define wc_st_add_tracking_number(): the store under test has no
 * WooCommerce Shipment Tracking extension.
 *
 * @package StoreDash\Tests
 */

if ( ! function_exists( 'add_action' ) ) {
	function add_action() {}
}
if ( ! function_exists( 'absint' ) ) {
	function absint( $value ) {
		return abs( (int) $value );
	}
}
if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( $value ) {
		return is_string( $value ) ? trim( $value ) : $value;
	}
}
if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( $url ) {
		return $url;
	}
}

if ( ! class_exists( 'Legacy_Tracking_Order' ) ) {
	/** Minimal WC_Order double — only the meta surface the controller uses. */
	class Legacy_Tracking_Order {
		/** @var array */
		public $meta = array();
		/** @var int */
		public $saves = 0;

		public function __construct( array $meta = array() ) {
			$this->meta = $meta;
		}

		public function get_meta( $key, $single = true ) {
			return $this->meta[ $key ] ?? '';
		}

		public function update_meta_data( $key, $value ) {
			$this->meta[ $key ] = $value;
		}

		public function save_meta_data() {
			++$this->saves;
		}
	}
}

if ( ! class_exists( 'Legacy_Tracking_Request' ) ) {
	/** Minimal WP_REST_Request double (array access + get_param). */
	class Legacy_Tracking_Request implements ArrayAccess {
		/** @var array */
		private $params;

		public function __construct( array $params ) {
			$this->params = $params;
		}

		public function get_param( $key ) {
			return $this->params[ $key ] ?? null;
		}

		#[\ReturnTypeWillChange]
		public function offsetExists( $offset ) {
			return isset( $this->params[ $offset ] );
		}

		#[\ReturnTypeWillChange]
		public function offsetGet( $offset ) {
			return $this->params[ $offset ] ?? null;
		}

		#[\ReturnTypeWillChange]
		public function offsetSet( $offset, $value ) {
			$this->params[ $offset ] = $value;
		}

		#[\ReturnTypeWillChange]
		public function offsetUnset( $offset ) {
			unset( $this->params[ $offset ] );
		}
	}
}
