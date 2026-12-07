<?php
/**
 * Loads the waitlist and signup asset registrars next to the enquiry one.
 * Not a test file.
 *
 * ONLY ever required from inside a test that runs in its own PHP process
 * (`@runInSeparateProcess`): it defines WordPress doubles in the
 * `StoreDash\Services\Waitlist` and `StoreDash\Services\Optin` namespaces,
 * which would shadow the stubs the Waitlist and Optin suites rely on if it
 * were loaded into the shared test process.
 *
 * @package StoreDash\Tests\Widgets
 */

namespace StoreDash\Services\Waitlist {

	function add_action( $hook, $callback = null, $priority = 10, $args = 1 ) {
		$GLOBALS['__enquiry']['hooks'][] = array( $hook, $callback, $priority );
		return true;
	}

	function add_shortcode( $tag, $callback ) {
		return true;
	}

	function wp_style_is( $handle, $status = 'enqueued' ) {
		return \Enquiry_Test_Env::asset_is( 'styles', $handle, $status );
	}

	function wp_script_is( $handle, $status = 'enqueued' ) {
		return \Enquiry_Test_Env::asset_is( 'scripts', $handle, $status );
	}

	function wp_register_style( $handle, $src = '', $deps = array(), $ver = false, $media = 'all' ) {
		return \Enquiry_Test_Env::register_asset( 'styles', $handle, $src, $ver, null );
	}

	function wp_register_script( $handle, $src = '', $deps = array(), $ver = false, $args = array() ) {
		return \Enquiry_Test_Env::register_asset( 'scripts', $handle, $src, $ver, $args );
	}

	function wp_localize_script( $handle, $object_name, $l10n ) {
		return \Enquiry_Test_Env::localize_script( $handle, $object_name, $l10n );
	}

	function admin_url( $path = '' ) {
		return 'https://shop.test/wp-admin/' . $path;
	}

	function wp_create_nonce( $action = -1 ) {
		return 'nonce-' . $action;
	}
}

namespace StoreDash\Services\Optin {

	function add_action( $hook, $callback = null, $priority = 10, $args = 1 ) {
		$GLOBALS['__enquiry']['hooks'][] = array( $hook, $callback, $priority );
		return true;
	}

	function add_shortcode( $tag, $callback ) {
		return true;
	}

	function wp_style_is( $handle, $status = 'enqueued' ) {
		return \Enquiry_Test_Env::asset_is( 'styles', $handle, $status );
	}

	function wp_script_is( $handle, $status = 'enqueued' ) {
		return \Enquiry_Test_Env::asset_is( 'scripts', $handle, $status );
	}

	function wp_register_style( $handle, $src = '', $deps = array(), $ver = false, $media = 'all' ) {
		return \Enquiry_Test_Env::register_asset( 'styles', $handle, $src, $ver, null );
	}

	function wp_register_script( $handle, $src = '', $deps = array(), $ver = false, $args = array() ) {
		return \Enquiry_Test_Env::register_asset( 'scripts', $handle, $src, $ver, $args );
	}

	function wp_localize_script( $handle, $object_name, $l10n ) {
		return \Enquiry_Test_Env::localize_script( $handle, $object_name, $l10n );
	}

	function admin_url( $path = '' ) {
		return 'https://shop.test/wp-admin/' . $path;
	}

	function wp_create_nonce( $action = -1 ) {
		return 'nonce-' . $action;
	}
}

namespace {

	// Each of the two registrar files instantiates itself on load, which only
	// records hooks.
	require_once dirname( __DIR__, 2 ) . '/inc/services/waitlist/class-waitlist-config.php';
	require_once dirname( __DIR__, 2 ) . '/inc/services/waitlist/class-waitlist-placement.php';
	require_once dirname( __DIR__, 2 ) . '/inc/services/optin/class-signup-shortcode.php';
}
