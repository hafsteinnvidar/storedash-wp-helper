<?php
/**
 * Scheduled publish: the `_storedash_schedule_publish` / `_storedash_publish_date_gmt`
 * meta markers on a product REST write become a WordPress `future` post.
 *
 * Pins the marker parsing (which flag values count, which dates are accepted,
 * the UTC conversion) through the `woocommerce_rest_insert_product_object`
 * callback, with the WordPress post writes captured by stubs.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Products\Products_Manager;

require_once __DIR__ . '/../../inc/Products/Products_Manager.php';

// Captured WordPress writes. Reset in setUp.
$GLOBALS['__schedule_post_updates']  = array();
$GLOBALS['__schedule_meta_deletes']  = array();
$GLOBALS['__schedule_update_result'] = null;

if ( ! function_exists( 'get_date_from_gmt' ) ) {
	// Site-local time; the suite models a store on UTC+2.
	function get_date_from_gmt( $date_string, $format = 'Y-m-d H:i:s' ) {
		return gmdate( $format, strtotime( $date_string . ' UTC' ) + 2 * 3600 );
	}
}

if ( ! function_exists( 'wp_update_post' ) ) {
	function wp_update_post( $postarr = array(), $wp_error = false ) {
		$GLOBALS['__schedule_post_updates'][] = array( $postarr, $wp_error );
		return null === $GLOBALS['__schedule_update_result'] ? $postarr['ID'] : $GLOBALS['__schedule_update_result'];
	}
}

if ( ! function_exists( 'delete_post_meta' ) ) {
	function delete_post_meta( $post_id, $meta_key, $meta_value = '' ) {
		$GLOBALS['__schedule_meta_deletes'][] = array( $post_id, $meta_key );
		return true;
	}
}

/**
 * WP_REST_Request double: only `get_param()` is read.
 */
class Schedule_Test_Request {
	/** @var array */
	private $params;

	public function __construct( array $params ) {
		$this->params = $params;
	}

	public function get_param( $key ) {
		return $this->params[ $key ] ?? null;
	}
}

/**
 * WC_Product double: id + captured status.
 */
class Schedule_Test_Product {
	/** @var int */
	private $id;
	/** @var string|null */
	public $status = null;

	public function __construct( int $id ) {
		$this->id = $id;
	}

	public function get_id() {
		return $this->id;
	}

	public function set_status( $status ) {
		$this->status = $status;
	}
}

/**
 * @covers \StoreDash\Products\Products_Manager
 */
class Products_Manager_Scheduled_PublishTest extends TestCase {

	private const FLAG = '_storedash_schedule_publish';
	private const DATE = '_storedash_publish_date_gmt';

	/** @var string */
	private $timezone;

	protected function setUp(): void {
		$GLOBALS['__schedule_post_updates']  = array();
		$GLOBALS['__schedule_meta_deletes']  = array();
		$GLOBALS['__schedule_update_result'] = null;
		StoreDash_Helpers::$logs             = array();

		// WordPress always runs PHP on UTC; a date without an offset is read as UTC.
		$this->timezone = date_default_timezone_get();
		date_default_timezone_set( 'UTC' );
	}

	protected function tearDown(): void {
		date_default_timezone_set( $this->timezone );
	}

	/**
	 * Run the save hook and return the product double.
	 *
	 * @param mixed $meta_data Request `meta_data` value.
	 */
	private function save( $meta_data, int $product_id = 42 ): Schedule_Test_Product {
		$product = new Schedule_Test_Product( $product_id );
		$request = new Schedule_Test_Request( null === $meta_data ? array() : array( 'meta_data' => $meta_data ) );

		( new Products_Manager() )->handle_scheduled_publish_on_save( $product, $request, false );

		return $product;
	}

	private static function markers( $flag, $date ): array {
		return array(
			array( 'key' => self::FLAG, 'value' => $flag ),
			array( 'key' => self::DATE, 'value' => $date ),
		);
	}

	/** The `post_date_gmt` handed to wp_update_post, or null when nothing was scheduled. */
	private static function scheduled_gmt(): ?string {
		return $GLOBALS['__schedule_post_updates'][0][0]['post_date_gmt'] ?? null;
	}

	// ---- The payload the dashboard sends -------------------------------------

