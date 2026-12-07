<?php
/**
 * Unit tests for the YITH waiting-list migration endpoint
 * (`GET storedash/v1/migration/yith-waitlist`): the preview totals, the
 * paged export the dashboard walks to import every subscriber, and the
 * signup date sent for each one.
 *
 * The queries run for real, against an in-memory SQLite copy of the two YITH
 * tables, so what is asserted is the data the endpoint returns — not the
 * text of a query.
 *
 * @package StoreDash\Tests
 */

namespace StoreDash\Services\Waitlist {

	if ( ! function_exists( __NAMESPACE__ . '\get_userdata' ) ) {
		function get_userdata( $user_id ) {
			$GLOBALS['__yith_test']['userdata_calls'][] = (int) $user_id;
			$name                                       = $GLOBALS['__yith_test']['users'][ (int) $user_id ] ?? null;
			return null === $name ? false : (object) array( 'display_name' => $name );
		}
	}

	if ( ! function_exists( __NAMESPACE__ . '\cache_users' ) ) {
		function cache_users( $user_ids ) {
			$GLOBALS['__yith_test']['cache_users'][] = $user_ids;
		}
	}

	if ( ! function_exists( __NAMESPACE__ . '\_prime_post_caches' ) ) {
		function _prime_post_caches( $ids, $update_term_cache = true, $update_meta_cache = true ) {
			$GLOBALS['__yith_test']['primed'][] = array( $ids, $update_term_cache, $update_meta_cache );
		}
	}
}

namespace {

	use PHPUnit\Framework\TestCase;
	use StoreDash\Services\Waitlist\YITH_Migration;

	require_once __DIR__ . '/waitlist-stubs.php';

	if ( ! class_exists( 'Yith_Test_Product' ) ) {
		/**
		 * Product double with a settable stock state, SKU and attributes.
		 */
		class Yith_Test_Product extends WC_Product {
			/** @var bool */
			public $in_stock = false;
			/** @var string */
			public $sku = '';
			/** @var array */
			public $attributes = array();

			public function is_in_stock() {
				return $this->in_stock;
			}
			public function get_sku() {
				return $this->sku;
			}
			public function get_attributes() {
				return $this->attributes;
			}
		}
	}

	if ( ! class_exists( 'Yith_Test_Request' ) ) {
		/**
		 * The three query args the route takes.
		 */
		class Yith_Test_Request {
			/** @var array */
			private $params;

			public function __construct( array $params ) {
				$this->params = $params;
			}
			public function get_param( $key ) {
				return $this->params[ $key ] ?? null;
			}
		}
	}

