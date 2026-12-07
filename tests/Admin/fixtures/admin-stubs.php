<?php
/**
 * WordPress stubs for the wp-admin Storedash page suites (tests/Admin).
 *
 * NOT part of the shared stubs on purpose: this file defines a working hook
 * system (add_action / do_action / did_action), the REST server bootstrap,
 * HTTP, kses and AJAX doubles — global functions that other suites stub
 * differently or probe with function_exists(). Only require it from inside a
 * test that runs in its own PHP process (`@runTestsInSeparateProcesses`,
 * `@preserveGlobalState disabled`); Admin_Test_Case::setUp() does that.
 *
 * Everything reads `$GLOBALS['__admin']` (reset by Admin_Test_Case::setUp()).
 *
 * Stubs are function_exists()-guarded so the ones tests/bootstrap.php already
 * owns (get_option, __, wp_json_encode, is_wp_error, current_time, …) win.
 *
 * @package StoreDash\Tests\Admin
 */

if ( ! defined( 'STOREDASH_VERSION' ) ) {
	define( 'STOREDASH_VERSION', '0.0.0-test' );
}
if ( ! defined( 'STOREDASH_URL' ) ) {
	define( 'STOREDASH_URL', 'https://shop.test/wp-content/plugins/storedash/' );
}
if ( ! defined( 'STOREDASH_PATH' ) ) {
	define( 'STOREDASH_PATH', dirname( __DIR__, 3 ) . '/' );
}
if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
	define( 'WP_PLUGIN_DIR', '/var/www/wp-content/plugins' );
}
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

/**
 * Thrown by the wp_send_json_*() doubles: the real functions print JSON and
 * die, so nothing after them runs.
 */
class Admin_Test_Json_Response extends Exception {

	/** @var bool */
	public $success;

	/** @var mixed */
	public $data;

	public function __construct( $success, $data ) {
		parent::__construct( $success ? 'wp_send_json_success' : 'wp_send_json_error' );
		$this->success = $success;
		$this->data    = $data;
	}
}

/**
 * Just enough of WP_REST_Server for route enumeration.
 */
class Admin_Test_REST_Server {

	/** @var array route => handlers */
	private $routes = array();

	public function register_route( $route_namespace, $route, $args ) {
		$this->routes[ $route ][] = $args;
	}

	public function get_routes() {
		return $this->routes;
	}
}

/**
 * $wpdb double: answers the three statements the database diagnostic runs
 * and logs every query.
 */
class Admin_Test_Wpdb {

	public $prefix  = 'wp_';
	public $dbname  = 'shop';
	public $charset = 'utf8mb4';
	public $collate = 'utf8mb4_unicode_ci';

	/** @var array table name => exact row count; a missing name = missing table. */
	public $tables = array();

	/**
	 * Names SHOW TABLE STATUS lists. Null = every table in $tables; false = the
	 * statement fails (wpdb::get_results() then returns an empty array for
	 * ARRAY_A output).
	 *
	 * @var array|null|false
	 */
	public $status_names = null;

	/** @var array InnoDB's ESTIMATED row counts (the `Rows` column), by table. */
	public $estimated_rows = array();

	/** @var string[] Every SQL statement run, in order. */
	public $queries = array();

	public function db_version() {
		return '8.0.36';
	}

	public function prepare( $query, ...$args ) {
		$query = str_replace( '%s', "'%s'", $query );
		return vsprintf( $query, $args );
	}

	public function get_results( $query, $output = 'OBJECT' ) {
		$this->queries[] = $query;
		if ( 'SHOW TABLE STATUS' !== $query || false === $this->status_names ) {
			return array();
		}
		$names = null === $this->status_names ? array_keys( $this->tables ) : $this->status_names;
		$rows  = array();
		foreach ( $names as $name ) {
			$rows[] = array(
				'Name'         => $name,
				'Rows'         => isset( $this->estimated_rows[ $name ] ) ? $this->estimated_rows[ $name ] : 0,
				'Data_length'  => 16384,
				'Index_length' => 16384,
			);
		}
		return $rows;
	}

