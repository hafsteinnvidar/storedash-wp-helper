<?php
/**
 * Stubs + class loading for the standalone enquiry suites. Not a test file:
 * loaded via require_once.
 *
 * The enquiry classes live in the `StoreDash\Services\Enquiry` namespace, so
 * every WordPress / WooCommerce function they call is stubbed IN that
 * namespace: PHP resolves an unqualified call to the namespaced function
 * first, which keeps these doubles independent of whatever global stubs
 * another suite loaded earlier. Per-test state lives in `$GLOBALS['__enquiry']`
 * and is reset by `Enquiry_Test_Env::reset()`.
 *
 * Deliberately NOT stubbed here, so one shared store is used throughout:
 * `get_option()` / `update_option()` / `current_time()` / `wp_json_encode()` /
 * `__()` / `is_wp_error()` and the fully-qualified `\wc_get_product()` all
 * come from tests/bootstrap.php.
 *
 * @package StoreDash\Tests\Enquiry
 */

namespace StoreDash\Services\Enquiry {

	/**
	 * What `wp_send_json_success()` / `wp_send_json_error()` would have sent.
	 *
	 * Thrown, because the real functions end the request. An \Error rather than
	 * an \Exception on purpose: the handler wraps its body in
	 * `catch ( \Exception $e )`, which must not swallow the "request ended"
	 * signal and answer a second time.
	 */
	class Enquiry_Test_Json_Response extends \Error {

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

	// ---------------------------------------------------------------- clock.

	/**
	 * The enquiry classes' clock. Tests pin it through
	 * `$GLOBALS['__enquiry']['now']` so stamp ages are exact, not racy.
	 */
	function time() {
		return isset( $GLOBALS['__enquiry']['now'] ) ? (int) $GLOBALS['__enquiry']['now'] : \time();
	}

	// ---------------------------------------------------------------- hooks.

	function add_action( $hook, $callback = null, $priority = 10, $args = 1 ) {
		$GLOBALS['__enquiry']['hooks'][] = array( $hook, $callback, $priority );
		return true;
	}

	function add_filter( $hook, $callback = null, $priority = 10, $args = 1 ) {
		$GLOBALS['__enquiry']['hooks'][] = array( $hook, $callback, $priority );
		return true;
	}

	function remove_filter( $hook, $callback = null, $priority = 10 ) {
		return true;
	}

	function add_shortcode( $tag, $callback ) {
		return true;
	}

	function apply_filters( $hook, $value ) {
		return array_key_exists( $hook, $GLOBALS['__enquiry']['filters'] )
			? $GLOBALS['__enquiry']['filters'][ $hook ]
			: $value;
	}

	function did_action( $hook ) {
		return 0;
	}

	// ----------------------------------------------------------- sanitizers.

	function absint( $value ) {
		return abs( (int) $value );
	}

	function sanitize_key( $key ) {
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
	}

	function wp_unslash( $value ) {
		return is_string( $value ) ? stripslashes( $value ) : $value;
	}

	function sanitize_text_field( $text ) {
		$text = strip_tags( (string) $text );
		$text = preg_replace( '/[\r\n\t ]+/', ' ', $text );

		return trim( (string) $text );
	}

	function sanitize_textarea_field( $text ) {
		return trim( strip_tags( (string) $text ) );
	}

	/**
	 * Same rules as WordPress core's sanitize_email(): no upper length limit,
	 * which is the property the field-length tests depend on.
	 */
	function sanitize_email( $email ) {
		$email = (string) $email;

		if ( strlen( $email ) < 6 || false === strpos( $email, '@', 1 ) ) {
			return '';
		}

		list( $local, $domain ) = explode( '@', $email, 2 );

		$local = preg_replace( '/[^a-zA-Z0-9!#$%&\'*+\/=?^_`{|}~\.-]/', '', $local );
		if ( '' === $local ) {
			return '';
		}

		$domain = trim( preg_replace( '/\.{2,}/', '', $domain ), " \t\n\r\0\x0B." );
		if ( '' === $domain ) {
			return '';
		}

		$subs = explode( '.', $domain );
		if ( 2 > count( $subs ) ) {
			return '';
		}

		$clean = array();
		foreach ( $subs as $sub ) {
			$sub = preg_replace( '/[^a-z0-9-]+/i', '', trim( $sub, " \t\n\r\0\x0B-" ) );
			if ( '' !== $sub ) {
				$clean[] = $sub;
			}
		}

		if ( 2 > count( $clean ) ) {
			return '';
		}

		return $local . '@' . implode( '.', $clean );
	}

