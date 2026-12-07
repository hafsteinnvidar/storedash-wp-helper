<?php
/**
 * StoreDash_Activator only writes the version options that gate an upgrade.
 *
 * Dead writes this pins (helper audit 2026-12-07, CI-49): every schema run
 * wrote `storedash_waitlist_db_version` and `storedash_enquiry_db_version`,
 * but nothing — helper, dashboard, sync engine — ever read them. The waitlist
 * upgrades are gated on INFORMATION_SCHEMA probes instead, so the options
 * only looked like upgrade gates: bumping one would have changed nothing.
 *
 * The options that DO gate an upgrade ladder (`woodash_db_version`,
 * `storedash_discount_db_version`, `storedash_credit_db_version`) are pinned
 * here too, so removing the dead writes cannot disturb them.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/fixtures/child-php-runner.php';

/**
 * @covers StoreDash_Activator::activate
 */
class Activator_Version_OptionsTest extends TestCase {

	use SD_Runs_Child_Php;

	const HARNESS = __DIR__ . '/fixtures/activator-harness.php';

	const DEAD_OPTIONS = array( 'storedash_waitlist_db_version', 'storedash_enquiry_db_version' );

	private function written_option_names( array $result ): array {
		return array_values( array_unique( array_column( $result['option_writes'], 0 ) ) );
	}

	public function test_the_unread_waitlist_and_enquiry_version_options_are_not_written(): void {
		foreach ( array( true, false ) as $discount_table_exists ) {
			$result = $this->run_child_php( self::HARNESS, array( 'discount_table_exists' => $discount_table_exists ) );

			$this->assertNull( $result['error'] );
			foreach ( self::DEAD_OPTIONS as $option ) {
				$this->assertNotContains( $option, $this->written_option_names( $result ) );
			}
		}
	}

	public function test_rows_left_by_older_versions_are_not_touched(): void {
		$result = $this->run_child_php(
			self::HARNESS,
			array(
				'options' => array(
					'storedash_waitlist_db_version' => '1.3.0',
					'storedash_enquiry_db_version'  => '1.0.0',
				),
			)
		);

		$this->assertSame( array(), $result['option_deletes'], 'activation never deletes options' );
		$this->assertSame( '1.3.0', $result['options']['storedash_waitlist_db_version'] );
		$this->assertSame( '1.0.0', $result['options']['storedash_enquiry_db_version'] );
	}

	public function test_an_existing_install_still_walks_every_upgrade_ladder(): void {
		$result = $this->run_child_php( self::HARNESS, array( 'discount_table_exists' => true ) );

		$this->assertSame(
			array(
				array( 'storedash_credit_db_version', '1.1.0' ),
				array( 'storedash_credit_db_version', '1.2.0' ),
				array( 'woodash_db_version', '1.2' ),
				array( 'woodash_db_version', '1.3' ),
				array( 'storedash_discount_db_version', '1.1.0' ),
				array( 'storedash_discount_db_version', '1.2.0' ),
				array( 'storedash_discount_db_version', '1.3.0' ),
				array( 'storedash_discount_db_version', '1.4.0' ),
				array( 'storedash_discount_db_version', '1.5.0' ),
				array( 'storedash_discount_db_version', '1.6.0' ),
			),
			$result['option_writes']
		);
	}

	public function test_a_fresh_install_still_records_the_latest_discount_schema_directly(): void {
		$result = $this->run_child_php( self::HARNESS, array( 'discount_table_exists' => false ) );

		$this->assertSame(
			array(
				array( 'storedash_discount_db_version', '1.6.0' ),
				array( 'storedash_credit_db_version', '1.1.0' ),
				array( 'storedash_credit_db_version', '1.2.0' ),
				array( 'woodash_db_version', '1.2' ),
				array( 'woodash_db_version', '1.3' ),
			),
			$result['option_writes']
		);
	}

	public function test_an_up_to_date_install_writes_no_version_option_at_all(): void {
		$result = $this->run_child_php(
			self::HARNESS,
			array(
				'options' => array(
					'storedash_discount_db_version' => '1.6.0',
					'woodash_db_version'            => '1.3',
					'storedash_credit_db_version'   => '1.2.0',
				),
			)
		);

		$this->assertSame( array(), $result['option_writes'] );
	}

	public function test_every_table_is_still_created_and_the_cart_cron_scheduled(): void {
		$result = $this->run_child_php( self::HARNESS );

		$this->assertSame(
			array(
				'wp_woodash_carts',
				'wp_storedash_discounts',
				'wp_storedash_product_waitlist',
				'wp_storedash_product_enquiries',
				'wp_storedash_customer_tokens',
				'wp_storedash_credit_ledger',
				'wp_storedash_credit_rules',
				'wp_storedash_gift_cards',
				'wp_storedash_gift_card_ledger',
			),
			$result['tables']
		);
		$this->assertSame( array( array( 'woodash_ten_minutes', 'woodash_check_abandoned_carts' ) ), $result['cron'] );
	}
}
