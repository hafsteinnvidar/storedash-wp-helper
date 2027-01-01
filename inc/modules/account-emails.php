<?php
/**
 * StoreDash account emails.
 *
 * Hands the "reset password" and "new account" emails for shoppers over to
 * Storedash, which sends them in the store's own email design.
 *
 * The rule that matters: a shopper must always get an email. Storedash only
 * replaces the WordPress/WooCommerce email when it answers, clearly, that it
 * sent one. Anything else (turned off, slow, down, strange answer, an error in
 * here) and the original email goes out exactly as if this file was not there.
 *
 * The request holds a live password key, so never log the payload or the link.
 *
 * @package StoreDash
 * @since 1.44.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sends shopper account emails through Storedash.
 */
class StoreDash_Account_Emails {

	/**
	 * Option overriding the default endpoint (empty = WordPress sends them all).
	 */
	const URL_OPTION = 'storedash_account_email_url';

	/**
	 * Default endpoint (woo-dash).
	 */
	const DEFAULT_URL = 'https://app.storedash.io/api/email/account';

	/**
	 * WooCommerce email id => Storedash email type.
	 */
	const WC_EMAIL_TYPES = array(
		'customer_reset_password' => 'password_reset',
		'customer_new_account'    => 'new_account',
	);

	/**
	 * Seconds to wait per type, because the shopper is waiting too. Longer than
	 * Storedash waits for its own mail service, so the normal failure is a "not
	 * sent" answer, not a timeout (which could mean two emails).
	 */
	const TIMEOUTS = array(
		'password_reset' => 10,
		'new_account'    => 6,
	);

	/**
	 * After Storedash fails to answer, skip it for this long, so an outage slows
	 * down one shopper and not all of them.
	 */
	const PAUSE_TRANSIENT = 'storedash_account_email_pause';
	const PAUSE_SECONDS   = 60;

	/**
	 * Singleton instance.
	 *
	 * @var StoreDash_Account_Emails|null
	 */
	private static $instance = null;