	function is_email( $email ) {
		$email = (string) $email;

		return ( '' !== $email && sanitize_email( $email ) === $email ) ? $email : false;
	}

	function esc_attr( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}

	function esc_html( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}

	// -------------------------------------------------------- nonces + AJAX.

	function wp_create_nonce( $action = -1 ) {
		return 'nonce-' . $action;
	}

	function wp_hash( $data, $scheme = 'auth' ) {
		return hash_hmac( 'md5', (string) $data, 'enquiry-test-salt|' . $scheme );
	}

	/**
	 * Same lookup order as WordPress core's check_ajax_referer(): the named
	 * request key when one is given, else `_ajax_nonce`, else `_wpnonce`.
	 */
	function check_ajax_referer( $action = -1, $query_arg = false, $stop = true ) {
		$GLOBALS['__enquiry']['referer_checks'][] = array( $action, $query_arg, $stop );

		$nonce = '';
		if ( $query_arg && isset( $_REQUEST[ $query_arg ] ) ) {
			$nonce = $_REQUEST[ $query_arg ];
		} elseif ( isset( $_REQUEST['_ajax_nonce'] ) ) {
			$nonce = $_REQUEST['_ajax_nonce'];
		} elseif ( isset( $_REQUEST['_wpnonce'] ) ) {
			$nonce = $_REQUEST['_wpnonce'];
		}

		return wp_create_nonce( $action ) === $nonce ? 1 : false;
	}

	/**
	 * Same output shape as WordPress core's wp_nonce_field() with its default
	 * `$referer = true`: the nonce input plus the `_wp_http_referer` input.
	 *
	 * The enquiry forms no longer call it. It stays so that a re-introduced
	 * call shows up as a failing "no unused nonce field" assertion instead of
	 * an undefined-function fatal.
	 */
	function wp_nonce_field( $action = -1, $name = '_wpnonce', $referer = true, $display = true ) {
		$html = '<input type="hidden" id="' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( wp_create_nonce( $action ) ) . '" />';
		if ( $referer ) {
			$html .= '<input type="hidden" name="_wp_http_referer" value="/product/test/" />';
		}

		if ( $display ) {
			echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}

		return $html;
	}

	function wp_send_json_success( $data = null, $status = null ) {
		throw new Enquiry_Test_Json_Response( true, $data, $status );
	}

	function wp_send_json_error( $data = null, $status = null ) {
		throw new Enquiry_Test_Json_Response( false, $data, $status );
	}

	function get_current_user_id() {
		return 0;
	}

	function current_user_can( $capability ) {
		return true;
	}

	// ----------------------------------------------------------- transients.

	function get_transient( $key ) {
		return array_key_exists( $key, $GLOBALS['__enquiry']['transients'] )
			? $GLOBALS['__enquiry']['transients'][ $key ]
			: false;
	}

	function set_transient( $key, $value, $expiration = 0 ) {
		$GLOBALS['__enquiry']['transients'][ $key ] = $value;
		return true;
	}

	function delete_transient( $key ) {
		unset( $GLOBALS['__enquiry']['transients'][ $key ] );
		return true;
	}

	// ----------------------------------------------------------------- HTTP.

	function get_site_url() {
		return 'https://shop.test';
	}

	function admin_url( $path = '' ) {
		return 'https://shop.test/wp-admin/' . $path;
	}

	function wp_generate_uuid4() {
		return '00000000-0000-4000-8000-000000000000';
	}

	function wp_remote_post( $url, $args = array() ) {
		$GLOBALS['__enquiry']['remote_posts'][] = array(
			'url'  => $url,
			'args' => $args,
		);

		return array(
			'response' => array( 'code' => 200 ),
			'body'     => '',
		);
	}

	function wp_remote_get( $url, $args = array() ) {
		$GLOBALS['__enquiry']['remote_gets'][] = $url;

		return $GLOBALS['__enquiry']['remote_get_response'];
	}

	function wp_remote_retrieve_response_code( $response ) {
		return is_array( $response ) ? ( $response['response']['code'] ?? '' ) : '';
	}

	function wp_remote_retrieve_body( $response ) {
		return is_array( $response ) ? ( $response['body'] ?? '' ) : '';
	}

	function add_query_arg( $key, $value, $url ) {
		return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . $key . '=' . $value;
	}

	function get_permalink( $post_id ) {
		return 'https://shop.test/product/' . (int) $post_id . '/';
	}

