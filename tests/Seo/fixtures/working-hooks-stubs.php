<?php
/**
 * Working add_action() / do_action() for Sitemap_Cache_Meta_WritesTest.
 *
 * The shared stubs make add_action() a no-op, so no suite can prove that an
 * action one class fires reaches the listener another class registered. This
 * file must be required BEFORE seo-stubs.php, and only from inside a test
 * that runs in its own PHP process (`@runTestsInSeparateProcesses`), so the
 * override cannot leak into the other suites.
 *
 * `$GLOBALS['__hooks']`  hook => callbacks registered with add_action()
 * `$GLOBALS['__fired']`  every do_action() hook name, in order
 *
 * @package StoreDash\Tests\Seo
 */

$GLOBALS['__hooks'] = array();
$GLOBALS['__fired'] = array();

if ( ! function_exists( 'add_action' ) ) {
	function add_action( $hook = '', $callback = null, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['__hooks'][ $hook ][] = $callback;
	}
}

if ( ! function_exists( 'do_action' ) ) {
	function do_action( $hook, ...$args ) {
		$GLOBALS['__fired'][] = $hook;
		$callbacks            = isset( $GLOBALS['__hooks'][ $hook ] ) ? $GLOBALS['__hooks'][ $hook ] : array();
		foreach ( $callbacks as $callback ) {
			call_user_func_array( $callback, $args );
		}
	}
}