	/**
	 * Get singleton instance.
	 *
	 * @return StoreDash_Account_Emails
	 */
	public static function instance(): StoreDash_Account_Emails {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor. Both filters run last, so the fallback keeps what other
	 * plugins did to the email.
	 */
	private function __construct() {
		add_filter( 'woocommerce_mail_callback', array( $this, 'filter_mail_callback' ), PHP_INT_MAX, 2 );
		add_filter( 'retrieve_password_message', array( $this, 'filter_reset_message' ), PHP_INT_MAX, 4 );
	}

	/**
	 * WooCommerce emails: try Storedash first, then the original mailer.
	 *
	 * @param callable $callback Mailer WooCommerce is about to call.
	 * @param object   $email    The WC_Email being sent.
	 * @return callable
	 */
	public function filter_mail_callback( $callback, $email = null ) {
		$id = is_object( $email ) && isset( $email->id ) ? (string) $email->id : '';
		if ( ! isset( self::WC_EMAIL_TYPES[ $id ] ) ) {
			return $callback;
		}
		$type = self::WC_EMAIL_TYPES[ $id ];

		return function ( ...$args ) use ( $callback, $email, $type ) {
			try {
				$sent = $this->send_wc_email( $type, $email, $args[0] ?? '' );
			} catch ( \Throwable $e ) {
				$sent = $this->report_crash( $type, $e );
			}
			return $sent ? true : $callback( ...$args );
		};
	}

	/**
	 * WordPress's own reset email (wp-login.php, the storefront's "forgot
	 * password", "send password reset" in wp-admin). An empty message makes
	 * retrieve_password() succeed without sending anything.
	 *
	 * @param string  $message    The email body.
	 * @param string  $key        The password reset key.
	 * @param string  $user_login The username.
	 * @param WP_User $user_data  The user object.
	 * @return string
	 */
	public function filter_reset_message( $message, $key = '', $user_login = '', $user_data = null ) {
		// Already emptied by another plugin: no email is wanted.
		if ( ! $message ) {
			return $message;
		}

		try {
			$sent = $this->is_shopper( $user_data ) && '' !== (string) $key && $this->send(
				'password_reset',
				$user_data,
				$this->reset_link( (string) $key, (string) $user_login, null ),
				true
			);
		} catch ( \Throwable $e ) {
			$sent = $this->report_crash( 'password_reset', $e );
		}
		return $sent ? '' : $message;
	}

	/**
	 * Work out who the email is for and where its button goes, and send it.
	 *
	 * @param string $type  Storedash email type.
	 * @param object $email The WC_Email being sent.
	 * @param mixed  $to    Address WooCommerce is sending to.
	 * @return bool True only when Storedash sent it.
	 */
	private function send_wc_email( string $type, $email, $to ): bool {
		$login = (string) ( $email->user_login ?? '' );
		$user  = '' !== $login ? get_user_by( 'login', $login ) : false;

		// The address check also keeps WooCommerce's email previews and test
		// emails (made-up user, or sent to the admin) away from Storedash.
		if ( ! $this->is_shopper( $user ) || ! is_string( $to ) || 0 !== strcasecmp( trim( $to ), (string) $user->user_email ) ) {
			return false;
		}

		if ( 'password_reset' === $type ) {
			$key = (string) ( $email->reset_key ?? '' );
			if ( '' === $key ) {
				return false;
			}
			$woo_link = add_query_arg(
				array(
					'key'   => $key,
					'id'    => $user->ID,
					'login' => rawurlencode( $login ),
				),
				wc_get_endpoint_url( 'lost-password', '', wc_get_page_permalink( 'myaccount' ) )
			);
			return $this->send( $type, $user, $this->reset_link( $key, $login, $woo_link ), true );
		}

		if ( empty( $email->password_generated ) ) {
			$storefront = $this->storefront_url();
			$link       = '' !== $storefront
				? $storefront . StoreDash_Headless_Account_Emails::ACCOUNT_PATH
				: wc_get_page_permalink( 'myaccount' );
			return $this->send( $type, $user, (string) $link, false );
		}

		// The shopper has no password yet, so the email is useless without the
		// link to choose one. WooCommerce's own email knows what to do then.
		$woo_link = (string) ( $email->set_password_url ?? '' );
		wp_parse_str( (string) wp_parse_url( $woo_link, PHP_URL_QUERY ), $query );
		$key = is_string( $query['key'] ?? null ) ? $query['key'] : '';
		if ( '' === $key ) {
			return false;
		}
		return $this->send( $type, $user, $this->reset_link( $key, $login, $woo_link ), true );
	}

	/**
	 * Link that lets the shopper choose a password.
	 *
	 * @param string      $key      Password reset key.
	 * @param string      $login    Username.
	 * @param string|null $woo_link WooCommerce's link, null for WordPress's own.
	 * @return string
	 */
	private function reset_link( string $key, string $login, $woo_link ): string {
		$storefront = $this->storefront_url();
		if ( '' !== $storefront ) {
			return $storefront . StoreDash_Headless_Account_Emails::RESET_PATH . '?' . http_build_query(
				array(
					'key'   => $key,
					'login' => $login,
				)
			);
		}
		return null !== $woo_link
			? $woo_link
			: network_site_url( 'wp-login.php?action=rp&key=' . rawurlencode( $key ) . '&login=' . rawurlencode( $login ), 'login' );
	}

	/**
	 * Ask Storedash to send the email.
	 *
	 * @param string  $type          Storedash email type.
	 * @param WP_User $user          Shopper.
	 * @param string  $link          Where the button goes.
	 * @param bool    $sets_password Whether the link is a password link.
	 * @return bool True only when Storedash clearly says it sent the email.
	 */
	private function send( string $type, $user, string $link, bool $sets_password ): bool {
		$store_id = (int) get_option( 'woodash_store_id', 0 );
		$secret   = (string) get_option( 'woodash_webhook_secret', '' );
		$url      = StoreDash_Helpers::resolve_webhook_url( self::URL_OPTION, self::DEFAULT_URL );
		if ( $store_id <= 0 || '' === $secret || '' === $url || '' === $link || get_transient( self::PAUSE_TRANSIENT ) ) {
			return false;
		}

		$payload = array(
			'store_id'      => $store_id,
			'timestamp'     => time(),
			'email_type'    => $type,
			'user_id'       => (int) $user->ID,
			'to'            => (string) $user->user_email,
			'first_name'    => $this->first_name( $user ),
			'action_url'    => $link,
			'sets_password' => $sets_password,
		);
		if ( $sets_password ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core's own filter: how long its reset keys work.
			$lifetime = (int) apply_filters( 'password_reset_expiration', DAY_IN_SECONDS );
			if ( $lifetime > 0 ) {
				$payload['link_ttl'] = $lifetime;
			}
		}

		$body = wp_json_encode( $payload );
		if ( ! is_string( $body ) ) {
			return false;
		}

		$response = wp_remote_post(
			$url,
			array(
				'body'        => $body,
				'headers'     => array(
					'Content-Type'        => 'application/json',
					'X-WooDash-Signature' => hash_hmac( 'sha256', $body, $secret ),
				),
				'timeout'     => self::TIMEOUTS[ $type ],
				// Never carry a password link to another address.
				'redirection' => 0,
				'sslverify'   => true,
			)
		);

		$failed = is_wp_error( $response );
		$status = $failed ? 0 : (int) wp_remote_retrieve_response_code( $response );
		if ( 200 === $status ) {
			$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
			if ( is_array( $data ) && true === ( $data['sent'] ?? null ) ) {
				return true;
			}
		}

		if ( $failed || $status >= 500 ) {
			set_transient( self::PAUSE_TRANSIENT, 1, self::PAUSE_SECONDS );
		}
		StoreDash_Helpers::log_message(
			'Storedash did not send the account email, WordPress sends its own: ' . ( $failed ? $response->get_error_code() : 'HTTP ' . $status ),
			'warning',
			array(
				'type'    => $type,
				'user_id' => (int) $user->ID,
			)
		);
		return false;
	}

	/**
	 * Only shoppers. Staff keep WordPress's own email: their way back into
	 * wp-admin must not depend on anything outside the site.
	 *
	 * @param mixed $user User to test.
	 * @return bool
	 */
	private function is_shopper( $user ): bool {
		return $user instanceof WP_User && $user->ID > 0 && StoreDash_Customer_Tokens::user_is_eligible( $user );
	}

	/**
	 * Name to greet the shopper with, '' when unknown.
	 *
	 * @param WP_User $user Shopper.
	 * @return string
	 */
	private function first_name( $user ): string {
		$name = (string) get_user_meta( $user->ID, 'billing_first_name', true );
		if ( '' === trim( $name ) ) {
			$name = (string) $user->first_name;
		}
		// By character, not byte: half a letter would break the JSON.
		return trim( mb_substr( wp_strip_all_tags( $name ), 0, 100 ) );
	}

	/**
	 * Base URL of the headless storefront, '' when the store has none.
	 *
	 * @return string
	 */
	private function storefront_url(): string {
		return untrailingslashit( (string) get_option( 'storedash_storefront_url', '' ) );
	}

	/**
	 * Note an unexpected error. Only its kind and place: the message could
	 * quote the link.
	 *
	 * @param string     $type Storedash email type.
	 * @param \Throwable $e    What went wrong.
	 * @return bool Always false: not sent.
	 */
	private function report_crash( string $type, \Throwable $e ): bool {
		StoreDash_Helpers::log_message(
			'Account email could not be handed to Storedash, WordPress sends its own: ' . get_class( $e ),
			'error',
			array(
				'type' => $type,
				'at'   => basename( $e->getFile() ) . ':' . $e->getLine(),
			)
		);
		return false;
	}
}

StoreDash_Account_Emails::instance();
