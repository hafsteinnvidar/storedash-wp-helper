<?php
/**
 * Child-process harness for the StoreDash_Activator tests.
 *
 * Loads the REAL activator next to recording stand-ins for $wpdb, dbDelta(),
 * the options API, WP-Cron, the plugin logger and WooCommerce's action queue,
 * runs activate() once and prints everything it did.
 *
 * argv[1] (JSON), all optional:
 *   options               { name: value }  Options present before the run.
 *   discount_table_exists bool    (true)   The discounts table predates this run.
 *   carts_table_missing   bool    (false)  The carts table is absent after dbDelta.
 *   carts_db_error        string  ('')     $wpdb->last_error left by the carts dbDelta.
 *   helpers_loaded        bool    (true)   StoreDash_Helpers is loaded (false = activation hook).
 *   wc_queue              bool    (true)   WooCommerce (WC_Queue) is loaded.
 *   init_done             bool    (false)  `init` already ran (true = activation hook).
 *   fire_init             bool    (false)  Run the `init` callbacks after activate().
 *
 * @package StoreDash\Tests
 */

$config = array_merge(
	array(
		'options'               => array(),
		'discount_table_exists' => true,
		'carts_table_missing'   => false,
		'carts_db_error'        => '',
		'helpers_loaded'        => true,
		'wc_queue'              => true,
		'init_done'             => false,
		'fire_init'             => false,
	),
	(array) json_decode( $argv[1], true )
);

$GLOBALS['sd'] = array(
	'config'          => $config,
	'options'         => $config['options'],
	'option_writes'   => array(),
	'option_deletes'  => array(),
	'logs'            => array(),
	'tables'          => array(),
	'cron'            => array(),
	'queue'           => array(),
	'hooks'           => array(),
	'init_done'       => $config['init_done'],
	// Action Scheduler's data store is ready from `init` priority 1 onwards.
	'scheduler_ready' => $config['init_done'],
);

// ABSPATH must hold wp-admin/includes/upgrade.php (the home of dbDelta()).
$abspath = sys_get_temp_dir() . '/sd-activator-harness-' . getmypid() . '/';
mkdir( $abspath . 'wp-admin/includes', 0777, true );
file_put_contents( $abspath . 'wp-admin/includes/upgrade.php', '<?php' );
$error_log = $abspath . 'php-error.log';
ini_set( 'log_errors', '1' );
ini_set( 'error_log', $error_log );

define( 'ABSPATH', $abspath );
define( 'DB_NAME', 'shop_db' );

function dbDelta( $sql ) {
	preg_match( '/CREATE TABLE (\S+)/', $sql, $m );
	$GLOBALS['sd']['tables'][] = $m[1];
	$is_carts                  = 'wp_woodash_carts' === $m[1];
	$GLOBALS['wpdb']->last_error = $is_carts ? $GLOBALS['sd']['config']['carts_db_error'] : '';
	return array();
}
function storedash_get_cart_table_name() {
	return 'wp_woodash_carts';
}
function get_option( $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['sd']['options'] ) ? $GLOBALS['sd']['options'][ $name ] : $default;
}
function update_option( $name, $value, $autoload = null ) {
	$GLOBALS['sd']['option_writes'][] = array( $name, $value );
	$GLOBALS['sd']['options'][ $name ] = $value;
	return true;
}
function delete_option( $name ) {
	$GLOBALS['sd']['option_deletes'][] = $name;
	unset( $GLOBALS['sd']['options'][ $name ] );
	return true;
}
function wp_next_scheduled( $hook ) {
	return false;
}
function wp_schedule_event( $timestamp, $recurrence, $hook ) {
	$GLOBALS['sd']['cron'][] = array( $recurrence, $hook );
	return true;
}
function is_wp_error( $thing ) {
	return false;
}
function __( $text ) {
	return $text;
}
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['sd']['hooks'][] = array( $hook, $priority, $callback );
}
function add_action( $hook, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['sd']['hooks'][] = array( $hook, $priority, $callback );
}
function did_action( $hook ) {
	return ( 'init' === $hook && $GLOBALS['sd']['init_done'] ) ? 1 : 0;
}

class SD_Fake_WPDB {
	public $prefix     = 'wp_';
	public $last_error = '';

