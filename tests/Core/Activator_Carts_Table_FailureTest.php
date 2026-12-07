<?php
/**
 * A carts table that could not be created is reported, not passed over in silence.
 *
 * Gap this pins (helper audit 2026-12-07, CI-130): the carts table was the
 * only one whose dbDelta() result was never looked at. When the CREATE failed
 * (index-length limit on an old MySQL / MariaDB, missing CREATE privilege)
 * nothing was logged, and every later cart write failed with only a raw wpdb
 * line in the PHP error log — cart tracking and recovery were dead with no
 * Storedash-level signal.
 *
 * Reporting only: the failure does not stop activation, the other tables are
 * still created and the cron is still scheduled. Whether a failed run should
 * also hold back the schema-version stamp and retry is an open decision.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/fixtures/child-php-runner.php';

/**
 * @covers StoreDash_Activator::activate
 */
class Activator_Carts_Table_FailureTest extends TestCase {

	use SD_Runs_Child_Php;

	const HARNESS = __DIR__ . '/fixtures/activator-harness.php';

	const ALL_TABLES = array(
		'wp_woodash_carts',
		'wp_storedash_discounts',
		'wp_storedash_product_waitlist',
		'wp_storedash_product_enquiries',
		'wp_storedash_customer_tokens',
		'wp_storedash_credit_ledger',
		'wp_storedash_credit_rules',
		'wp_storedash_gift_cards',
		'wp_storedash_gift_card_ledger',
	);

	/** Error-level log lines only. */
	private function errors( array $result ): array {
		$errors = array();
		foreach ( $result['logs'] as $log ) {
			if ( 'error' === $log[0] ) {
				$errors[] = $log[1];
			}
		}
		return $errors;
	}

	private function assert_activation_completed( array $result ): void {
		$this->assertNull( $result['error'], 'activation must not throw' );
		$this->assertSame( self::ALL_TABLES, $result['tables'], 'the other tables are still created' );
		$this->assertSame( array( array( 'woodash_ten_minutes', 'woodash_check_abandoned_carts' ) ), $result['cron'] );
	}

	public function test_a_healthy_carts_table_logs_no_error(): void {
		$result = $this->run_child_php( self::HARNESS );

		$this->assertSame( array(), $this->errors( $result ) );
		$this->assert_activation_completed( $result );
	}

	public function test_a_missing_carts_table_is_logged_as_an_error(): void {
		$result = $this->run_child_php( self::HARNESS, array( 'carts_table_missing' => true ) );

		$errors = $this->errors( $result );
		$this->assertCount( 1, $errors );
		$this->assertStringContainsString( 'wp_woodash_carts', $errors[0] );
		$this->assert_activation_completed( $result );
	}

	public function test_the_database_error_of_the_carts_create_is_logged(): void {
		$result = $this->run_child_php(
			self::HARNESS,
			array(
				'carts_table_missing' => true,
				'carts_db_error'      => 'Specified key was too long; max key length is 767 bytes',
			)
		);

		$errors = implode( "\n", $this->errors( $result ) );
		$this->assertStringContainsString( 'Specified key was too long', $errors );
		$this->assertStringContainsString( 'wp_woodash_carts', $errors );
		$this->assert_activation_completed( $result );
	}

	public function test_a_failed_alter_on_an_existing_carts_table_is_logged(): void {
		$result = $this->run_child_php( self::HARNESS, array( 'carts_db_error' => 'Duplicate key name' ) );

		$errors = $this->errors( $result );
		$this->assertCount( 1, $errors );
		$this->assertStringContainsString( 'Duplicate key name', $errors[0] );
		$this->assert_activation_completed( $result );
	}

	public function test_the_activation_hook_without_the_plugin_logger_still_completes(): void {
		// register_activation_hook runs before plugins_loaded: StoreDash_Helpers is not loaded.
		$result = $this->run_child_php(
			self::HARNESS,
			array(
				'carts_table_missing' => true,
				'helpers_loaded'      => false,
				'init_done'           => true,
			)
		);

		$this->assert_activation_completed( $result );
	}
}
