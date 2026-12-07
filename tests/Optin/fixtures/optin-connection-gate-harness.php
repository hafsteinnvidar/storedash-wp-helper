<?php
/**
 * Child-process harness: the REAL StoreDash_Helpers next to the REAL
 * Opt_In_Handler, with recording WordPress stubs.
 *
 * Inside the suite StoreDash_Helpers is always the stub from
 * tests/bootstrap.php, whose resolve_webhook_url() has no "store connected"
 * gate. A fresh process is the only way to run the handler against the real
 * gate. Not a test file: Opt_In_Connection_GateTest.php runs it.
 *
 * Argument 1 = JSON: { options: {...}, post: {...}, call: string, order: {...} }.
 * Prints JSON: { returned, default_url, posts: [{url, body, headers}], order_meta, user_meta, saves }.
 *
 * @package StoreDash\Tests
 */

$sd_config = json_decode( (string) ( $argv[1] ?? '' ), true );
if ( ! is_array( $sd_config ) ) {
	fwrite( STDERR, 'harness: bad config' );
	exit( 2 );
}

define( 'ABSPATH', '/' );
define( 'STOREDASH_VERSION', '0.0.0-test' );

$GLOBALS['sd_options']   = (array) ( $sd_config['options'] ?? array() );
$GLOBALS['sd_posts']     = array();
$GLOBALS['sd_user_meta'] = array();
$_POST                   = (array) ( $sd_config['post'] ?? array() );

function get_option( $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['sd_options'] ) ? $GLOBALS['sd_options'][ $name ] : $default;
}
function add_action() {}
function __( $text, $domain = 'default' ) {
	return $text;
}
function wp_remote_post( $url, $args = array() ) {
	$GLOBALS['sd_posts'][] = array(
		'url'     => $url,
		'body'    => $args['body'] ?? '',
		'headers' => $args['headers'] ?? array(),
	);
	return array();
}
function get_site_url() {
	return 'https://shop.test';
}
function wp_generate_uuid4() {
	return 'uuid-test';
}
function current_time( $type = 'mysql', $gmt = 0 ) {
	return '2026-01-01T00:00:00+00:00';
}
function wp_json_encode( $data, $options = 0, $depth = 512 ) {
	return json_encode( $data, $options, $depth );
}
function is_email( $email ) {
	return (bool) filter_var( (string) $email, FILTER_VALIDATE_EMAIL );
}
function esc_url_raw( $url ) {
	return $url;
}
function update_user_meta( $user_id, $key, $value ) {
	$GLOBALS['sd_user_meta'][ $key ] = $value;
	return true;
}
function wc_get_order( $order ) {
	return $order;
}

class WC_Order { // phpcs:ignore
	public $id            = 501;
	public $meta          = array();
	public $saves         = 0;
	public $customer_id   = 0;
	public $billing_email = 'customer@example.com';
	public $billing_phone = '5551234';

	public function get_id() {
		return $this->id;
	}
	public function get_meta( $key, $single = true ) {
		return $this->meta[ $key ] ?? '';
	}
	public function update_meta_data( $key, $value ) {
		$this->meta[ $key ] = $value;
	}
	public function save() {
		++$this->saves;
	}
	public function get_customer_id() {
		return $this->customer_id;
	}
	public function get_billing_email() {
		return $this->billing_email;
	}
	public function get_billing_phone() {
		return $this->billing_phone;
	}
	public function get_billing_country() {
		return 'IS';
	}
	public function get_billing_first_name() {
		return 'Anna';
	}
	public function get_billing_last_name() {
		return 'Example';
	}
}

$sd_root = dirname( __DIR__, 3 );
require $sd_root . '/inc/core/class-storedash-helpers.php';
require $sd_root . '/inc/services/optin/class-optin-handler.php';

$sd_order = new WC_Order();
foreach ( (array) ( $sd_config['order'] ?? array() ) as $sd_prop => $sd_value ) {
	$sd_order->$sd_prop = $sd_value;
}

$sd_handler  = new StoreDash\Services\Optin\Opt_In_Handler();
$sd_returned = null;

switch ( (string) ( $sd_config['call'] ?? '' ) ) {
	case 'send_optin_webhook':
		$sd_returned = StoreDash\Services\Optin\Opt_In_Handler::send_optin_webhook(
			array(
				'email'  => 'shopper@example.com',
				'source' => 'signup_widget',
			)
		);
		break;
	case 'handle_order_optin':
		$sd_handler->handle_order_optin( $sd_order );
		break;
	case 'handle_order_sms_optin':
		$sd_handler->handle_order_sms_optin( $sd_order );
		break;
	default:
		fwrite( STDERR, 'harness: unknown call' );
		exit( 2 );
}

echo json_encode(
	array(
		'returned'    => $sd_returned,
		'default_url' => StoreDash\Services\Optin\Opt_In_Handler::DEFAULT_WEBHOOK_URL,
		'posts'       => $GLOBALS['sd_posts'],
		'order_meta'  => $sd_order->meta,
		'user_meta'   => $GLOBALS['sd_user_meta'],
		'saves'       => $sd_order->saves,
	)
);