	public function get_charset_collate() {
		return 'DEFAULT CHARSET=utf8mb4';
	}
	public function esc_like( $text ) {
		return addcslashes( $text, '_%\\' );
	}
	public function prepare( $query, ...$args ) {
		return vsprintf( str_replace( '%s', "'%s'", $query ), $args );
	}
	public function get_var( $query ) {
		$this->last_error = '';
		if ( false !== stripos( $query, 'SHOW TABLES LIKE' ) ) {
			return $GLOBALS['sd']['config']['carts_table_missing'] ? null : 'wp_woodash_carts';
		}
		if ( false !== stripos( $query, 'INFORMATION_SCHEMA.TABLES' ) ) {
			return $GLOBALS['sd']['config']['discount_table_exists'] ? '1' : '0';
		}
		if ( false !== stripos( $query, 'IS_NULLABLE' ) ) {
			return 'YES';
		}
		return '1'; // Every probed column / index already exists.
	}
	public function get_col( $query ) {
		$this->last_error = '';
		return array( 'id', 'cart_token', 'marketing_optin', 'converted_webhook_sent_at' );
	}
	public function query( $query ) {
		$this->last_error = '';
		return 0;
	}
}
$GLOBALS['wpdb'] = new SD_Fake_WPDB();

if ( $config['helpers_loaded'] ) {
	class StoreDash_Helpers {
		public static function log_message( $message, $level = 'error', array $context = array() ) {
			$GLOBALS['sd']['logs'][] = array( $level, $message );
		}
		public static function debug_log( $message, $context = array() ) {
			$GLOBALS['sd']['logs'][] = array( 'debug', $message );
		}
	}
}

if ( $config['wc_queue'] ) {
	class WC_Queue {
		public function cancel_all( $hook, $args = array(), $group = '' ) {
			// What as_unschedule_all_actions() does: nothing at all (bar a
			// _doing_it_wrong notice) until the data store is initialized.
			$GLOBALS['sd']['queue'][] = array(
				'hook'      => $hook,
				'cancelled' => $GLOBALS['sd']['scheduler_ready'],
			);
		}
	}
	class SD_Fake_WooCommerce {
		public function queue() {
			return new WC_Queue();
		}
	}
	function WC() {
		return new SD_Fake_WooCommerce();
	}
}

require dirname( __DIR__, 3 ) . '/inc/core/class-storedash-activator.php';

$error = null;
try {
	StoreDash_Activator::activate();

	if ( $config['fire_init'] ) {
		$callbacks = array();
		foreach ( $GLOBALS['sd']['hooks'] as $index => $hook ) {
			if ( 'init' === $hook[0] ) {
				$callbacks[] = array( $hook[1], $index, $hook[2] );
			}
		}
		sort( $callbacks );
		$GLOBALS['sd']['init_done'] = true;
		foreach ( $callbacks as $callback ) {
			if ( $callback[0] >= 1 ) {
				$GLOBALS['sd']['scheduler_ready'] = true;
			}
			call_user_func( $callback[2] );
		}
		$GLOBALS['sd']['scheduler_ready'] = true;
	}
} catch ( Throwable $e ) {
	$error = get_class( $e ) . ': ' . $e->getMessage();
}

$php_error_log = is_file( $error_log ) ? (string) file_get_contents( $error_log ) : '';
if ( is_file( $error_log ) ) {
	unlink( $error_log );
}
unlink( $abspath . 'wp-admin/includes/upgrade.php' );
rmdir( $abspath . 'wp-admin/includes' );
rmdir( $abspath . 'wp-admin' );
rmdir( $abspath );

$init_hooks = array();
foreach ( $GLOBALS['sd']['hooks'] as $hook ) {
	if ( 'init' === $hook[0] ) {
		$init_hooks[] = $hook[1];
	}
}

echo json_encode(
	array(
		'option_writes'  => $GLOBALS['sd']['option_writes'],
		'option_deletes' => $GLOBALS['sd']['option_deletes'],
		'options'        => $GLOBALS['sd']['options'],
		'logs'           => $GLOBALS['sd']['logs'],
		'tables'         => $GLOBALS['sd']['tables'],
		'cron'           => $GLOBALS['sd']['cron'],
		'queue'          => $GLOBALS['sd']['queue'],
		'init_hooks'     => $init_hooks,
		'php_error_log'  => $php_error_log,
		'error'          => $error,
	)
);
