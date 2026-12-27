<?php
/**
 * WordPress / WooCommerce doubles for the customer-auth password tests.
 *
 * Loaded from setUp() of tests that run in their own PHP process, so these
 * globals never leak into the other suites.
 *
 * Password handling follows core: wp_authenticate() trims, tries the username
 * first and then the email, and fires wp_login_failed once per failed call;
 * passwords are hashed exactly as handed over (slashes included).
 *
 * Seams: SD_Auth_World (accounts, call counters).
 *
 * @package StoreDash\Tests
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound

class WP_User {
	public $ID           = 0;
	public $user_login   = '';
	public $user_email   = '';
	public $user_pass    = '';
	public $first_name   = '';
	public $last_name    = '';
	public $display_name = '';
	public $roles        = array( 'customer' );
}

/** Accounts + counters. */
class SD_Auth_World {
	/** @var WP_User[] */
	public static $users = array();
	/** @var string[] Passwords handed to wp_authenticate(). */
	public static $authenticate_calls = array();
	public static $login_failed       = 0;
	/** Hash operations (checks + new hashes): stands in for time spent. */
	public static $hash_ops   = 0;
	public static $transients = array();

	/** Add an account whose stored hash is of exactly $hashed_form. */
	public static function add_user( string $login, string $email, string $hashed_form, array $roles = array( 'customer' ) ): WP_User {
		$user             = new WP_User();
		$user->ID         = count( self::$users ) + 1;
		$user->user_login = $login;
		$user->user_email = $email;
		$user->user_pass  = self::hash( $hashed_form );
		$user->roles      = $roles;
		self::$users[]    = $user;
		return $user;
	}

	public static function hash( string $password ): string {
		return 'hash:' . sha1( trim( $password ) );
	}
}

class StoreDash_Customer_Tokens {
	public static function user_is_eligible( $user ): bool {
		return $user instanceof WP_User && ! array_diff( $user->roles, array( 'customer', 'subscriber' ) );
	}
	public static function mint( int $user_id ) {
		return array(
			'token'      => 'token-' . $user_id,
			'expires_at' => '2030-01-01 00:00:00',
		);
	}
}

class SD_Auth_Request {
	private $params;
	public function __construct( array $params ) {
		$this->params = $params;
	}
	public function get_param( $key ) {
		return $this->params[ $key ] ?? null;
	}
}

function add_action() {}
function rest_ensure_response( $data ) {
	return $data;
}
function update_user_meta() {
	return true;
}
function get_transient( $key ) {
	return SD_Auth_World::$transients[ $key ] ?? false;
}
function set_transient( $key, $value, $ttl = 0 ) {
	SD_Auth_World::$transients[ $key ] = $value;
	return true;
}
function wp_slash( $value ) {
	return is_string( $value ) ? addslashes( $value ) : $value;
}
function sanitize_user( $username ) {
	return trim( strip_tags( $username ) );
}
function get_user_by( $field, $value ) {
	$props = array(
		'id'    => 'ID',
		'login' => 'user_login',
		'email' => 'user_email',
	);
	foreach ( SD_Auth_World::$users as $user ) {
		if ( strtolower( (string) $user->{$props[ $field ]} ) === strtolower( (string) $value ) ) {
			return $user;
		}
	}
	return false;
}
function wp_hash_password( $password ) {
	++SD_Auth_World::$hash_ops;
	return SD_Auth_World::hash( $password );
}
function wp_check_password( $password, $hash, $user_id = '' ) {
	++SD_Auth_World::$hash_ops;
	return hash_equals( $hash, 'hash:' . sha1( $password ) ); // No trim, like core.
}
function wp_authenticate( $username, $password ) {
	SD_Auth_World::$authenticate_calls[] = $password;

	$username = sanitize_user( $username );
	$password = trim( $password );
	foreach ( array( 'login', 'email' ) as $field ) {
		$user = get_user_by( $field, $username );
		if ( $user && wp_check_password( $password, $user->user_pass, $user->ID ) ) {
			return $user;
		}
	}
	++SD_Auth_World::$login_failed;
	return new WP_Error( 'incorrect_password', 'no' );
}
function wc_create_new_customer( $email, $username = '', $password = '', $args = array() ) {
	return SD_Auth_World::add_user( strtok( $email, '@' ), $email, $password )->ID;
}
function check_password_reset_key( $key, $login ) {
	$user = 'good-key' === $key ? get_user_by( 'login', $login ) : false;
	return $user ? $user : new WP_Error( 'invalid_key', 'Invalid key.' );
}
function reset_password( $user, $new_pass ) {
	$user->user_pass = wp_hash_password( $new_pass );
}