	public function test_yes_flag_with_iso_utc_date_schedules_the_product(): void {
		$product = $this->save(
			array(
				array( 'key' => '_other_meta', 'value' => 'kept' ),
				array( 'key' => self::FLAG, 'value' => 'yes' ),
				array( 'key' => self::DATE, 'value' => '2026-04-01T10:00:00.000Z' ),
			)
		);

		$this->assertSame(
			array(
				array(
					array(
						'ID'            => 42,
						'post_status'   => 'future',
						'post_date'     => '2026-04-01 12:00:00',
						'post_date_gmt' => '2026-04-01 10:00:00',
					),
					true,
				),
			),
			$GLOBALS['__schedule_post_updates']
		);
		$this->assertSame( 'future', $product->status );
		$this->assertSame(
			array(
				array( 42, self::FLAG ),
				array( 42, self::DATE ),
			),
			$GLOBALS['__schedule_meta_deletes']
		);
		// Nothing went wrong, so nothing above debug level is logged.
		$this->assertSame( array(), array_diff( array_column( StoreDash_Helpers::$logs, 'level' ), array( 'info' ) ) );
	}

	// ---- Flag values -----------------------------------------------------------

	/**
	 * @dataProvider truthy_flags
	 */
	public function test_truthy_flag_values_schedule( $flag ): void {
		$this->save( self::markers( $flag, '2026-04-01T10:00:00Z' ) );

		$this->assertSame( '2026-04-01 10:00:00', self::scheduled_gmt() );
	}

	public function truthy_flags(): array {
		return array(
			'yes'          => array( 'yes' ),
			'string true'  => array( 'true' ),
			'boolean true' => array( true ),
			'integer 1'    => array( 1 ),
			'string 1'     => array( '1' ),
		);
	}

	/**
	 * @dataProvider falsy_flags
	 */
	public function test_other_flag_values_do_not_schedule( $flag ): void {
		$product = $this->save( self::markers( $flag, '2026-04-01T10:00:00Z' ) );

		$this->assertSame( array(), $GLOBALS['__schedule_post_updates'] );
		$this->assertSame( array(), $GLOBALS['__schedule_meta_deletes'] );
		$this->assertNull( $product->status );
	}

	public function falsy_flags(): array {
		return array(
			'no'            => array( 'no' ),
			'string false'  => array( 'false' ),
			'boolean false' => array( false ),
			'integer 0'     => array( 0 ),
			'empty string'  => array( '' ),
			'null'          => array( null ),
			// The allow-list is strict: other casings and types are not accepted.
			'uppercase YES' => array( 'YES' ),
			'float 1.0'     => array( 1.0 ),
			'integer 2'     => array( 2 ),
		);
	}

	public function test_flag_without_value_key_does_not_schedule(): void {
		$this->save(
			array(
				array( 'key' => self::FLAG ),
				array( 'key' => self::DATE, 'value' => '2026-04-01T10:00:00Z' ),
			)
		);

		$this->assertSame( array(), $GLOBALS['__schedule_post_updates'] );
	}

	public function test_last_flag_entry_wins(): void {
		$this->save(
			array(
				array( 'key' => self::FLAG, 'value' => 'yes' ),
				array( 'key' => self::DATE, 'value' => '2026-04-01T10:00:00Z' ),
				array( 'key' => self::FLAG, 'value' => 'no' ),
			)
		);
		$this->assertSame( array(), $GLOBALS['__schedule_post_updates'] );

		$this->save(
			array(
				array( 'key' => self::FLAG, 'value' => 'no' ),
				array( 'key' => self::DATE, 'value' => '2026-04-01T10:00:00Z' ),
				array( 'key' => self::FLAG, 'value' => 'yes' ),
			)
		);
		$this->assertSame( '2026-04-01 10:00:00', self::scheduled_gmt() );
	}

	// ---- Date values -----------------------------------------------------------

	/**
	 * @dataProvider accepted_dates
	 */
	public function test_date_is_converted_to_a_gmt_mysql_datetime( string $date, string $expected_gmt ): void {
		$this->save( self::markers( 'yes', $date ) );

		$this->assertSame( $expected_gmt, self::scheduled_gmt() );
	}

	public function accepted_dates(): array {
		return array(
			'ISO with milliseconds and Z' => array( '2026-04-01T10:00:00.000Z', '2026-04-01 10:00:00' ),
			'ISO with Z'                  => array( '2026-04-01T10:00:00Z', '2026-04-01 10:00:00' ),
			'ISO with positive offset'    => array( '2026-04-01T12:30:00+02:00', '2026-04-01 10:30:00' ),
			'ISO with negative offset'    => array( '2026-03-31T22:00:00-05:00', '2026-04-01 03:00:00' ),
			'MySQL datetime (read as UTC)' => array( '2026-04-01 10:00:00', '2026-04-01 10:00:00' ),
			'surrounding whitespace'      => array( "  2026-04-01T10:00:00Z \n", '2026-04-01 10:00:00' ),
		);
	}

