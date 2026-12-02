<?php
/**
 * Resolves the shopper's account and the ledger customer key.
 *
 * Credit belongs to the account (user id): shopper reads and spends go by
 * current_user_id() / the order's customer id, never by email, so an account
 * whose (unverified) email matches someone else's guest orders cannot see or
 * spend anything of theirs. `customer_key` (lower-cased account email) is
 * still written on every row for the merchant views and the Supabase mirror.
 * Headless storefronts are covered because StoreDash_Customer_Auth_Bridge has
 * already set the current user on Store API requests.
 *
 * @package StoreDash\Credit\Engine
 * @since   1.17.0
 */

namespace StoreDash\Credit\Engine;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use StoreDash\Credit\Ledger;

/**
 * Customer key resolution.
 *
 * @since 1.17.0
 */
class Customer_Resolver {

	/**
	 * Account id of the logged-in shopper (0 for guests).
	 *
	 * @return int
	 */
	public static function current_user_id(): int {
		return is_user_logged_in() ? (int) get_current_user_id() : 0;
	}

	/**
	 * Key for a WordPress user id ('' when unknown). Account email only.
	 *
	 * @param int $user_id User id.
	 * @return string
	 */
	public static function key_for_user( int $user_id ): string {
		if ( $user_id <= 0 ) {
			return '';
		}
		$user = get_user_by( 'id', $user_id );
		return $user ? Ledger::customer_key( (string) $user->user_email ) : '';
	}

	/**
	 * Key for an order: the customer's account email when the order belongs to
	 * a registered customer, otherwise the guest's billing email.
	 *
	 * @param \WC_Order $order Order.
	 * @return string
	 */
	public static function key_for_order( $order ): string {
		$customer_id = (int) $order->get_customer_id();
		if ( $customer_id > 0 ) {
			$key = self::key_for_user( $customer_id );
			if ( '' !== $key ) {
				return $key;
			}
		}
		return Ledger::customer_key( (string) $order->get_billing_email() );
	}

	/**
	 * User id for an email, or null.
	 *
	 * @param string $email Email.
	 * @return int|null
	 */
	public static function user_id_for_email( string $email ) {
		$user = get_user_by( 'email', $email );
		return $user ? (int) $user->ID : null;
	}
}
