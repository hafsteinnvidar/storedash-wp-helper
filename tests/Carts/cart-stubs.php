<?php
/**
 * Stubs for the standalone cart tracking / cart recovery tests.
 *
 * The cart services call WordPress and WooCommerce functions unqualified from
 * inside the StoreDash\Carts\Services namespace, so the doubles below live in
 * that namespace: PHP resolves them before the global ones, which keeps these
 * suites independent of whatever global stubs another suite loaded first.
 * StoreDash_Helpers, WP_Error, WC_Order and Fake_WC_Cart come from
 * tests/bootstrap.php.
 *
 * @package StoreDash\Tests
 */

namespace StoreDash\Carts\Services {

	/** Thrown by the wp_safe_redirect() double so the `exit` after it never runs. */
	class Cart_Test_Redirect extends \Exception {}

	function WC() {
		return \Cart_Test_State::$wc;
	}
	function add_action( ...$args ) {
		return true;
	}
	function add_filter( ...$args ) {
		return true;
	}
	function did_action( $hook ) {
		return 0;
	}
	function do_action( ...$args ) {
		\Cart_Test_State::$actions[] = $args[0];
	}
	function apply_filters( $tag, $value ) {
		// Tracking is gated on a completed Storedash connection; the tests run as a connected store.
		return 'woodash_cart_tracking_enabled' === $tag ? true : $value;
	}
	function get_option( $name, $default = false ) {
		return array_key_exists( $name, \Cart_Test_State::$options ) ? \Cart_Test_State::$options[ $name ] : $default;
	}
	function get_transient( $key ) {
		return false;
	}
	function set_transient( $key, $value, $ttl = 0 ) {
		return true;
	}
	function delete_transient( $key ) {
		return true;
	}
	// Guest by default; a test logs a shopper in through Cart_Test_State::$user_id.
	function is_user_logged_in() {
		return \Cart_Test_State::$user_id > 0;
	}
	function get_current_user_id() {
		return \Cart_Test_State::$user_id;
	}
	function wp_get_current_user() {
		return (object) array(
			'ID'         => \Cart_Test_State::$user_id,
			'user_email' => 'member@example.com',
			'first_name' => 'Member',
			'last_name'  => 'Shopper',
		);
	}
	function get_user_meta( $user_id, $key = '', $single = false ) {
		return \Cart_Test_State::$user_meta[ (int) $user_id ][ $key ] ?? '';
	}
	function update_user_meta( $user_id, $key, $value ) {
		\Cart_Test_State::$user_meta[ (int) $user_id ][ $key ] = $value;
		return true;
	}
	function delete_user_meta( $user_id, $key ) {
		unset( \Cart_Test_State::$user_meta[ (int) $user_id ][ $key ] );
		return true;
	}
	function is_email( $email ) {
		return (bool) filter_var( (string) $email, FILTER_VALIDATE_EMAIL );
	}
	function sanitize_email( $email ) {
		return $email;
	}
	function sanitize_text_field( $text ) {
		return $text;
	}
	function is_checkout() {
		return false;
	}
	function is_cart() {
		return false;
	}
	function determine_locale() {
		return 'en_US';
	}
	function get_woocommerce_currency() {
		return 'USD';
	}
	function current_time( $type = 'mysql', $gmt = 0 ) {
		return '2026-01-01 12:00:00';
	}
	// The test site runs one hour ahead of GMT, so a local time and its GMT
	// conversion are never the same string.
	function get_gmt_from_date( $date_string, $format = 'Y-m-d H:i:s' ) {
		return gmdate( $format, strtotime( $date_string . ' UTC' ) - 3600 );
	}
	// Object cache: off by default (every read misses). A test that needs a
	// persistent object cache turns it on with Cart_Test_State::$cache = array().
	function wp_cache_get( $key, $group = '' ) {
		if ( null === \Cart_Test_State::$cache ) {
			return false;
		}
		return \Cart_Test_State::$cache[ $group . ':' . $key ] ?? false;
	}
	function wp_cache_set( $key, $value = null, $group = '', $ttl = 0 ) {
		if ( null !== \Cart_Test_State::$cache ) {
			\Cart_Test_State::$cache[ $group . ':' . $key ] = $value;
		}
		return true;
	}
	function wp_cache_delete( $key, $group = '' ) {
		if ( null !== \Cart_Test_State::$cache ) {
			unset( \Cart_Test_State::$cache[ $group . ':' . $key ] );
		}
		return true;
	}
	function wp_next_scheduled( ...$args ) {
		return false;
	}
	function wp_schedule_single_event( ...$args ) {
		return true;
	}
	function storedash_get_cart_table_name() {
		return 'wp_woodash_carts';
	}
	function wc_get_order( $order_id ) {
		return \Cart_Test_State::$orders[ (int) $order_id ] ?? false;
	}
	function wc_get_product( $product_id ) {
		return new \Cart_Test_Product();
	}
	function wc_get_cart_url() {
		return 'https://shop.test/cart/';
	}
	function wc_get_checkout_url() {
		return 'https://shop.test/checkout/';
	}
	function wc_add_notice( $message, $type = 'success' ) {
		\Cart_Test_State::$notices[] = array(
			'message' => $message,
			'type'    => $type,
		);
	}
	function wc_clean( $value ) {
		return $value;
	}
	function add_query_arg( $key, $value, $url = '' ) {
		if ( is_array( $key ) ) {
			$args = $key;
			$url  = $value;
		} else {
			$args = array( $key => $value );
		}
		return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . http_build_query( $args );
	}
	function wp_safe_redirect( $url ) {
		throw new Cart_Test_Redirect( $url );
	}
}

