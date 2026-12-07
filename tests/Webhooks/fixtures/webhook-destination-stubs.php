<?php
/**
 * WooCommerce / WordPress doubles for the webhook destination tests.
 *
 * Loaded from setUp() of tests that run in their own PHP process, so the
 * global functions here (a working apply_filters(), wc_get_webhook()) never
 * leak into the other suites.
 *
 * Seams:
 * - $GLOBALS['sd_test_webhooks'][ <id> ] = array( 'url' => …, 'name' => … )
 * - $GLOBALS['sd_test_filters'][ <hook> ] = callable( $value, ...$args )
 * - $GLOBALS['sd_test_order_notes']       = callable( $args ) returning notes
 * - $GLOBALS['sd_test_added_filters']     = every add_filter() call, as
 *                                           array( hook, callback, priority, args )
 *
 * @package StoreDash\Tests
 */

if ( ! function_exists( 'add_action' ) ) {
	function add_action() {}
}
if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( $hook, $callback = null, $priority = 10, $args = 1 ) {
		$GLOBALS['sd_test_added_filters'][] = array( $hook, $callback, $priority, $args );
	}
}
if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( $cap = '' ) {
		return 'manage_woocommerce' === $cap;
	}
}
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value, ...$args ) {
		$callback = $GLOBALS['sd_test_filters'][ $hook ] ?? null;
		return $callback ? call_user_func( $callback, $value, ...$args ) : $value;
	}
}
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
	}
}
if ( ! function_exists( 'wc_get_order_notes' ) ) {
	function wc_get_order_notes( $args ) {
		$notes = $GLOBALS['sd_test_order_notes'] ?? null;
		return $notes ? call_user_func( $notes, $args ) : array();
	}
}

if ( ! class_exists( 'SD_Test_Destination_Webhook' ) ) {
	/** Minimal WC_Webhook double: only what the webhook code reads. */
	class SD_Test_Destination_Webhook {
		private $url;
		private $name;

		public function __construct( $url, $name = '' ) {
			$this->url  = $url;
			$this->name = $name;
		}

		public function get_delivery_url() {
			return $this->url;
		}

		public function get_name() {
			return $this->name;
		}

		public function get_topic() {
			return 'order.updated';
		}

		public function get_id() {
			return 7;
		}
	}
}

if ( ! function_exists( 'wc_get_webhook' ) ) {
	function wc_get_webhook( $id ) {
		$row = $GLOBALS['sd_test_webhooks'][ $id ] ?? null;
		return $row ? new SD_Test_Destination_Webhook( $row['url'], $row['name'] ?? '' ) : null;
	}
}
