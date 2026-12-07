<?php
/**
 * Child-process harness for Schema_Upgrade_LockTest.
 *
 * Loads the REAL StoreDash_Bootstrap, points STOREDASH_PATH at a throw-away
 * directory holding a spy activator, and runs maybe_create_tables() once
 * against a fake $wpdb that plays the MySQL side: the named lock and the
 * `storedash_db_schema_version` row as the DATABASE holds it — which, after
 * waiting for another request, differs from what this request read earlier.
 *
 * argv[1] (JSON):
 *   cached_version  string       What get_option() answers (read before any wait).
 *   db_version      string|null  What the options row holds once the lock is ours.
 *   get_lock        "1"|"0"|null|"throw"  Answer of SELECT GET_LOCK().
 *   activate_throws bool         The activator throws.
 *
 * Prints { "events": string[], "stamped": string|null, "error": string|null }.
 *
 * @package StoreDash\Tests
 */

define( 'ABSPATH', '/' );
define( 'DB_NAME', 'shop_db' );

$config = json_decode( $argv[1], true );

$GLOBALS['sd_events']  = array();
$GLOBALS['sd_stamped'] = null;
$GLOBALS['sd_config']  = $config;

// A spy activator where the bootstrap expects the real one.
$plugin_dir = sys_get_temp_dir() . '/sd-schema-harness-' . getmypid() . '/';
mkdir( $plugin_dir . 'inc/core', 0777, true );
file_put_contents(
	$plugin_dir . 'inc/core/class-storedash-activator.php',
	'<?php class StoreDash_Activator { public static function activate() { $GLOBALS["sd_events"][] = "activate"; if ( ! empty( $GLOBALS["sd_config"]["activate_throws"] ) ) { throw new RuntimeException( "activate failed" ); } } }'
);
define( 'STOREDASH_PATH', $plugin_dir );

function get_option( $name, $default = false ) {
	if ( 'storedash_db_schema_version' === $name ) {
		return $GLOBALS['sd_config']['cached_version'];
	}
	return $default;
}
function update_option( $name, $value, $autoload = null ) {
	if ( 'storedash_db_schema_version' === $name ) {
		$GLOBALS['sd_events'][] = 'stamp ' . $value;
		$GLOBALS['sd_stamped']  = $value;
	}
	return true;
}
function wp_next_scheduled() {
	return false;
}
function wp_unschedule_event() {}
function wp_clear_scheduled_hook() {}

class SD_Fake_WPDB {
	public $prefix  = 'wp_';
	public $options = 'wp_options';

	public function prepare( $query, ...$args ) {
		return vsprintf( str_replace( '%s', "'%s'", $query ), $args );
	}
	public function suppress_errors( $suppress = true ) {
		return false;
	}
	public function get_var( $query ) {
		if ( false !== strpos( $query, 'GET_LOCK' ) ) {
			$GLOBALS['sd_events'][] = 'get_lock';
			if ( 'throw' === $GLOBALS['sd_config']['get_lock'] ) {
				throw new RuntimeException( 'database drop-in does not know GET_LOCK' );
			}
			return $GLOBALS['sd_config']['get_lock'];
		}
		if ( false !== strpos( $query, 'RELEASE_LOCK' ) ) {
			$GLOBALS['sd_events'][] = 'release_lock';
			return '1';
		}
		if ( false !== strpos( $query, 'storedash_db_schema_version' ) ) {
			$GLOBALS['sd_events'][] = 'read_db_version';
			return $GLOBALS['sd_config']['db_version'];
		}
		return null;
	}
	public function query( $query ) {
		return true;
	}
}
$GLOBALS['wpdb'] = new SD_Fake_WPDB();

require dirname( __DIR__, 3 ) . '/inc/core/class-storedash-bootstrap.php';

$method = new ReflectionMethod( StoreDash_Bootstrap::class, 'maybe_create_tables' );
if ( PHP_VERSION_ID < 80100 ) {
	$method->setAccessible( true );
}

$error = null;
try {
	$method->invoke( StoreDash_Bootstrap::instance() );
} catch ( Throwable $e ) {
	$error = $e->getMessage();
}

unlink( $plugin_dir . 'inc/core/class-storedash-activator.php' );
rmdir( $plugin_dir . 'inc/core' );
rmdir( $plugin_dir . 'inc' );
rmdir( $plugin_dir );

echo json_encode(
	array(
		'events'  => $GLOBALS['sd_events'],
		'stamped' => $GLOBALS['sd_stamped'],
		'error'   => $error,
	)
);