	public function get_var( $query ) {
		$this->queries[] = $query;
		if ( preg_match( "/^SHOW TABLES LIKE '(.+)'$/", $query, $m ) ) {
			return array_key_exists( $m[1], $this->tables ) ? $m[1] : null;
		}
		if ( preg_match( '/^SELECT COUNT\(\*\) FROM `(.+)`$/', $query, $m ) ) {
			return array_key_exists( $m[1], $this->tables ) ? (string) $this->tables[ $m[1] ] : null;
		}
		return null;
	}

	/** Statements matching a prefix, e.g. 'SHOW TABLES LIKE'. */
	public function queries_starting_with( $prefix ) {
		return array_values(
			array_filter(
				$this->queries,
				static function ( $query ) use ( $prefix ) {
					return 0 === strpos( $query, $prefix );
				}
			)
		);
	}
}

// ---------------------------------------------------------------------------
// Hooks — a real (minimal) implementation, so nested / repeated firing of an
// action is observable exactly as in WordPress.
// ---------------------------------------------------------------------------

if ( ! function_exists( 'add_action' ) ) {
	function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['__admin']['hooks'][ $hook ][] = $callback;
		return true;
	}
}

if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
		return add_action( $hook, $callback, $priority, $accepted_args );
	}
}

if ( ! function_exists( 'did_action' ) ) {
	function did_action( $hook ) {
		$count = 0;
		foreach ( $GLOBALS['__admin']['fired'] as $fired ) {
			if ( $fired['hook'] === $hook ) {
				++$count;
			}
		}
		return $count;
	}
}

if ( ! function_exists( 'do_action' ) ) {
	function do_action( $hook, ...$args ) {
		$GLOBALS['__admin']['fired'][] = array(
			'hook' => $hook,
			'args' => $args,
		);
		// Core: an action fired with no argument hands callbacks ''.
		if ( empty( $args ) ) {
			$args[] = '';
		}
		$callbacks = isset( $GLOBALS['__admin']['hooks'][ $hook ] ) ? $GLOBALS['__admin']['hooks'][ $hook ] : array();
		foreach ( $callbacks as $callback ) {
			call_user_func_array( $callback, $args );
		}
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value ) {
		if ( array_key_exists( $hook, $GLOBALS['__admin']['filters'] ) ) {
			return $GLOBALS['__admin']['filters'][ $hook ];
		}
		return $value;
	}
}

// ---------------------------------------------------------------------------
// REST bootstrap — mirrors wp-includes/rest-api.php: the server is created on
// first use and `rest_api_init` fires once, with the server as its argument.
// ---------------------------------------------------------------------------

if ( ! function_exists( 'rest_get_server' ) ) {
	function rest_get_server() {
		global $wp_rest_server;
		if ( empty( $wp_rest_server ) ) {
			$wp_rest_server = new Admin_Test_REST_Server();
			do_action( 'rest_api_init', $wp_rest_server );
		}
		return $wp_rest_server;
	}
}

if ( ! function_exists( 'register_rest_route' ) ) {
	function register_rest_route( $route_namespace, $route, $args = array(), $override = false ) {
		$route_namespace = trim( $route_namespace, '/' );
		rest_get_server()->register_route( $route_namespace, '/' . $route_namespace . '/' . ltrim( $route, '/' ), $args );
		return true;
	}
}

if ( ! function_exists( 'get_rest_url' ) ) {
	function get_rest_url() {
		return 'https://shop.test/wp-json/';
	}
}

// ---------------------------------------------------------------------------
// AJAX + capability doubles.
// ---------------------------------------------------------------------------

if ( ! function_exists( 'check_ajax_referer' ) ) {
	function check_ajax_referer( $action = -1, $query_arg = false, $stop = true ) {
		return $GLOBALS['__admin']['nonce_ok'] ? 1 : false;
	}
}

if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( $capability ) {
		return in_array( $capability, $GLOBALS['__admin']['caps'], true );
	}
}

if ( ! function_exists( 'wp_send_json_success' ) ) {
	function wp_send_json_success( $data = null, $status_code = null ) {
		throw new Admin_Test_Json_Response( true, $data );
	}
}

