<?php
/**
 * WooCommerce number-formatting doubles for the tier-table tests.
 *
 * Shared: every test that renders the Bulk Pricing table needs them, also
 * when its file runs alone.
 *
 * @package StoreDash\Tests\Discounts
 */

namespace StoreDash\Discounts\Engine {
	// WooCommerce number-formatting doubles, declared in the namespace of the
	// class under test so they win over the simpler global stubs other suites
	// define. They repeat the WooCommerce functions for the arguments used here.
	if ( ! function_exists( __NAMESPACE__ . '\\wc_format_decimal' ) ) {
		/**
		 * wc_format_decimal(): fixed decimals, optionally without trailing zeros.
		 */
		function wc_format_decimal( $number, $dp = false, $trim_zeros = false ) {
			$number = ( false !== $dp ) ? number_format( (float) $number, (int) $dp, '.', '' ) : (string) $number;
			if ( $trim_zeros && false !== strpos( $number, '.' ) ) {
				$number = rtrim( rtrim( $number, '0' ), '.' );
			}
			return $number;
		}

		/**
		 * wc_format_localized_decimal(): the store's decimal separator.
		 */
		function wc_format_localized_decimal( $value ) {
			$separator = isset( $GLOBALS['__test_decimal_separator'] ) ? $GLOBALS['__test_decimal_separator'] : '.';
			return str_replace( '.', $separator, (string) $value );
		}
	}
}