	if ( ! class_exists( 'Yith_Test_WPDB' ) ) {
		/**
		 * $wpdb double that runs the endpoint's SQL on in-memory SQLite.
		 *
		 * MySQL may return rows that tie on the ORDER BY columns in any order,
		 * and in a different order for each LIMIT/OFFSET. To stand in for
		 * that, the users table is rebuilt in the opposite physical order
		 * before every paged query: a query whose ORDER BY is not unique then
		 * sees its ties flip between pages, exactly as MySQL is allowed to.
		 */
		class Yith_Test_WPDB {
			/** @var string */
			public $prefix = 'wp_';
			/** @var bool */
			public $tables_exist = true;
			/** @var string[] Every query run, in order. */
			public $queries = array();
			/** @var \PDO */
			private $pdo;
			/** @var array<int, array> Seeded user rows. */
			private $users = array();
			/** @var bool */
			private $reversed = false;

			public function __construct() {
				$this->pdo = new \PDO( 'sqlite::memory:' );
				$this->pdo->setAttribute( \PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION );
				$this->pdo->exec( 'CREATE TABLE wp_yith_wcwtl_waitlists ( list_id INTEGER PRIMARY KEY, product_id INTEGER, product_name TEXT, variation_id INTEGER )' );
				$this->build_users_table();
			}

			public function add_list( int $list_id, int $product_id, $variation_id, string $name ): void {
				$statement = $this->pdo->prepare( 'INSERT INTO wp_yith_wcwtl_waitlists ( list_id, product_id, product_name, variation_id ) VALUES ( ?, ?, ?, ? )' );
				$statement->execute( array( $list_id, $product_id, $name, $variation_id ) );
			}

			public function add_user( int $id, int $list_id, string $email, $user_id, string $date_gmt ): void {
				$this->users[] = array( $id, $list_id, $email, $user_id, $date_gmt );
				$this->build_users_table();
			}

			/** No primary key on purpose: the physical order is the insert order. */
			private function build_users_table(): void {
				$this->pdo->exec( 'DROP TABLE IF EXISTS wp_yith_wcwtl_users' );
				$this->pdo->exec( 'CREATE TABLE wp_yith_wcwtl_users ( ID INTEGER, list_id INTEGER, user_email TEXT, user_id INTEGER, registration_date_gmt TEXT )' );
				$statement = $this->pdo->prepare( 'INSERT INTO wp_yith_wcwtl_users VALUES ( ?, ?, ?, ?, ? )' );
				foreach ( $this->reversed ? array_reverse( $this->users ) : $this->users as $user ) {
					$statement->execute( $user );
				}
			}

			public function esc_like( $text ) {
				return $text;
			}

			/** Fills %d / %s placeholders in order, like $wpdb->prepare(). */
			public function prepare( $query, ...$args ) {
				return preg_replace_callback(
					'/%[ds]/',
					static function ( $match ) use ( &$args ) {
						$value = array_shift( $args );
						return '%d' === $match[0] ? (string) (int) $value : "'" . str_replace( "'", "''", (string) $value ) . "'";
					},
					$query
				);
			}

			public function get_var( $query ) {
				$this->queries[] = $query;
				if ( 0 === strpos( $query, 'SHOW TABLES' ) ) {
					return $this->tables_exist ? 'wp_yith_wcwtl_waitlists' : null;
				}
				$value = $this->pdo->query( $query )->fetchColumn();
				return false === $value ? null : (string) $value;
			}

			public function get_row( $query, $output = null ) {
				$this->queries[] = $query;
				$row             = $this->pdo->query( $query )->fetch( \PDO::FETCH_ASSOC );
				return false === $row ? null : array_map( 'strval', $row );
			}

			public function get_results( $query, $output = null ) {
				$this->queries[] = $query;
				if ( false !== strpos( $query, 'LIMIT' ) ) {
					$this->reversed = ! $this->reversed;
					$this->build_users_table();
				}
				$rows = $this->pdo->query( $query )->fetchAll( \PDO::FETCH_ASSOC );
				// MySQL hands every column back as a string (or null).
				foreach ( $rows as $i => $row ) {
					foreach ( $row as $column => $value ) {
						$rows[ $i ][ $column ] = null === $value ? null : (string) $value;
					}
				}
				return $rows;
			}
		}
	}

	require_once __DIR__ . '/../../inc/services/waitlist/class-yith-migration.php';

	/**
	 * @covers \StoreDash\Services\Waitlist\YITH_Migration
	 * @requires extension pdo_sqlite
	 */
	class Yith_MigrationTest extends TestCase {

		const ZERO_DATE = '0000-00-00 00:00:00';

		/** @var Yith_Test_WPDB */
		private $db;

		/** @var mixed */
		private $previous_wpdb;

		/** @var array */
		private $previous_products;

		/** @var YITH_Migration */
		private $migration;

