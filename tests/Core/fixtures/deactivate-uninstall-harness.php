<?php
/**
 * Child-process harness for the deactivation / uninstall tests.
 *
 * Runs the REAL StoreDash_Deactivator::deactivate() or the REAL uninstall.php
 * next to recording stand-ins and prints what they did.
 *
 * argv[1] (JSON): { "run": "deactivate" | "uninstall", "clean_uninstall"?: bool }
 *
 * @package StoreDash\Tests
 */

define( 'ABSPATH', '/' );

$config = array_merge( array( 'clean_uninstall' => true ), (array) json_decode( $argv[1], true ) );

$GLOBALS['sd'] = array(
	'config'         => $config,
	'cron_cleared'   => array(),
	'cron_args'      => array(),
	'option_deletes' => array(),
	'option_writes'  => array(),
	'rewrite_flush'  => 0,
	'queries'        => array(),
	'cache_flush'    => 0,
);

function wp_clear_scheduled_hook( $hook, $args = array() ) {
	$GLOBALS['sd']['cron_cleared'][] = $hook;
	if ( ! empty( $args ) ) {
		$GLOBALS['sd']['cron_args'][] = $hook;
	}
	return 0;
}
function wp_unschedule_hook( $hook ) {
	$GLOBALS['sd']['cron_cleared'][] = $hook;
	return 0;
}
function wp_cache_delete() {
	return true;
}
function wp_cache_flush() {
	++$GLOBALS['sd']['cache_flush'];
	return true;
}
function flush_rewrite_rules( $hard = true ) {
	++$GLOBALS['sd']['rewrite_flush'];
}
function get_option( $name, $default = false ) {
	if ( 'storedash_clean_uninstall' === $name ) {
		return $GLOBALS['sd']['config']['clean_uninstall'];
	}
	return $default;
}
function update_option( $name, $value, $autoload = null ) {
	$GLOBALS['sd']['option_writes'][] = array( $name, $value );
	return true;
}
function delete_option( $name ) {
	$GLOBALS['sd']['option_deletes'][] = $name;
	return true;
}
function current_user_can() {
	return true;
}

class StoreDash_Helpers {
	public static function log_message() {}
	public static function debug_log() {}
}

class SD_Fake_WPDB {
	public $prefix   = 'wp_';
	public $options  = 'wp_options';
	public $usermeta = 'wp_usermeta';

	public function esc_like( $text ) {
		return addcslashes( $text, '_%\\' );
	}
	public function prepare( $query, ...$args ) {
		return vsprintf( str_replace( '%s', "'%s'", $query ), $args );
	}
	public function query( $query ) {
		$GLOBALS['sd']['queries'][] = trim( preg_replace( '/\s+/', ' ', $query ) );
		return 0;
	}
}
$GLOBALS['wpdb'] = new SD_Fake_WPDB();
$wpdb            = $GLOBALS['wpdb'];

$root = dirname( __DIR__, 3 );

if ( 'uninstall' === $config['run'] ) {
	define( 'WP_UNINSTALL_PLUGIN', 'storedash/storedash.php' );
	require $root . '/uninstall.php';
} else {
	require $root . '/inc/core/class-storedash-deactivator.php';
	StoreDash_Deactivator::deactivate();
}

echo json_encode( $GLOBALS['sd'] );