if ( ! function_exists( 'wp_send_json_error' ) ) {
	function wp_send_json_error( $data = null, $status_code = null ) {
		throw new Admin_Test_Json_Response( false, $data );
	}
}

// ---------------------------------------------------------------------------
// HTTP doubles — nothing leaves the test process.
// ---------------------------------------------------------------------------

if ( ! function_exists( 'wp_remote_post' ) ) {
	function wp_remote_post( $url, $args = array() ) {
		$GLOBALS['__admin']['http_posts'][] = array(
			'url'  => $url,
			'args' => $args,
		);
		return $GLOBALS['__admin']['http_response'];
	}
}

if ( ! function_exists( 'wp_remote_get' ) ) {
	function wp_remote_get( $url, $args = array() ) {
		$GLOBALS['__admin']['http_gets'][] = array(
			'url'  => $url,
			'args' => $args,
		);
		return $GLOBALS['__admin']['http_response'];
	}
}

if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	function wp_remote_retrieve_response_code( $response ) {
		return is_array( $response ) && isset( $response['response']['code'] ) ? $response['response']['code'] : '';
	}
}

// ---------------------------------------------------------------------------
// Escaping + kses.
// ---------------------------------------------------------------------------

if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $url ) {
		return (string) $url;
	}
}

if ( ! function_exists( 'esc_js' ) ) {
	function esc_js( $text ) {
		return addslashes( (string) $text );
	}
}

if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( $text, $domain = 'default' ) {
		return esc_html( $text );
	}
}

if ( ! function_exists( 'esc_html_e' ) ) {
	function esc_html_e( $text, $domain = 'default' ) {
		echo esc_html( $text ); // phpcs:ignore
	}
}

if ( ! function_exists( 'wp_kses' ) ) {
	/**
	 * Small stand-in for wp_kses(): drops every element that is not a key of
	 * $allowed_html (keeping its text) and every attribute the element does
	 * not allow. Attribute names are matched in lowercase, as core does.
	 */
	function wp_kses( $content, $allowed_html, $allowed_protocols = array() ) {
		return preg_replace_callback(
			'#<(/?)([a-zA-Z][a-zA-Z0-9]*)([^>]*)>#',
			static function ( $m ) use ( $allowed_html ) {
				$element = strtolower( $m[2] );
				if ( ! isset( $allowed_html[ $element ] ) ) {
					return '';
				}
				if ( '/' === $m[1] ) {
					return '</' . $m[2] . '>';
				}
				$allowed_attr = is_array( $allowed_html[ $element ] ) ? $allowed_html[ $element ] : array();
				$kept         = '';
				preg_match_all( '#([a-zA-Z_:][-a-zA-Z0-9_:.]*)\s*=\s*"([^"]*)"#', $m[3], $attrs, PREG_SET_ORDER );
				foreach ( $attrs as $attr ) {
					if ( ! empty( $allowed_attr[ strtolower( $attr[1] ) ] ) ) {
						$kept .= ' ' . $attr[1] . '="' . $attr[2] . '"';
					}
				}
				return '<' . $m[2] . $kept . '>';
			},
			(string) $content
		);
	}
}

if ( ! function_exists( 'wp_kses_post' ) ) {
	/**
	 * wp_kses() with (a slice of) WordPress's 'post' allow-list. Like the real
	 * list, it has no <svg>, <path>, <polyline>, <rect>, <line> or <circle>:
	 * wp_kses_post() on inline SVG returns an empty string (checked against
	 * wp-includes/kses.php).
	 */
	function wp_kses_post( $content ) {
		return wp_kses(
			$content,
			array(
				'a'      => array(
					'href'  => true,
					'class' => true,
				),
				'span'   => array( 'class' => true ),
				'strong' => array(),
				'em'     => array(),
				'p'      => array( 'class' => true ),
				'br'     => array(),
			)
		);
	}
}

if ( ! function_exists( 'wp_parse_args' ) ) {
	function wp_parse_args( $args, $defaults = array() ) {
		return array_merge( $defaults, (array) $args );
	}
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( $text ) {
		return trim( (string) $text );
	}
}

if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( $value ) {
		return $value;
	}
}