	function rest_ensure_response( $response ) {
		return $response;
	}

	function register_rest_route( $namespace, $route, $args = array() ) {
		return true;
	}

	// ------------------------------------------------------------ taxonomy.

	function taxonomy_exists( $taxonomy ) {
		return in_array( $taxonomy, $GLOBALS['__enquiry']['taxonomies'], true );
	}

	function is_taxonomy_hierarchical( $taxonomy ) {
		return in_array( $taxonomy, $GLOBALS['__enquiry']['hierarchical'], true );
	}

	// Like get_term_children(): ALL descendants, not just direct children.
	function get_term_children( $term_id, $taxonomy ) {
		return $GLOBALS['__enquiry']['term_children'][ $taxonomy ][ $term_id ] ?? array();
	}

	// Like has_term() with a list of term IDs: true when the product carries
	// any of them in that taxonomy. Every call is recorded.
	function has_term( $terms, $taxonomy, $post_id ) {
		$GLOBALS['__enquiry']['has_term_calls'][] = array( $terms, $taxonomy, $post_id );

		$assigned = $GLOBALS['__enquiry']['product_terms'][ $post_id ][ $taxonomy ] ?? array();

		return array() !== array_intersect( (array) $terms, $assigned );
	}

	// ------------------------------------------------- script/style registry.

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

	function wp_enqueue_style( $handle ) {
		$GLOBALS['__enquiry']['enqueued']['styles'][] = $handle;
	}

	function wp_enqueue_script( $handle ) {
		$GLOBALS['__enquiry']['enqueued']['scripts'][] = $handle;
	}
}

namespace {

	foreach (
		array(
			'MINUTE_IN_SECONDS' => 60,
			'HOUR_IN_SECONDS'   => 3600,
			'DAY_IN_SECONDS'    => 86400,
		) as $enquiry_test_constant => $enquiry_test_value
	) {
		if ( ! defined( $enquiry_test_constant ) ) {
			define( $enquiry_test_constant, $enquiry_test_value );
		}
	}
	unset( $enquiry_test_constant, $enquiry_test_value );

	if ( ! defined( 'STOREDASH_URL' ) ) {
		define( 'STOREDASH_URL', 'https://shop.test/wp-content/plugins/storedash/' );
	}

	if ( ! defined( 'STOREDASH_VERSION' ) ) {
		define( 'STOREDASH_VERSION', '0.0.0-test' );
	}

	/**
	 * Product double with the two getters the enquiry handler reads on top of
	 * the shared WC_Product stub.
	 */
	class Enquiry_Test_Product extends WC_Product {

		/** @var string */
		public $enquiry_sku = 'SKU-1';
		/** @var string */
		public $enquiry_name = 'Test product';

		public function get_sku() {
			return $this->enquiry_sku;
		}

		public function get_name() {
			return $this->enquiry_name;
		}
	}

	/**
	 * Just enough of wpdb for the enquiry classes.
	 *
	 * insert() reproduces the one wpdb behaviour the handler depends on:
	 * `wpdb::process_fields()` truncates a string to its column's length
	 * (counted in CHARACTERS for a VARCHAR on a utf8/utf8mb4 table), sees that
	 * the value changed, and makes insert() return false without running any
	 * SQL. The column lengths are read from the plugin's real CREATE TABLE.
	 */
	class Enquiry_Test_Wpdb {

		/** @var string */
		public $prefix = 'wp_';
		/** @var string */
		public $posts = 'wp_posts';
		/** @var int */
		public $insert_id = 0;
		/** @var string */
		public $last_error = '';
		/** @var array<int,array{table:string,data:array}> */
		public $inserts = array();
		/** @var array */
		public $col_result = array();
		/** @var array<string,int> */
		public $varchar_lengths = array();
		/** @var string Non-empty = the next insert() fails with this error. */
		public $fail_insert_with = '';

		public function __construct() {
			$this->varchar_lengths = Enquiry_Test_Env::enquiry_table_varchar_lengths();
		}

		public function insert( $table, $data ) {
			if ( '' !== $this->fail_insert_with ) {
				$this->last_error = $this->fail_insert_with;

				return false;
			}

			foreach ( $data as $column => $value ) {
				if ( ! is_string( $value ) || ! isset( $this->varchar_lengths[ $column ] ) ) {
					continue;
				}

				if ( mb_strlen( $value, 'UTF-8' ) > $this->varchar_lengths[ $column ] ) {
					$this->last_error = 'WordPress database error: Processing the value for the following field failed: ' . $column . '. The supplied value may be too long or contains invalid data.';

					return false;
				}
			}

			$this->inserts[] = array(
				'table' => $table,
				'data'  => $data,
			);
			++$this->insert_id;

			return 1;
		}