		protected function setUp(): void {
			$GLOBALS['__yith_test'] = array(
				'users'          => array( 7 => 'Anna Jónsdóttir' ),
				'userdata_calls' => array(),
				'cache_users'    => array(),
				'primed'         => array(),
			);

			$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
			$this->db            = new Yith_Test_WPDB();
			$GLOBALS['wpdb']     = $this->db;

			$this->previous_products = $GLOBALS['__test_products'] ?? array();

			$in_stock           = new Yith_Test_Product( 100 );
			$in_stock->in_stock = true;
			$in_stock->sku      = 'SIMPLE-100';

			$variation             = new Yith_Test_Product( 201 );
			$variation->type       = 'variation';
			$variation->parent_id  = 200;
			$variation->attributes = array( 'pa_size' => 'large' );

			$GLOBALS['__test_products'] = array(
				100 => $in_stock,
				201 => $variation,
			);

			// List 1: simple product, in stock. List 2: a variation, out of
			// stock. List 3: product since deleted. List 4: nobody waiting.
			$this->db->add_list( 1, 100, null, 'Simple' );
			$this->db->add_list( 2, 200, 201, 'Variable - Large' );
			$this->db->add_list( 3, 300, null, 'Deleted' );
			$this->db->add_list( 4, 400, null, 'Empty' );

			// Constructor registers the route via the recorded add_action stub.
			$this->migration = new YITH_Migration();
		}

		protected function tearDown(): void {
			$GLOBALS['wpdb']            = $this->previous_wpdb;
			$GLOBALS['__test_products'] = $this->previous_products;
			unset( $GLOBALS['__yith_test'] );
		}

		/** Ten subscribers; seven share the "no date" value YITH's own 3.0 upgrade left behind. */
		private function seed_subscribers(): void {
			$this->db->add_user( 1, 1, 'a@example.com', 7, self::ZERO_DATE );
			$this->db->add_user( 2, 1, 'b@example.com', null, self::ZERO_DATE );
			$this->db->add_user( 3, 2, 'a@example.com', 7, self::ZERO_DATE );
			$this->db->add_user( 4, 2, 'c@example.com', null, self::ZERO_DATE );
			$this->db->add_user( 5, 3, 'd@example.com', null, self::ZERO_DATE );
			$this->db->add_user( 6, 1, 'e@example.com', null, self::ZERO_DATE );
			$this->db->add_user( 7, 2, 'f@example.com', null, self::ZERO_DATE );
			$this->db->add_user( 8, 1, 'g@example.com', null, '2024-05-01 10:00:00' );
			$this->db->add_user( 9, 2, 'h@example.com', null, '2024-05-01 10:00:00' );
			$this->db->add_user( 10, 3, 'i.j_k-l@example.com', null, '2025-01-02 03:04:05' );
		}

		private function check(): array {
			return $this->migration->handle_request( new Yith_Test_Request( array( 'mode' => 'check' ) ) )->data;
		}

		private function fetch( int $page, int $per_page ): array {
			return $this->migration->handle_request(
				new Yith_Test_Request(
					array(
						'mode'     => 'fetch',
						'page'     => $page,
						'per_page' => $per_page,
					)
				)
			)->data;
		}

		/** Every entry of every page, walked the way the dashboard does (page 1..total_pages). */
		private function fetch_all( int $per_page ): array {
			$first   = $this->fetch( 1, $per_page );
			$entries = $first['data'];
			for ( $page = 2; $page <= $first['pagination']['total_pages']; $page++ ) {
				$entries = array_merge( $entries, $this->fetch( $page, $per_page )['data'] );
			}
			return $entries;
		}

		private function keys_of( array $entries ): array {
			$keys = array();
			foreach ( $entries as $entry ) {
				$keys[] = $entry['customer_email'] . '|' . $entry['product_id'] . '|' . (int) $entry['variation_id'];
			}
			return $keys;
		}

		// ---- No YITH --------------------------------------------------------------------------

		public function test_store_without_yith_tables_reports_nothing_to_migrate(): void {
			$this->db->tables_exist = false;

			$data = $this->check();

			$this->assertFalse( $data['yith_tables_exist'] );
			$this->assertSame( 0, $data['summary']['total_entries'] );
			$this->assertSame( array(), $data['data'] );
		}

		// ---- Paged export (mode=fetch) --------------------------------------------------------

