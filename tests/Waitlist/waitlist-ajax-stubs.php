<?php
/**
 * Doubles for the WordPress functions the waitlist AJAX submit handler and
 * the form renderer call, for the standalone waitlist tests.
 *
 * Both classes live in a namespace, so the doubles are declared in that
 * namespace: only waitlist code sees them, and they win over whichever
 * global stub another suite happened to load first. The two that other
 * waitlist tests reach (wp_unslash, sanitize_email) pass straight through to
 * the shared global stub.
 *
 * Recorded state lives in `$GLOBALS['__waitlist_ajax']`; call
 * `Waitlist_Ajax_Test_Env::reset()` in setUp.
 *
 * @package StoreDash\Tests
 */

namespace StoreDash\Services\Waitlist {

	if ( ! function_exists( __NAMESPACE__ . '\wp_create_nonce' ) ) {
		function wp_create_nonce( $action = -1 ) {
			return 'nonce-' . $action;
		}
	}

	if ( ! function_exists( __NAMESPACE__ . '\check_ajax_referer' ) ) {
		/**
		 * Reads the same request fields, in the same order, as WordPress core.
		 */
		function check_ajax_referer( $action = -1, $query_arg = false, $stop = true ) {
			$GLOBALS['__waitlist_ajax']['referer_checks'][] = array( $action, $query_arg, $stop );

			$nonce = '';
			if ( $query_arg && isset( $_POST[ $query_arg ] ) ) {
				$nonce = $_POST[ $query_arg ];
			} elseif ( isset( $_POST['_ajax_nonce'] ) ) {
				$nonce = $_POST['_ajax_nonce'];
			} elseif ( isset( $_POST['_wpnonce'] ) ) {
				$nonce = $_POST['_wpnonce'];
			}

			return wp_create_nonce( $action ) === $nonce ? 1 : false;
		}
	}

	if ( ! function_exists( __NAMESPACE__ . '\wp_nonce_field' ) ) {
		/**
		 * Same output shape as WordPress core's wp_nonce_field() with its
		 * default `$referer = true`: the nonce input plus `_wp_http_referer`.
		 *
		 * The waitlist form no longer calls it. It stays so that a
		 * re-introduced call shows up as a failing "no unused nonce field"
		 * assertion instead of an undefined-function fatal.
		 */
		function wp_nonce_field( $action = -1, $name = '_wpnonce', $referer = true, $display = true ) {
			$html = '<input type="hidden" id="' . $name . '" name="' . $name . '" value="' . wp_create_nonce( $action ) . '" />';
			if ( $referer ) {
				$html .= '<input type="hidden" name="_wp_http_referer" value="/product/test/" />';
			}
			if ( $display ) {
				echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			return $html;
		}
	}

	if ( ! function_exists( __NAMESPACE__ . '\wp_send_json_success' ) ) {
		/** Records the answer. Unlike core it returns; the handler returns right after. */
		function wp_send_json_success( $data = null, $status_code = null ) {
			$GLOBALS['__waitlist_ajax']['json'][] = array(
				'success' => true,
				'data'    => $data,
				'status'  => $status_code,
			);
		}
	}

	if ( ! function_exists( __NAMESPACE__ . '\wp_send_json_error' ) ) {
		function wp_send_json_error( $data = null, $status_code = null ) {
			$GLOBALS['__waitlist_ajax']['json'][] = array(
				'success' => false,
				'data'    => $data,
				'status'  => $status_code,
			);
		}
	}

	if ( ! function_exists( __NAMESPACE__ . '\wp_unslash' ) ) {
		function wp_unslash( $value ) {
			return \function_exists( '\wp_unslash' ) ? \wp_unslash( $value ) : $value;
		}
	}

	if ( ! function_exists( __NAMESPACE__ . '\sanitize_email' ) ) {
		/**
		 * Like WordPress core, which calls strlen() on its argument with no
		 * type check: an array is a TypeError on PHP 8 (a warning before).
		 * Anything else goes to the shared global stub.
		 */
		function sanitize_email( $email ) {
			if ( is_array( $email ) ) {
				return (string) strlen( $email );
			}
			return \sanitize_email( $email );
		}
	}

	// Own store, emptied by Waitlist_Ajax_Test_Env::reset(): the handler's
	// per-IP rate-limit counters must not carry over from one test to the next.
	if ( ! function_exists( __NAMESPACE__ . '\get_transient' ) ) {
		function get_transient( $key ) {
			return $GLOBALS['__waitlist_ajax']['transients'][ $key ] ?? false;
		}
	}

	if ( ! function_exists( __NAMESPACE__ . '\set_transient' ) ) {
		function set_transient( $key, $value, $expiration = 0 ) {
			$GLOBALS['__waitlist_ajax']['transients'][ $key ] = $value;
			return true;
		}
	}

	if ( ! function_exists( __NAMESPACE__ . '\get_current_user_id' ) ) {
		function get_current_user_id() {
			return 0;
		}
	}
}

namespace {

	require_once __DIR__ . '/waitlist-stubs.php';

	if ( ! function_exists( 'apply_filters' ) ) {
		function apply_filters( $hook, $value ) {
			return $value;
		}
	}

	if ( ! class_exists( 'Waitlist_Ajax_Test_Env' ) ) {
		/**
		 * Per-test state for the AJAX doubles above.
		 */
		class Waitlist_Ajax_Test_Env {
			public static function reset(): void {
				$_POST                      = array();
				$GLOBALS['__waitlist_ajax'] = array(
					'referer_checks' => array(),
					'json'           => array(),
					'transients'     => array(),
				);
			}

			/** The nonce the widget script would send. */
			public static function nonce(): string {
				return 'nonce-storedash_waitlist_submit';
			}

			/** JSON answers the handler gave, in order. */
			public static function answers(): array {
				return $GLOBALS['__waitlist_ajax']['json'];
			}
		}
	}
}
