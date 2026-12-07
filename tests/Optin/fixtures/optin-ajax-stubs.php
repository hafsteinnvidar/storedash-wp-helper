<?php
/**
 * WordPress doubles for the newsletter signup AJAX submit
 * (Opt_In_Handler::handle_signup_submit()).
 *
 * Loaded from setUp() of tests that run in their own PHP process, so these
 * never leak into other suites. Declared in the handler's namespace so they
 * win over any simpler global stub.
 *
 * sanitize_email() opens like WordPress core (wp-includes/formatting.php):
 * strlen() on the raw value, no is_string() guard — an array is a TypeError
 * on PHP 8.
 *
 * @package StoreDash\Tests\Optin
 */

namespace StoreDash\Services\Optin;

/**
 * What wp_send_json_*() answered. An \Error so the handler's
 * `catch ( \Exception )` cannot swallow it (the real functions die()).
 */
final class Optin_Test_Json_Response extends \Error {

	/** @var bool */
	public $ok;
	/** @var mixed */
	public $data;
	/** @var int|null */
	public $status;

	public function __construct( $ok, $data, $status ) {
		parent::__construct( 'json response' );
		$this->ok     = $ok;
		$this->data   = $data;
		$this->status = $status;
	}
}

function check_ajax_referer( $action = -1, $query_arg = false, $stop = true ) {
	return isset( $_POST['nonce'] ) && 'nonce-' . $action === $_POST['nonce'];
}

function wp_send_json_success( $data = null, $status = null ) {
	throw new Optin_Test_Json_Response( true, $data, $status );
}

function wp_send_json_error( $data = null, $status = null ) {
	throw new Optin_Test_Json_Response( false, $data, $status );
}

function wp_unslash( $value ) {
	return is_string( $value ) ? stripslashes( $value ) : $value;
}

function absint( $value ) {
	return abs( (int) $value );
}

function sanitize_email( $email ) {
	if ( strlen( $email ) < 6 ) {
		return '';
	}
	$email = preg_replace( '/[^a-zA-Z0-9.!#$%&\'*+\/=?^_`{|}~@-]/', '', $email );
	return false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : '';
}

function is_email( $email ) {
	return ( is_string( $email ) && '' !== $email && false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) ) ? $email : false;
}

function get_transient( $key ) {
	return isset( $GLOBALS['__optin_transients'][ $key ] ) ? $GLOBALS['__optin_transients'][ $key ] : false;
}

function set_transient( $key, $value, $ttl = 0 ) {
	$GLOBALS['__optin_transients'][ $key ] = $value;
	return true;
}