		/**
		 * @dataProvider page_sizes
		 */
		public function test_walking_the_pages_returns_every_subscriber_exactly_once( int $per_page ): void {
			$this->seed_subscribers();

			$keys = $this->keys_of( $this->fetch_all( $per_page ) );
			sort( $keys );

			$this->assertSame(
				array(
					'a@example.com|100|0',
					'a@example.com|200|201',
					'b@example.com|100|0',
					'c@example.com|200|201',
					'd@example.com|300|0',
					'e@example.com|100|0',
					'f@example.com|200|201',
					'g@example.com|100|0',
					'h@example.com|200|201',
					'i.j_k-l@example.com|300|0',
				),
				$keys,
				'a subscriber was skipped or repeated across pages'
			);
		}

		public function page_sizes(): array {
			return array(
				'2 per page'  => array( 2 ),
				'3 per page'  => array( 3 ),
				'4 per page'  => array( 4 ),
				'one page'    => array( 100 ),
			);
		}

		public function test_pages_are_ordered_oldest_first_and_report_the_totals(): void {
			$this->seed_subscribers();

			$page = $this->fetch( 4, 3 );

			$this->assertSame(
				array(
					'total'       => 10,
					'page'        => 4,
					'per_page'    => 3,
					'total_pages' => 4,
				),
				$page['pagination']
			);
			$this->assertSame( array( 'i.j_k-l@example.com' ), array_column( $page['data'], 'customer_email' ), 'the newest signup comes last' );
		}

		public function test_entry_shape(): void {
			$this->db->add_user( 1, 2, 'a@example.com', 7, '2024-05-01 10:00:00' );
			$this->db->add_user( 2, 3, 'i.j_k-l@example.com', null, '2025-01-02 03:04:05' );
			$this->db->add_user( 3, 1, 'b@example.com', 99, '2025-01-03 00:00:00' );

			$entries = $this->fetch( 1, 100 )['data'];

			$this->assertSame(
				array(
					array(
						'product_id'           => 200,
						'variation_id'         => 201,
						'product_name'         => 'Variable - Large',
						'product_sku'          => null,
						'variation_attributes' => array( 'pa_size' => 'large' ),
						'customer_email'       => 'a@example.com',
						'customer_name'        => 'Anna Jónsdóttir',
						'stock_status'         => 'outofstock',
						'created_at'           => '2024-05-01T10:00:00Z',
					),
					array(
						'product_id'           => 300,
						'variation_id'         => null,
						'product_name'         => 'Deleted',
						'product_sku'          => null,
						'variation_attributes' => null,
						'customer_email'       => 'i.j_k-l@example.com',
						'customer_name'        => 'I J K L',
						'stock_status'         => 'deleted',
						'created_at'           => '2025-01-02T03:04:05Z',
					),
					array(
						'product_id'           => 100,
						'variation_id'         => null,
						'product_name'         => 'Simple',
						'product_sku'          => 'SIMPLE-100',
						'variation_attributes' => null,
						'customer_email'       => 'b@example.com',
						// User 99 no longer exists: name falls back to the email prefix.
						'customer_name'        => 'B',
						'stock_status'         => 'instock',
						'created_at'           => '2025-01-03T00:00:00Z',
					),
				),
				$entries
			);
		}

		// ---- Signup date ----------------------------------------------------------------------

		/**
		 * Subscribers YITH carried over from its pre-3.0 storage have no
		 * date. '0000-00-00 00:00:00' used to be sent as year -0001, which
		 * the Storedash database rejects, so none of them could be imported.
		 */
		public function test_subscriber_without_a_date_is_exported_with_a_usable_one(): void {
			$this->db->add_user( 1, 1, 'legacy@example.com', null, self::ZERO_DATE );

			$before  = time();
			$entries = $this->fetch( 1, 100 )['data'];
			$after   = time();

			$this->assertCount( 1, $entries, 'the subscriber must not be dropped' );
			$this->assertSame( 'legacy@example.com', $entries[0]['customer_email'] );
			$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $entries[0]['created_at'] );

			// Unknown date → the time of the export.
			$exported = strtotime( $entries[0]['created_at'] );
			$this->assertGreaterThanOrEqual( $before, $exported );
			$this->assertLessThanOrEqual( $after, $exported );
		}

