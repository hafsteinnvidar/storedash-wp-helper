<?php
/**
 * Diagnostics → "Storedash Database Tables" (StoreDash_Admin::get_database_info()).
 *
 * Pins:
 * - The list is the set of tables StoreDash_Activator creates, read from the
 *   activator's CREATE TABLE statements — so a table dbDelta failed to create
 *   (the rewards-credit and gift-card ledgers included) shows as Missing, and
 *   a new table cannot be forgotten here.
 * - The cart table has two possible names (`woodash_carts` on installs older
 *   than the rename, `storedash_carts` otherwise). Only the one in use is
 *   listed, so a healthy store has no "Missing" row.
 * - Row counts are exact (COUNT(*)), never InnoDB's estimate.
 * - Whether a table exists is read from the SHOW TABLE STATUS rows the
 *   method already fetches for the database size; a per-table lookup only
 *   runs for a table that listing does not contain.
 *
 * @package StoreDash\Tests\Admin
 */

require_once __DIR__ . '/Admin_Test_Case.php';

/**
 * @covers StoreDash_Admin
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class Admin_Database_TablesTest extends Admin_Test_Case {

	/**
	 * Unprefixed names of the tables StoreDash_Activator creates, derived from
	 * its CREATE TABLE statements.
	 *
	 * @param string $cart_table Unprefixed name storedash_get_cart_table_name() resolves to.
	 * @return string[] Sorted.
	 */
	private function tables_the_activator_creates( string $cart_table = 'storedash_carts' ): array {
		$source = file_get_contents( self::plugin_path( 'inc/core/class-storedash-activator.php' ) );
		preg_match_all( '/CREATE TABLE \{?\$(\w+)\}?(\w*) \(/', $source, $statements, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );

		$names = array();
		foreach ( $statements as $statement ) {
			$variable = $statement[1][0];
			$suffix   = $statement[2][0];

			// The variable's last assignment before the statement.
			preg_match_all( '/\$' . $variable . '\s*=\s*([^;]+);/', substr( $source, 0, $statement[0][1] ), $assignments );
			$this->assertNotEmpty( $assignments[1], "no assignment found for \$$variable" );
			$value = trim( end( $assignments[1] ) );

			if ( 'storedash_get_cart_table_name()' === $value ) {
				$names[] = $cart_table;
			} elseif ( preg_match( '/^\$wpdb->prefix \. \'(\w+)\'$/', $value, $literal ) ) {
				$names[] = $literal[1] . $suffix;
			} else {
				$this->fail( "cannot read the table name from: \$$variable = $value" );
			}
		}

		sort( $names );
		return $names;
	}

	/**
	 * A store where every activator table exists, each with $rows rows.
	 */
	private function create_all_tables( string $cart_table = 'storedash_carts', int $rows = 3 ): void {
		$GLOBALS['__admin']['cart_table'] = 'wp_' . $cart_table;
		// Unrelated tables, so the listing is not just the plugin's own.
		$this->wpdb->tables = array(
			'wp_options' => 200,
			'wp_posts'   => 5000,
		);
		foreach ( $this->tables_the_activator_creates( $cart_table ) as $name ) {
			$this->wpdb->tables[ 'wp_' . $name ] = $rows;
		}
	}

	/**
	 * @return array The `storedash_tables` part of the database info.
	 */
	private function listed_tables(): array {
		$info = $this->call_private( $this->admin(), 'get_database_info' );
		return $info['storedash_tables'];
	}

	public function test_activator_tables_are_found_in_its_source(): void {
		$names = $this->tables_the_activator_creates();

		// The two ledgers are the reason this diagnostic matters: they hold money.
		$this->assertContains( 'storedash_credit_ledger', $names );
		$this->assertContains( 'storedash_gift_card_ledger', $names );
		$this->assertContains( 'storedash_carts', $names );
		$this->assertGreaterThanOrEqual( 9, count( $names ) );
	}

	public function test_lists_exactly_the_tables_the_activator_creates(): void {
		$this->create_all_tables();

		$listed = array_keys( $this->listed_tables() );
		sort( $listed );

		$this->assertSame( $this->tables_the_activator_creates(), $listed );
	}

	public function test_healthy_store_has_no_missing_table(): void {
		$this->create_all_tables();

		$missing = array_keys(
			array_filter(
				$this->listed_tables(),
				static function ( $table ) {
					return ! $table['exists'];
				}
			)
		);

		$this->assertSame( array(), $missing );
	}

	public function test_store_on_the_legacy_cart_table_lists_only_that_name(): void {
		$this->create_all_tables( 'woodash_carts' );

		$tables = $this->listed_tables();

		$this->assertArrayHasKey( 'woodash_carts', $tables );
		$this->assertTrue( $tables['woodash_carts']['exists'] );
		$this->assertArrayNotHasKey( 'storedash_carts', $tables, 'the unused cart table name must not be listed (it showed as Missing)' );

		$listed = array_keys( $tables );
		sort( $listed );
		$this->assertSame( $this->tables_the_activator_creates( 'woodash_carts' ), $listed );
	}

	/**
	 * @dataProvider money_tables
	 */
	public function test_a_missing_money_table_is_reported( string $table ): void {
		$this->create_all_tables();
		unset( $this->wpdb->tables[ 'wp_' . $table ] );

		$tables = $this->listed_tables();

		$this->assertArrayHasKey( $table, $tables );
		$this->assertFalse( $tables[ $table ]['exists'] );
		$this->assertSame( 0, $tables[ $table ]['row_count'] );
		$this->assertTrue( $tables['storedash_discounts']['exists'], 'other tables are unaffected' );
	}

	public function money_tables(): array {
		return array(
			'rewards credit ledger' => array( 'storedash_credit_ledger' ),
			'rewards credit rules'  => array( 'storedash_credit_rules' ),
			'gift cards'            => array( 'storedash_gift_cards' ),
			'gift card ledger'      => array( 'storedash_gift_card_ledger' ),
		);
	}

	public function test_every_table_has_a_description(): void {
		$this->create_all_tables();

		foreach ( $this->listed_tables() as $name => $table ) {
			$this->assertNotSame( '', trim( (string) $table['description'] ), "$name has no description" );
		}
	}

	public function test_row_counts_are_exact_not_the_engine_estimate(): void {
		$this->create_all_tables( 'storedash_carts', 1234 );
		// InnoDB's `Rows` in SHOW TABLE STATUS is an estimate and can be far off.
		foreach ( array_keys( $this->wpdb->tables ) as $name ) {
			$this->wpdb->estimated_rows[ $name ] = 999999;
		}

		$tables = $this->listed_tables();

		foreach ( $tables as $name => $table ) {
			$this->assertSame( 1234, $table['row_count'], "$name must show its exact row count" );
		}
		$this->assertCount( count( $tables ), $this->wpdb->queries_starting_with( 'SELECT COUNT(*)' ), 'one exact COUNT(*) per existing table' );
	}

	public function test_database_summary_is_unchanged(): void {
		$this->create_all_tables();

		$info = $this->call_private( $this->admin(), 'get_database_info' );

		$this->assertSame( '8.0.36', $info['version'] );
		$this->assertSame( 'shop', $info['name'] );
		$this->assertSame( 'utf8mb4', $info['charset'] );
		$this->assertSame( 'utf8mb4_unicode_ci', $info['collate'] );
		$this->assertSame( count( $this->wpdb->tables ), $info['table_count'] );
		$this->assertSame( count( $this->wpdb->tables ) * 32768, $info['size_bytes'] );
	}

	public function test_existence_is_read_from_the_table_status_listing(): void {
		$this->create_all_tables();

		$this->listed_tables();

		$this->assertCount( 1, $this->wpdb->queries_starting_with( 'SHOW TABLE STATUS' ) );
		$this->assertSame( array(), $this->wpdb->queries_starting_with( 'SHOW TABLES LIKE' ), 'no per-table existence query when the status listing already names the table' );
	}

	public function test_a_table_missing_from_the_listing_is_looked_up_directly(): void {
		$this->create_all_tables();
		unset( $this->wpdb->tables['wp_storedash_gift_cards'] );

		$tables = $this->listed_tables();

		$this->assertFalse( $tables['storedash_gift_cards']['exists'] );
		$this->assertSame(
			array( "SHOW TABLES LIKE 'wp_storedash_gift_cards'" ),
			$this->wpdb->queries_starting_with( 'SHOW TABLES LIKE' )
		);
		$this->assertNotContains( 'SELECT COUNT(*) FROM `wp_storedash_gift_cards`', $this->wpdb->queries, 'a missing table is never counted' );
	}

	public function test_a_table_the_listing_omits_but_that_exists_still_shows_as_existing(): void {
		// E.g. a multi-database setup where SHOW TABLE STATUS answers from
		// another database than the one holding the plugin's tables.
		$this->create_all_tables( 'storedash_carts', 7 );
		$this->wpdb->status_names = array( 'wp_options', 'wp_posts' );

		foreach ( $this->listed_tables() as $name => $table ) {
			$this->assertTrue( $table['exists'], "$name exists and must not be reported Missing" );
			$this->assertSame( 7, $table['row_count'] );
		}
	}

	public function test_existence_still_works_when_the_status_listing_fails(): void {
		$this->create_all_tables();
		unset( $this->wpdb->tables['wp_storedash_product_waitlist'] );
		$this->wpdb->status_names = false;

		$info   = $this->call_private( $this->admin(), 'get_database_info' );
		$tables = $info['storedash_tables'];

		$this->assertSame( 0, $info['table_count'] );
		$this->assertFalse( $tables['storedash_product_waitlist']['exists'] );
		$this->assertTrue( $tables['storedash_carts']['exists'] );
		$this->assertTrue( $tables['storedash_credit_ledger']['exists'] );
		$this->assertSame( 3, $tables['storedash_credit_ledger']['row_count'] );
	}
}
