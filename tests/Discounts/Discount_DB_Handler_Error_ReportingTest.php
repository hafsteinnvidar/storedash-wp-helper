<?php
/**
 * Discount_DB_Handler must not swallow a database failure.
 *
 * - update_discount() keeps its bool contract but records WHY the write failed
 *   (insert_discount() already did), so a failed re-sync or toggle leaves its
 *   cause in the store's logs.
 * - get_status_stats() reports a failed query instead of handing back null
 *   counts, so GET /discounts/status answers 500 rather than "success" with
 *   empty numbers. wpdb never throws on its own.
 *
 * @package StoreDash\Tests\Discounts
 */

namespace StoreDash\Discounts {
	// The controllers' send_success() wraps its payload with this. Declared in
	// the controllers' own namespace so it wins over whichever global stub
	// another suite loaded; the payload is what these tests look at.
	if ( ! function_exists( __NAMESPACE__ . '\\rest_ensure_response' ) ) {
		function rest_ensure_response( $data ) {
			return $data;
		}
	}
}

namespace StoreDash\Tests\Discounts {

	use PHPUnit\Framework\TestCase;
	use ReflectionClass;
	use StoreDash\Discounts\Controllers\Discounts_Status_Controller;
	use StoreDash\Discounts\Sync\Discount_DB_Handler;
	use StoreDash_Helpers;

	require_once __DIR__ . '/../../inc/Discounts/Sync/Discount_DB_Handler.php';
	require_once __DIR__ . '/../../inc/Discounts/Abstract_Discounts_Controller.php';
	require_once __DIR__ . '/../../inc/Discounts/Controllers/Discounts_Status_Controller.php';

	/**
	 * wpdb double: scripted answers, and `last_error` reset before every query the
	 * way wpdb::flush() does.
	 */
	final class Error_Reporting_WPDB {

		/** @var string */
		public $prefix = 'wp_';
		/** @var string */
		public $last_error = '';
		/** @var string */
		public $last_query = '';
		/** @var mixed What update() returns (false = failure). */
		public $update_result = 1;
		/** @var string Error wpdb leaves behind when update() fails. */
		public $update_error = '';
		/** @var array Captured update() calls. */
		public $updates = array();
		/** @var array Scripted read answers, in call order: array( value, error ). */
		public $reads = array();

		public function update( $table, $data, $where ) {
			$this->updates[]  = compact( 'table', 'data', 'where' );
			$this->last_error = false === $this->update_result ? $this->update_error : '';
			return $this->update_result;
		}

		public function get_var( $query ) {
			return $this->next_read( $query );
		}

		public function get_results( $query ) {
			return $this->next_read( $query );
		}

		private function next_read( $query ) {
			$this->last_query       = $query;
			list( $value, $error )  = array_shift( $this->reads );
			$this->last_error       = $error;
			return $value;
		}
	}

	/**
	 * @covers \StoreDash\Discounts\Sync\Discount_DB_Handler
	 */
	final class Discount_DB_Handler_Error_ReportingTest extends TestCase {

		/** @var Error_Reporting_WPDB */
		private $wpdb;

		/** @var mixed */
		private $previous_wpdb;

		protected function setUp(): void {
			parent::setUp();
			$this->previous_wpdb     = $GLOBALS['wpdb'] ?? null;
			$this->wpdb              = new Error_Reporting_WPDB();
			$GLOBALS['wpdb']         = $this->wpdb;
			StoreDash_Helpers::$logs = array();
			Discount_DB_Handler::clear_active_discounts_cache();
		}

		protected function tearDown(): void {
			$GLOBALS['wpdb'] = $this->previous_wpdb;
			parent::tearDown();
		}

		/**
		 * Error-level log entries captured during the test.
		 *
		 * @return array
		 */
		private function error_logs() {
			return array_values(
				array_filter(
					StoreDash_Helpers::$logs,
					function ( $entry ) {
						return 'error' === $entry['level'];
					}
				)
			);
		}

		// -----------------------------------------------------------------
		// update_discount()
		// -----------------------------------------------------------------

		public function test_failed_update_returns_false_and_logs_the_database_error() {
			$this->wpdb->update_result = false;
			$this->wpdb->update_error  = "Data too long for column 'name' at row 1";

			$result = ( new Discount_DB_Handler() )->update_discount( 12, array( 'enabled' => 0 ) );

			$this->assertFalse( $result );

			$errors = $this->error_logs();
			$this->assertCount( 1, $errors, 'The cause of a failed update must reach the log.' );
			$this->assertSame( 12, $errors[0]['context']['discount_id'] );
			$this->assertSame( "Data too long for column 'name' at row 1", $errors[0]['context']['wpdb_error'] );
		}