		public function test_unreadable_date_is_exported_with_a_usable_one(): void {
			$this->db->add_user( 1, 1, 'odd@example.com', null, 'not a date' );

			$entries = $this->fetch( 1, 100 )['data'];

			$this->assertCount( 1, $entries );
			$this->assertGreaterThanOrEqual( time() - 5, strtotime( $entries[0]['created_at'] ) );
		}

		public function test_real_signup_date_is_exported_unchanged(): void {
			$this->db->add_user( 1, 1, 'recent@example.com', null, '2024-05-01 10:00:00' );

			$this->assertSame( '2024-05-01T10:00:00Z', $this->fetch( 1, 100 )['data'][0]['created_at'] );
		}

		// ---- Preview totals (mode=check) --------------------------------------------------------

		public function test_check_reports_totals_and_the_stock_split(): void {
			$this->seed_subscribers();

			$this->assertSame(
				array(
					'success'           => true,
					'yith_tables_exist' => true,
					'summary'           => array(
						'total_entries'        => 10,
						// Lists 1-3; list 4 has nobody waiting.
						'total_products'       => 3,
						// a@example.com waits on two lists.
						'unique_users'         => 9,
						// List 1 (in stock): users 1, 2, 6, 8.
						'in_stock_entries'     => 4,
						// List 2 (out of stock) 4 + list 3 (deleted product) 2.
						'out_of_stock_entries' => 6,
					),
				),
				$this->check()
			);
		}

		public function test_check_with_no_subscribers_reports_zeroes(): void {
			$summary = $this->check()['summary'];

			$this->assertSame( 0, $summary['total_entries'] );
			$this->assertSame( 0, $summary['total_products'] );
			$this->assertSame( 0, $summary['in_stock_entries'] );
			$this->assertSame( 0, $summary['out_of_stock_entries'] );
		}

		// ---- Lookups are batched ----------------------------------------------------------------

		/** One cache-priming call per 200 products instead of separate lookups per product. */
		public function test_check_primes_the_product_caches_in_batches(): void {
			for ( $list_id = 10; $list_id < 460; $list_id++ ) {
				$this->db->add_list( $list_id, 1000 + $list_id, null, 'P' . $list_id );
				$this->db->add_user( $list_id, $list_id, 'u' . $list_id . '@example.com', null, '2024-05-01 10:00:00' );
			}

			$summary = $this->check()['summary'];

			$this->assertSame( 450, $summary['total_entries'] );
			$this->assertSame( 450, $summary['out_of_stock_entries'] );

			$primed = $GLOBALS['__yith_test']['primed'];
			$this->assertSame( array( 200, 200, 50 ), array_map( 'count', array_column( $primed, 0 ) ) );

			$ids = array_merge( ...array_column( $primed, 0 ) );
			sort( $ids );
			$this->assertSame( range( 1010, 1459 ), $ids, 'every product the loop loads is primed, once' );
			// Term and meta caches too: the product type is a term, stock is meta.
			$this->assertSame( array( true, true ), array( $primed[0][1], $primed[0][2] ) );
		}

		public function test_fetch_primes_the_user_and_product_caches_for_the_page(): void {
			$this->seed_subscribers();

			$this->fetch( 1, 100 );

			$this->assertSame( array( array( 7 ) ), $GLOBALS['__yith_test']['cache_users'], 'the page\'s user ids, once each' );

			$this->assertCount( 1, $GLOBALS['__yith_test']['primed'] );
			$ids = $GLOBALS['__yith_test']['primed'][0][0];
			sort( $ids );
			// Target ids: the variation where there is one, else the product.
			$this->assertSame( array( 100, 201, 300 ), $ids );
		}

		public function test_fetch_page_without_registered_users_skips_the_user_lookup(): void {
			$this->db->add_user( 1, 1, 'guest@example.com', null, '2024-05-01 10:00:00' );

			$this->fetch( 1, 100 );

			$this->assertSame( array(), $GLOBALS['__yith_test']['cache_users'] );
			$this->assertSame( array(), $GLOBALS['__yith_test']['userdata_calls'] );
		}
	}
}
