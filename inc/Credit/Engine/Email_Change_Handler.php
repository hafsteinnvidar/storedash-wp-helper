<?php
/**
 * Keep an account's ledger rows labelled with its current email.
 *
 * Balance and spending go by user id, so an account email change never
 * strands credit (audit 2026-12-02 MF-8). The rows' `customer_key` is still
 * the merchant-facing label and the Supabase mirror's customer link, so on
 * `profile_update` with a changed `user_email` every row of that user moves to
 * the new email (revision bumped) and one `credit.rekeyed` webhook goes out per
 * moved row. Rows without the user id (guest rows under the old email) are left
 * alone. Covers WC My Account edit, WP admin and REST customer updates (all go
 * through wp_update_user()).
 *
 * @package StoreDash\Credit\Engine
 * @since   1.37.0
 */

namespace StoreDash\Credit\Engine;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use StoreDash\Credit\Credit_Webhook;
use StoreDash\Credit\Ledger;

/**
 * Account email change → ledger re-key.
 *
 * @since 1.37.0
 */
class Email_Change_Handler {

	/**
	 * Ledger.
	 *
	 * @var Ledger
	 */
	protected $ledger;

	/**
	 * Constructor.
	 *
	 * @param Ledger|null $ledger Ledger.
	 */
	public function __construct( $ledger = null ) {
		$this->ledger = $ledger ? $ledger : new Ledger();
	}

	/**
	 * Register hooks. Priority 20: after core and the token revoke.
	 */
	public function register_hooks(): void {
		add_action( 'profile_update', array( $this, 'on_profile_update' ), 20, 2 );
	}

	/**
	 * `profile_update` handler.
	 *
	 * @param int    $user_id       User id.
	 * @param object $old_user_data WP_User before the update.
	 * @return object[] Rows moved to the new email.
	 */
	public function on_profile_update( $user_id, $old_user_data = null ): array {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 || ! is_object( $old_user_data ) || ! isset( $old_user_data->user_email ) ) {
			return array();
		}
		$old_key = Ledger::customer_key( (string) $old_user_data->user_email );
		$new_key = Customer_Resolver::key_for_user( $user_id );
		if ( '' === $new_key || $old_key === $new_key ) {
			return array();
		}

		$moved = $this->ledger->rekey_user( $user_id, $new_key );
		foreach ( $moved as $row ) {
			Credit_Webhook::send( 'rekeyed', $row );
		}
		return $moved;
	}
}