	/**
	 * @dataProvider ignored_dates
	 */
	public function test_missing_or_blank_date_does_not_schedule( $date ): void {
		$product = $this->save( self::markers( 'yes', $date ) );

		$this->assertSame( array(), $GLOBALS['__schedule_post_updates'] );
		$this->assertNull( $product->status );
		$this->assertSame( array(), StoreDash_Helpers::$logs );
	}

	public function ignored_dates(): array {
		return array(
			'empty string'    => array( '' ),
			'whitespace only' => array( "  \t " ),
			'null'            => array( null ),
			'integer'         => array( 1775037600 ),
			'array'           => array( array( '2026-04-01T10:00:00Z' ) ),
		);
	}

	public function test_unparseable_date_is_logged_and_does_not_schedule(): void {
		$product = $this->save( self::markers( 'yes', 'next blursday' ) );

		$this->assertSame( array(), $GLOBALS['__schedule_post_updates'] );
		$this->assertNull( $product->status );
		$this->assertCount( 1, StoreDash_Helpers::$logs );
		$this->assertSame( 'warning', StoreDash_Helpers::$logs[0]['level'] );
		$this->assertStringContainsString( 'next blursday', StoreDash_Helpers::$logs[0]['message'] );
	}

	public function test_date_without_flag_does_not_schedule(): void {
		$this->save( array( array( 'key' => self::DATE, 'value' => '2026-04-01T10:00:00Z' ) ) );

		$this->assertSame( array(), $GLOBALS['__schedule_post_updates'] );
	}

	public function test_flag_without_date_does_not_schedule(): void {
		$this->save( array( array( 'key' => self::FLAG, 'value' => 'yes' ) ) );

		$this->assertSame( array(), $GLOBALS['__schedule_post_updates'] );
	}

	public function test_last_usable_date_wins_and_a_later_blank_one_is_ignored(): void {
		$this->save(
			array(
				array( 'key' => self::FLAG, 'value' => 'yes' ),
				array( 'key' => self::DATE, 'value' => '2026-04-01T10:00:00Z' ),
				array( 'key' => self::DATE, 'value' => '2026-05-02T08:15:00Z' ),
				array( 'key' => self::DATE, 'value' => '  ' ),
			)
		);

		$this->assertSame( '2026-05-02 08:15:00', self::scheduled_gmt() );
	}

	// ---- Malformed meta_data ---------------------------------------------------

	/**
	 * @dataProvider non_array_meta_data
	 */
	public function test_non_array_meta_data_does_not_schedule( $meta_data ): void {
		$this->save( $meta_data );

		$this->assertSame( array(), $GLOBALS['__schedule_post_updates'] );
	}

	public function non_array_meta_data(): array {
		return array(
			'absent' => array( null ),
			'string' => array( 'yes' ),
			'true'   => array( true ),
			'object' => array( (object) array( 'key' => self::FLAG, 'value' => 'yes' ) ),
		);
	}

	public function test_malformed_entries_are_skipped(): void {
		$this->save(
			array(
				'not an entry',
				null,
				array( 'value' => 'no key here' ),
				(object) array( 'key' => self::FLAG, 'value' => 'no' ),
				array( 'key' => self::FLAG, 'value' => 'yes' ),
				array( 'key' => self::DATE, 'value' => '2026-04-01T10:00:00Z' ),
			)
		);

		$this->assertSame( '2026-04-01 10:00:00', self::scheduled_gmt() );
	}

	// ---- Save hook -------------------------------------------------------------

	public function test_unsaved_product_is_not_scheduled(): void {
		$product = $this->save( self::markers( 'yes', '2026-04-01T10:00:00Z' ), 0 );

		$this->assertSame( array(), $GLOBALS['__schedule_post_updates'] );
		$this->assertNull( $product->status );
	}

	public function test_failed_post_update_is_logged_and_keeps_the_markers(): void {
		$GLOBALS['__schedule_update_result'] = new WP_Error( 'db_update_error', 'Could not update post in the database.' );

		$product = $this->save( self::markers( 'yes', '2026-04-01T10:00:00Z' ) );

		$this->assertCount( 1, $GLOBALS['__schedule_post_updates'] );
		$this->assertSame( array(), $GLOBALS['__schedule_meta_deletes'] );
		$this->assertNull( $product->status );
		$this->assertCount( 1, StoreDash_Helpers::$logs );
		$this->assertSame( 'error', StoreDash_Helpers::$logs[0]['level'] );
		$this->assertStringContainsString( 'Could not update post in the database.', StoreDash_Helpers::$logs[0]['message'] );
	}
}