		public function prepare( $query, ...$args ) {
			return $query;
		}

		public function get_col( $query ) {
			return $this->col_result;
		}
	}

	/**
	 * Shared state + helpers for the enquiry suites.
	 */
	class Enquiry_Test_Env {

		/** @var array|null Globals swapped out for the duration of a test. */
		private static $saved = null;

		/**
		 * Fresh state for one test. Call from setUp(); pair with restore().
		 */
		public static function reset(): void {
			if ( null === self::$saved ) {
				self::$saved = array(
					'options'  => $GLOBALS['__seo_options'] ?? array(),
					'products' => $GLOBALS['__test_products'] ?? array(),
					'wpdb'     => $GLOBALS['wpdb'] ?? null,
					'post'     => $_POST,
					'request'  => $_REQUEST,
				);
			}

			$GLOBALS['__seo_options']   = array();
			$GLOBALS['__test_products'] = array();
			$GLOBALS['wpdb']            = new Enquiry_Test_Wpdb();
			$_POST                      = array();
			$_REQUEST                   = array();

			$GLOBALS['__enquiry'] = array(
				'now'                 => 1800000000,
				'hooks'               => array(),
				'filters'             => array(),
				'referer_checks'      => array(),
				'transients'          => array(),
				'remote_posts'        => array(),
				'remote_gets'         => array(),
				'remote_get_response' => array(
					'response' => array( 'code' => 200 ),
					'body'     => '',
				),
				'taxonomies'          => array( 'product_cat', 'product_tag', 'product_brand' ),
				'hierarchical'        => array( 'product_cat' ),
				'term_children'       => array(),
				'product_terms'       => array(),
				'has_term_calls'      => array(),
				'assets'              => array(
					'styles'  => array(),
					'scripts' => array(),
				),
				'register_calls'      => array(),
				'localize_calls'      => array(),
				'enqueued'            => array(
					'styles'  => array(),
					'scripts' => array(),
				),
			);

			\StoreDash_Helpers::$logs = array();

			if ( class_exists( '\StoreDash\Services\Enquiry\Enquiry_Config', false ) ) {
				\StoreDash\Services\Enquiry\Enquiry_Config::flush_cache();
			}
			if ( class_exists( '\StoreDash\Services\Enquiry\Enquiry_Scope', false ) ) {
				\StoreDash\Services\Enquiry\Enquiry_Scope::flush_cache();
			}
		}

		/**
		 * Put back every global reset() replaced. Call from tearDown().
		 */
		public static function restore(): void {
			if ( null === self::$saved ) {
				return;
			}

			$GLOBALS['__seo_options']   = self::$saved['options'];
			$GLOBALS['__test_products'] = self::$saved['products'];
			$_POST                      = self::$saved['post'];
			$_REQUEST                   = self::$saved['request'];

			if ( null === self::$saved['wpdb'] ) {
				unset( $GLOBALS['wpdb'] );
			} else {
				$GLOBALS['wpdb'] = self::$saved['wpdb'];
			}

			self::$saved = null;
			unset( $GLOBALS['__enquiry'] );

			if ( class_exists( '\StoreDash\Services\Enquiry\Enquiry_Config', false ) ) {
				\StoreDash\Services\Enquiry\Enquiry_Config::flush_cache();
			}
			if ( class_exists( '\StoreDash\Services\Enquiry\Enquiry_Scope', false ) ) {
				\StoreDash\Services\Enquiry\Enquiry_Scope::flush_cache();
			}
		}

		/**
		 * Seed the stored enquiry config option and drop the request caches.
		 *
		 * @param array $config Stored (partial) config.
		 */
		public static function set_config( array $config ): void {
			$GLOBALS['__seo_options']['storedash_enquiry_config'] = $config;

			\StoreDash\Services\Enquiry\Enquiry_Config::flush_cache();
			\StoreDash\Services\Enquiry\Enquiry_Scope::flush_cache();
		}

		/**
		 * Set the request body the way admin-ajax.php sees it.
		 *
		 * @param array $fields POST fields.
		 */
		public static function post( array $fields ): void {
			$_POST    = $fields;
			$_REQUEST = $fields;
		}