if ( ! function_exists( 'sanitize_title' ) ) {
	function sanitize_title( $title ) {
		return trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $title ) ), '-' );
	}
}

if ( ! function_exists( 'number_format_i18n' ) ) {
	function number_format_i18n( $number, $decimals = 0 ) {
		return number_format( (float) $number, $decimals );
	}
}

// ---------------------------------------------------------------------------
// Script / style registration.
// ---------------------------------------------------------------------------

if ( ! function_exists( 'wp_register_style' ) ) {
	function wp_register_style( $handle, $src = '', $deps = array(), $ver = false, $media = 'all' ) {
		return true;
	}
}

if ( ! function_exists( 'wp_register_script' ) ) {
	function wp_register_script( $handle, $src = '', $deps = array(), $ver = false, $args = array() ) {
		return true;
	}
}

if ( ! function_exists( 'wp_enqueue_style' ) ) {
	function wp_enqueue_style( $handle ) {
		$GLOBALS['__admin']['enqueued'][] = 'style:' . $handle;
	}
}

if ( ! function_exists( 'wp_enqueue_script' ) ) {
	function wp_enqueue_script( $handle ) {
		$GLOBALS['__admin']['enqueued'][] = 'script:' . $handle;
	}
}

if ( ! function_exists( 'wp_localize_script' ) ) {
	function wp_localize_script( $handle, $object_name, $l10n ) {
		$GLOBALS['__admin']['localized'][ $handle ][ $object_name ] = $l10n;
		return true;
	}
}

if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( $path = '' ) {
		return 'https://shop.test/wp-admin/' . ltrim( $path, '/' );
	}
}

if ( ! function_exists( 'wp_create_nonce' ) ) {
	function wp_create_nonce( $action = -1 ) {
		return 'nonce-for-' . $action;
	}
}

// ---------------------------------------------------------------------------
// Site facts the system-info collectors read.
// ---------------------------------------------------------------------------

if ( ! function_exists( 'storedash_get_cart_table_name' ) ) {
	function storedash_get_cart_table_name() {
		return $GLOBALS['__admin']['cart_table'];
	}
}

if ( ! function_exists( 'wp_get_theme' ) ) {
	function wp_get_theme() {
		return new class() {
			public function get( $header ) {
				return 'Test ' . $header;
			}
		};
	}
}

if ( ! function_exists( 'get_plugin_data' ) ) {
	function get_plugin_data( $plugin_file ) {
		return array(
			'Name'    => basename( $plugin_file, '.php' ),
			'Version' => '1.0.0',
		);
	}
}

if ( ! function_exists( 'get_bloginfo' ) ) {
	function get_bloginfo( $show = '' ) {
		return '6.8';
	}
}

if ( ! function_exists( 'get_site_url' ) ) {
	function get_site_url() {
		return 'https://shop.test';
	}
}

if ( ! function_exists( 'get_home_url' ) ) {
	function get_home_url() {
		return 'https://shop.test';
	}
}

if ( ! function_exists( 'is_multisite' ) ) {
	function is_multisite() {
		return false;
	}
}

if ( ! function_exists( 'get_locale' ) ) {
	function get_locale() {
		return 'en_US';
	}
}

if ( ! function_exists( 'wp_using_ext_object_cache' ) ) {
	function wp_using_ext_object_cache() {
		return false;
	}
}

if ( ! function_exists( 'wp_upload_dir' ) ) {
	function wp_upload_dir() {
		return array( 'basedir' => sys_get_temp_dir() );
	}
}

if ( ! function_exists( 'wp_is_writable' ) ) {
	function wp_is_writable( $path ) {
		return true;
	}
}

if ( ! function_exists( 'get_theme_root' ) ) {
	function get_theme_root() {
		return sys_get_temp_dir();
	}
}

// The plugin's cart-tracking switch, read by get_storedash_info().
if ( ! class_exists( 'StoreDash\Carts\Services\Cart_Tracking', false ) ) {
	class Admin_Test_Cart_Tracking {
		public static function cart_tracking_enabled() {
			return true;
		}
	}
	class_alias( 'Admin_Test_Cart_Tracking', 'StoreDash\Carts\Services\Cart_Tracking' );
}