		public function test_successful_update_returns_true_and_logs_no_error() {
			$this->wpdb->update_result = 1;

			$this->assertTrue( ( new Discount_DB_Handler() )->update_discount( 12, array( 'enabled' => 1 ) ) );
			$this->assertSame( array(), $this->error_logs() );

			// Only whitelisted columns are written, keyed by id — unchanged.
			$this->assertSame( array( 'id' => 12 ), $this->wpdb->updates[0]['where'] );
			$this->assertSame( 1, $this->wpdb->updates[0]['data']['enabled'] );
		}

		public function test_update_that_changes_no_row_is_still_a_success() {
			// wpdb::update() returns 0 when the row already holds these values.
			$this->wpdb->update_result = 0;

			$this->assertTrue( ( new Discount_DB_Handler() )->update_discount( 12, array( 'enabled' => 1 ) ) );
			$this->assertSame( array(), $this->error_logs() );
		}

		// -----------------------------------------------------------------
		// get_status_stats() + GET /discounts/status
		// -----------------------------------------------------------------

		/**
		 * Status controller wired to a real handler, without its own constructor.
		 */
		private function status_controller(): Discounts_Status_Controller {
			$ref        = new ReflectionClass( Discounts_Status_Controller::class );
			$controller = $ref->newInstanceWithoutConstructor();

			$property = $ref->getProperty( 'db_handler' );
			if ( PHP_VERSION_ID < 80100 ) {
				$property->setAccessible( true );
			}
			$property->setValue( $controller, new Discount_DB_Handler() );

			return $controller;
		}

		public function test_status_stats_shape_is_unchanged_when_every_query_succeeds() {
			$by_type           = array(
				(object) array(
					'rule_type' => 'product',
					'count'     => '3',
				),
			);
			$this->wpdb->reads = array(
				array( '10', '' ),
				array( '5', '' ),
				array( $by_type, '' ),
			);

			$expected = array(
				'total'   => '10',
				'active'  => '5',
				'by_type' => $by_type,
			);

			$this->assertSame( $expected, ( new Discount_DB_Handler() )->get_status_stats() );
			$this->assertSame( array(), $this->error_logs() );
		}

		public function test_status_route_success_response_is_unchanged() {
			$this->wpdb->reads = array(
				array( '0', '' ),
				array( '0', '' ),
				array( array(), '' ),
			);

			$this->assertSame(
				array(
					'success' => true,
					'stats'   => array(
						'total'   => '0',
						'active'  => '0',
						'by_type' => array(),
					),
				),
				$this->status_controller()->get_status( null )
			);
		}

		public function test_status_stats_fail_when_the_first_query_fails_even_though_later_ones_succeed() {
			// wpdb clears last_error before each query, so the failure of the first
			// query is gone by the time the third has run.
			$this->wpdb->reads = array(
				array( null, "Table 'wp_storedash_discounts' doesn't exist" ),
				array( '5', '' ),
				array( array(), '' ),
			);

			try {
				$stats = ( new Discount_DB_Handler() )->get_status_stats();
			} catch ( \RuntimeException $e ) {
				$this->assertSame( "Table 'wp_storedash_discounts' doesn't exist", $e->getMessage() );
				$this->assertCount( 1, $this->error_logs() );
				return;
			}

			$this->fail( 'A failed count query was reported as stats: ' . json_encode( $stats ) );
		}

		public function test_status_stats_fail_when_the_last_query_fails() {
			$this->wpdb->reads = array(
				array( '10', '' ),
				array( '5', '' ),
				array( null, 'MySQL server has gone away' ),
			);

			$this->expectException( \RuntimeException::class );
			$this->expectExceptionMessage( 'MySQL server has gone away' );

			( new Discount_DB_Handler() )->get_status_stats();
		}

		public function test_status_route_answers_500_on_a_database_failure() {
			$this->wpdb->reads = array(
				array( null, "Table 'wp_storedash_discounts' doesn't exist" ),
				array( null, "Table 'wp_storedash_discounts' doesn't exist" ),
				array( null, "Table 'wp_storedash_discounts' doesn't exist" ),
			);

			$response = $this->status_controller()->get_status( null );

			$this->assertInstanceOf( \WP_Error::class, $response, 'A broken discounts table must not answer success with null counts.' );
			$this->assertSame( 'storedash_status_failed', $response->get_error_code() );
			$this->assertSame( array( 'status' => 500 ), $response->get_error_data() );
		}
	}
}