		/**
		 * VARCHAR lengths of the enquiry table, read from the activator's
		 * CREATE TABLE so the fake database can never drift from the schema.
		 *
		 * @return array<string,int> Column => length in characters.
		 */
		public static function enquiry_table_varchar_lengths(): array {
			$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/inc/core/class-storedash-activator.php' );

			$start = strpos( $source, 'function create_enquiry_table' );
			if ( false === $start ) {
				return array();
			}

			$end   = strpos( $source, 'PRIMARY KEY', $start );
			$block = false === $end ? substr( $source, $start ) : substr( $source, $start, $end - $start );

			$lengths = array();
			if ( preg_match_all( '/^\s*([a-z_]+)\s+VARCHAR\(\s*(\d+)\s*\)/mi', $block, $matches, PREG_SET_ORDER ) ) {
				foreach ( $matches as $match ) {
					$lengths[ $match[1] ] = (int) $match[2];
				}
			}

			return $lengths;
		}

		// ------------------------------------- script/style registry model.

		/**
		 * Like wp_style_is() / wp_script_is().
		 */
		public static function asset_is( string $type, string $handle, string $status ): bool {
			if ( 'registered' === $status ) {
				return isset( $GLOBALS['__enquiry']['assets'][ $type ][ $handle ] );
			}

			return in_array( $handle, $GLOBALS['__enquiry']['enqueued'][ $type ], true );
		}

		/**
		 * Like WP_Dependencies::add(): a known handle is never overwritten and
		 * the call returns false.
		 */
		public static function register_asset( string $type, string $handle, $src, $ver, $args ): bool {
			$GLOBALS['__enquiry']['register_calls'][] = array( $type, $handle );

			if ( isset( $GLOBALS['__enquiry']['assets'][ $type ][ $handle ] ) ) {
				return false;
			}

			$GLOBALS['__enquiry']['assets'][ $type ][ $handle ] = array(
				'src'  => $src,
				'ver'  => $ver,
				'args' => $args,
				'data' => array(),
			);

			return true;
		}

		/**
		 * Like WP_Scripts::localize(): refuses an unregistered handle, and
		 * APPENDS another `var x = …;` statement to one that already has data.
		 */
		public static function localize_script( string $handle, string $object_name, $l10n ): bool {
			$GLOBALS['__enquiry']['localize_calls'][] = array( $handle, $object_name );

			if ( ! isset( $GLOBALS['__enquiry']['assets']['scripts'][ $handle ] ) ) {
				return false;
			}

			$GLOBALS['__enquiry']['assets']['scripts'][ $handle ]['data'][] = array(
				'object' => $object_name,
				'value'  => $l10n,
			);

			return true;
		}

		/**
		 * Every `var <object> = …;` statement printed for a script handle, in
		 * print order. The browser keeps the LAST one per object name.
		 *
		 * @return array<int,array{object:string,value:mixed}>
		 */
		public static function localized( string $handle ): array {
			return $GLOBALS['__enquiry']['assets']['scripts'][ $handle ]['data'] ?? array();
		}

		/**
		 * Run every recorded callback for a hook, lowest priority first, the
		 * way do_action() would.
		 */
		public static function do_action( string $hook ): void {
			$callbacks = array();
			foreach ( $GLOBALS['__enquiry']['hooks'] as $index => $entry ) {
				if ( $hook === $entry[0] ) {
					$callbacks[] = array( $entry[2], $index, $entry[1] );
				}
			}

			usort(
				$callbacks,
				static function ( $a, $b ) {
					return array( $a[0], $a[1] ) <=> array( $b[0], $b[1] );
				}
			);

			foreach ( $callbacks as $callback ) {
				call_user_func( $callback[2] );
			}
		}
	}

	$GLOBALS['__enquiry'] = array( 'hooks' => array() );

	// Classes under test. Each of placement / handler / settings controller
	// instantiates itself on load, which only records hooks here.
	require_once dirname( __DIR__, 2 ) . '/inc/services/enquiry/class-enquiry-config.php';
	require_once dirname( __DIR__, 2 ) . '/inc/services/enquiry/class-enquiry-scope.php';
	require_once dirname( __DIR__, 2 ) . '/inc/services/enquiry/class-enquiry-renderer.php';
	require_once dirname( __DIR__, 2 ) . '/inc/services/enquiry/class-enquiry-placement.php';
	require_once dirname( __DIR__, 2 ) . '/inc/services/enquiry/class-enquiry-handler.php';
	require_once dirname( __DIR__, 2 ) . '/inc/services/enquiry/class-enquiry-settings-controller.php';

	unset( $GLOBALS['__enquiry'] );
}
