<?php
/**
 * sanitize_email() as WordPress core does it, for the waitlist tests.
 *
 * WordPress does not only trim: sanitize_email() returns '' for anything that
 * is not shaped like an address (shorter than 6 characters, no '@' after the
 * first character, a domain without a dot, …). Both waitlist entry points run
 * it before Waitlist_Handler::create_entry() does, so on a real store a
 * malformed address reaches the handler as '' — "no email given". A stub that
 * only trims lets tests pin outcomes no store ever produces.
 *
 * Two functions, on purpose:
 *  - waitlist_test_wp_sanitize_email(): the port of core's function
 *    (wp-includes/formatting.php), minus the `sanitize_email` filter calls.
 *  - a copy in the waitlist classes' own namespace. Every waitlist class lives
 *    in StoreDash\Services\Waitlist, so its unqualified sanitize_email() call
 *    lands here first — whichever global stub another suite defined earlier
 *    (several only trim, or return the value untouched).
 *
 * @package StoreDash\Tests
 */

namespace StoreDash\Services\Waitlist {

	if ( ! function_exists( __NAMESPACE__ . '\sanitize_email' ) ) {
		function sanitize_email( $email ) {
			return \waitlist_test_wp_sanitize_email( $email );
		}
	}
}

namespace {

	if ( ! function_exists( 'waitlist_test_wp_sanitize_email' ) ) {
		/**
		 * WordPress core's sanitize_email(), step for step.
		 *
		 * Like core it calls strlen() on its argument with no type check: an
		 * array is a TypeError on PHP 8.
		 *
		 * @param string $email Address as typed.
		 * @return string The cleaned address, or '' when it is not one.
		 */
		function waitlist_test_wp_sanitize_email( $email ) {
			// Minimum length.
			if ( strlen( $email ) < 6 ) {
				return '';
			}

			// An @ after the first position.
			if ( false === strpos( $email, '@', 1 ) ) {
				return '';
			}

			list( $local, $domain ) = explode( '@', $email, 2 );

			// Local part: drop invalid characters.
			$local = preg_replace( '/[^a-zA-Z0-9!#$%&\'*+\/=?^_`{|}~\.-]/', '', $local );
			if ( '' === $local ) {
				return '';
			}

			// Domain: drop sequences of periods.
			$domain = preg_replace( '/\.{2,}/', '', $domain );
			if ( '' === $domain ) {
				return '';
			}

			// Domain: leading and trailing periods and whitespace.
			$domain = trim( $domain, " \t\n\r\0\x0B." );
			if ( '' === $domain ) {
				return '';
			}

			// Domain: at least two labels.
			$subs = explode( '.', $domain );
			if ( 2 > count( $subs ) ) {
				return '';
			}

			$new_subs = array();
			foreach ( $subs as $sub ) {
				// Leading and trailing hyphens, then invalid characters.
				$sub = trim( $sub, " \t\n\r\0\x0B-" );
				$sub = preg_replace( '/[^a-z0-9-]+/i', '', $sub );
				if ( '' !== $sub ) {
					$new_subs[] = $sub;
				}
			}

			if ( 2 > count( $new_subs ) ) {
				return '';
			}

			return $local . '@' . implode( '.', $new_subs );
		}
	}
}