namespace {

	if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
		define( 'MINUTE_IN_SECONDS', 60 );
	}

	// WordPress always defines the object-cache API globally. Code that asks
	// function_exists( 'wp_cache_get' ) before caching must see it here too,
	// or a cache it would use on a real site silently stays off in the tests.
	if ( ! function_exists( 'wp_cache_get' ) ) {
		function wp_cache_get( $key, $group = '' ) {
			return \StoreDash\Carts\Services\wp_cache_get( $key, $group );
		}
	}

	/** Shared in-memory state for the cart tests. */
	class Cart_Test_State {
		/** @var object WC() double: cart, session, customer. */
		public static $wc;
		/** @var array<string, mixed> */
		public static $options = array();
		/** @var array<int, Cart_Test_Order> */
		public static $orders = array();
		/** @var array<int, array{message: string, type: string}> */
		public static $notices = array();
		/** @var string[] */
		public static $actions = array();
		/** @var int Logged-in shopper's user id; 0 = guest. */
		public static $user_id = 0;
		/** @var array<int, array<string, mixed>> User meta keyed by user id, then meta key. */
		public static $user_meta = array();
		/** @var array<string, mixed>|null Persistent object cache; null = none (every read misses). */
		public static $cache = null;

		/**
		 * Fresh WC() double, empty table, no orders.
		 *
		 * @param array $cart_lines Cart lines for the shopper's current cart.
		 */
		public static function reset( array $cart_lines = array() ): void {
			$cart                = new Cart_Test_Cart();
			$cart->cart_contents = $cart_lines;

			self::$wc      = (object) array(
				'cart'     => $cart,
				'session'  => new Cart_Test_Session(),
				'customer' => new Cart_Test_Customer(),
			);
			self::$options = array();
			self::$orders  = array();
			self::$notices = array();
			self::$actions = array();

			self::$user_id   = 0;
			self::$user_meta = array();
			self::$cache     = null;

			$GLOBALS['wpdb'] = new Cart_Test_Wpdb();
			$_POST           = array();
		}

		/** One cart line in the shape WC()->cart->get_cart() returns. */
		public static function cart_line( int $product_id = 42, int $quantity = 2 ): array {
			return array(
				'product_id'    => $product_id,
				'quantity'      => $quantity,
				'variation_id'  => 0,
				'variation'     => array(),
				'line_subtotal' => 100,
				'line_total'    => 100,
				'line_tax'      => 0,
				'data'          => new Cart_Test_Product(),
			);
		}
	}

	/** WC_Session double: array-backed, supports unset( $session->key ). */
	class Cart_Test_Session {
		/** @var array<string, mixed> */
		public $data = array();

		public function get( $key, $default = null ) {
			return array_key_exists( $key, $this->data ) ? $this->data[ $key ] : $default;
		}
		public function set( $key, $value ) {
			$this->data[ $key ] = $value;
		}
		public function __unset( $key ) {
			unset( $this->data[ $key ] );
		}
		public function has_session() {
			return true;
		}
		public function set_customer_session_cookie( $set ) {}
	}

	/** WC_Customer double: every getter is empty, every setter a no-op. */
	class Cart_Test_Customer {
		public function __call( $method, $args ) {
			return '';
		}
	}

	/** Product double for cart lines and wc_get_product(). */
	class Cart_Test_Product {
		public function is_purchasable() {
			return true;
		}
		public function is_in_stock() {
			return true;
		}
		public function get_image_id() {
			return 0;
		}
		public function get_name() {
			return 'Test product';
		}
		public function get_permalink() {
			return 'https://shop.test/product/test/';
		}
		public function get_sku() {
			return 'SKU-1';
		}
		public function get_price() {
			return '50';
		}
	}

	/** WC_Cart double: the bootstrap fake plus what Cart_Data and restore_cart() read. */
	class Cart_Test_Cart extends Fake_WC_Cart {
		/** @var int Times empty_cart() was called. */
		public $emptied = 0;

		public function is_empty() {
			return empty( $this->cart_contents );
		}
		public function empty_cart() {
			++$this->emptied;
			$this->cart_contents = array();
		}
		public function calculate_totals() {}
		public function get_total( $context = 'view' ) {
			return $this->is_empty() ? 0 : 100;
		}
		public function get_subtotal_tax() {
			return 0;
		}
		public function get_total_tax() {
			return 0;
		}
		public function get_tax_price_display_mode() {
			return 'excl';
		}
		public function get_discount_total() {
			return 0;
		}
		public function get_discount_tax() {
			return 0;
		}
		public function get_shipping_total() {
			return 0;
		}
		public function get_shipping_tax() {
			return 0;
		}
		public function get_fee_total() {
			return 0;
		}
		public function get_fee_tax() {
			return 0;
		}
		public function display_prices_including_tax() {
			return false;
		}
	}

	/** WC_Order double with the status surface the cart services read. */
	class Cart_Test_Order extends WC_Order {
		/** @var string|null */
		public $date_paid = null;

		public function __construct( int $id, string $status, ?string $date_paid = null ) {
			$this->id        = $id;
			$this->status    = $status;
			$this->date_paid = $date_paid;
		}
		public function has_status( $status ) {
			return in_array( $this->status, (array) $status, true );
		}
		public function get_date_paid() {
			return $this->date_paid;
		}
	}

	/**
	 * In-memory woodash_carts table. prepare() keeps the statement and its
	 * arguments together; every read the cart services issue is keyed on the
	 * cart token (or the row id) as the first argument.
	 */
	class Cart_Test_Wpdb {
		/** @var array<string, object> Rows keyed by cart token. */
		public $rows = array();
		/** @var int */
		public $rows_affected = 0;
		/** @var array<int, array{op: string, token: string, data: array}> Every write issued. */
		public $writes = array();
		/** @var string[] SQL of every single-row read issued (get_row / get_var). */
		public $reads = array();

		/** Seed a row; returns it so a test can read it back. */
		public function seed( string $cart_token, array $fields ) {
			$row = (object) array_merge(
				array(
					'id'                        => count( $this->rows ) + 1,
					'cart_token'                => $cart_token,
					'recovery_status'           => 'none',
					'converted_order_id'        => null,
					'converted_webhook_sent_at' => null,
					'customer_id'               => 0,
					'email'                     => 'shopper@example.com',
					'name'                      => 'Test Shopper',
					'phone'                     => '',
					'total'                     => 100,
					'cart_contents'             => json_encode(
						array(
							array(
								'product_id' => 42,
								'quantity'   => 2,
							),
						)
					),
					'client_session'            => '',
				),
				$fields
			);

			$this->rows[ $cart_token ] = $row;
			return $row;
		}

		public function prepare( $sql, ...$args ) {
			return array(
				'sql'  => $sql,
				'args' => $args,
			);
		}

		private function find( $prepared ) {
			$key = $prepared['args'][0] ?? null;
			if ( isset( $this->rows[ $key ] ) ) {
				return $this->rows[ $key ];
			}
			foreach ( $this->rows as $row ) {
				if ( false !== strpos( $prepared['sql'], 'WHERE id = ' ) && (int) $row->id === (int) $key ) {
					return $row;
				}
			}
			return null;
		}

		public function get_row( $prepared, $output = null ) {
			$this->reads[] = $prepared['sql'];
			$row           = $this->find( $prepared );
			return $row ? clone $row : null;
		}

		public function get_var( $prepared ) {
			$this->reads[] = $prepared['sql'];
			$row           = $this->find( $prepared );
			if ( ! $row || ! preg_match( '/SELECT\s+(\w+)\s+FROM/i', $prepared['sql'], $m ) ) {
				return null;
			}
			return $row->{$m[1]} ?? null;
		}

		public function update( $table, $data, $where ) {
			foreach ( $this->rows as $token => $row ) {
				foreach ( $where as $column => $value ) {
					// phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- ids arrive as int or string.
					if ( $row->$column != $value ) {
						continue 2;
					}
				}
				foreach ( $data as $column => $value ) {
					$row->$column = $value;
				}
				$this->writes[] = array(
					'op'    => 'update',
					'token' => $token,
					'data'  => $data,
				);
				return 1;
			}
			return 0;
		}

		public function insert( $table, $data ) {
			$this->seed( $data['cart_token'], $data );
			$this->writes[] = array(
				'op'    => 'insert',
				'token' => $data['cart_token'],
				'data'  => $data,
			);
			return 1;
		}

		public function query( $prepared ) {
			return 0;
		}
	}

	require_once __DIR__ . '/../../inc/services/cart/Cart_Data.php';
	require_once __DIR__ . '/../../inc/services/cart/Cart_Tracking.php';
	require_once __DIR__ . '/../../inc/services/cart/Cart_Recovery.php';

	/** Cart_Tracking with the outbound webhook captured instead of sent. */
	class Cart_Test_Tracking extends \StoreDash\Carts\Services\Cart_Tracking {
		/** @var array<int, array{action: string, cart: array}> */
		public $webhooks = array();

		protected function trigger_cart_webhook( $action, $cart_data, $blocking = false ) {
			$this->webhooks[] = array(
				'action' => $action,
				'cart'   => $cart_data,
			);
			return false;
		}
	}
}
