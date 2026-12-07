<?php
/**
 * Every WP-Cron event the plugin schedules is removed on deactivation and on
 * a clean uninstall.
 *
 * Drift this pins (helper audit 2026-12-07, CI-149): the two hand-kept lists
 * had grown apart. Deactivation did not clear the hourly checkout-funnel flush
 * (`storedash_checkout_hourly_flush`) — and uninstall only cleans up when the
 * merchant opted into a clean uninstall — so after a normal deactivate +
 * delete that event stayed in the cron option for good, firing with no
 * handler. Uninstall in turn missed the hourly SEO flush.
 *
 * The guard reads the scheduling calls from the plugin source, so a new
 * recurring event that is not added to both lists fails here.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/fixtures/child-php-runner.php';

/**
 * @covers StoreDash_Deactivator::deactivate
 */
class Cron_Cleanup_ListsTest extends TestCase {

	use SD_Runs_Child_Php;

	const HARNESS = __DIR__ . '/fixtures/deactivate-uninstall-harness.php';

	/**
	 * One-shot events scheduled WITH arguments (one per cart token). They run
	 * once within the throttle window and remove themselves, and
	 * wp_clear_scheduled_hook( $hook ) cannot match their arguments anyway.
	 */
	const SELF_CLEARING_SINGLE_EVENTS = array( 'storedash_flush_cart_webhook' );

	/**
	 * Hooks the plugin schedules, read from its source.
	 *
	 * @return string[] Unique hook names.
	 */
	private function scheduled_hooks(): array {
		$root  = dirname( __DIR__, 2 );
		$files = array( $root . '/storedash.php' );
		$tree  = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/inc', FilesystemIterator::SKIP_DOTS ) );
		foreach ( $tree as $file ) {
			if ( 'php' === $file->getExtension() ) {
				$files[] = $file->getPathname();
			}
		}

		$hooks = array();
		foreach ( $files as $path ) {
			$source = (string) file_get_contents( $path );
			if ( false === strpos( $source, 'wp_schedule_' ) ) {
				continue;
			}
			foreach ( explode( "\n", $source ) as $number => $line ) {
				if ( ! preg_match( '/\bwp_schedule_(single_)?event\(/', $line ) || preg_match( '/^\s*(\*|\/\/)/', $line ) || false !== strpos( $line, 'function_exists' ) ) {
					continue;
				}
				// The hook is the last plugin-prefixed string or class constant on the line.
				$this->assertSame(
					1,
					preg_match( '/.*(?:\'((?:storedash|woodash)_[a-z0-9_]+)\'|self::([A-Z_]+))/', $line, $m ),
					sprintf( 'cannot read the hook name at %s:%d — teach this test the new call shape', $path, $number + 1 )
				);
				if ( ! empty( $m[2] ) ) {
					$this->assertSame(
						1,
						preg_match( '/const ' . $m[2] . '\s*=\s*\'([^\']+)\'/', $source, $c ),
						sprintf( 'cannot resolve self::%s in %s', $m[2], $path )
					);
					$hooks[] = $c[1];
				} else {
					$hooks[] = $m[1];
				}
			}
		}

		return array_values( array_unique( $hooks ) );
	}

	private function cleared_on( string $run ): array {
		$result = $this->run_child_php( self::HARNESS, array( 'run' => $run ) );
		return $result['cron_cleared'];
	}

	public function test_the_source_scan_finds_the_known_events(): void {
		$hooks = $this->scheduled_hooks();

		foreach ( array( 'woodash_check_abandoned_carts', 'woodash_purge_expired_carts', 'storedash_purge_customer_tokens', 'storedash_credit_expire', 'storedash_update_check', 'storedash_seo_hourly_flush', 'storedash_checkout_hourly_flush', 'storedash_flush_cart_webhook' ) as $known ) {
			$this->assertContains( $known, $hooks );
		}
	}

	public function test_deactivation_clears_every_scheduled_event(): void {
		$cleared = $this->cleared_on( 'deactivate' );

		foreach ( array_diff( $this->scheduled_hooks(), self::SELF_CLEARING_SINGLE_EVENTS ) as $hook ) {
			$this->assertContains( $hook, $cleared, "$hook is scheduled by the plugin but not cleared on deactivation" );
		}
	}

	public function test_clean_uninstall_clears_every_scheduled_event(): void {
		$cleared = $this->cleared_on( 'uninstall' );

		foreach ( array_diff( $this->scheduled_hooks(), self::SELF_CLEARING_SINGLE_EVENTS ) as $hook ) {
			$this->assertContains( $hook, $cleared, "$hook is scheduled by the plugin but not cleared on uninstall" );
		}
	}

	public function test_both_lists_clear_the_same_hooks(): void {
		$deactivate = $this->cleared_on( 'deactivate' );
		$uninstall  = $this->cleared_on( 'uninstall' );
		sort( $deactivate );
		sort( $uninstall );

		$this->assertSame( $uninstall, $deactivate );
		$this->assertSame( $deactivate, array_values( array_unique( $deactivate ) ), 'no hook listed twice' );
	}

	public function test_legacy_hooks_of_removed_features_stay_on_both_lists(): void {
		$legacy = array(
			'storedash_check_abandoned_carts',
			'storedash_check_discount_schedules',
			'woodash_check_discount_schedules',
			'storedash_sync_discount_usage',
			'woodash_sync_discount_usage',
			'woodash_sync_carts_batch',
			'storedash_sync_recommendation_tracking',
		);

		foreach ( array( 'deactivate', 'uninstall' ) as $run ) {
			$cleared = $this->cleared_on( $run );
			foreach ( $legacy as $hook ) {
				$this->assertContains( $hook, $cleared, "$hook must still be cleared on $run" );
			}
		}
	}

	public function test_uninstall_without_the_clean_uninstall_opt_in_touches_nothing(): void {
		$result = $this->run_child_php(
			self::HARNESS,
			array(
				'run'             => 'uninstall',
				'clean_uninstall' => false,
			)
		);

		$this->assertSame( array(), $result['cron_cleared'] );
		$this->assertSame( array(), $result['queries'] );
		$this->assertSame( array(), $result['option_deletes'] );
	}

	public function test_clean_uninstall_still_removes_exactly_the_same_data(): void {
		$result = $this->run_child_php( self::HARNESS, array( 'run' => 'uninstall' ) );

		$this->assertSame(
			array(
				'DROP TABLE IF EXISTS wp_woodash_carts',
				'DROP TABLE IF EXISTS wp_storedash_carts',
				'DROP TABLE IF EXISTS wp_storedash_discounts',
				'DROP TABLE IF EXISTS wp_storedash_discount_products',
				'DROP TABLE IF EXISTS wp_storedash_product_waitlist',
				'DROP TABLE IF EXISTS wp_storedash_product_enquiries',
				'DROP TABLE IF EXISTS wp_storedash_customer_tokens',
				'DROP TABLE IF EXISTS wp_storedash_webhook_logs',
				'DROP TABLE IF EXISTS wp_storedash_credit_ledger',
				'DROP TABLE IF EXISTS wp_storedash_credit_rules',
				'DROP TABLE IF EXISTS wp_storedash_gift_cards',
				'DROP TABLE IF EXISTS wp_storedash_gift_card_ledger',
			),
			array_slice( $result['queries'], 0, 12 )
		);
		$this->assertCount( 15, $result['queries'], '12 table drops + options, transients and user meta' );
		$this->assertSame( array( 'storedash_clean_uninstall' ), $result['option_deletes'] );
		$this->assertSame( 1, $result['cache_flush'] );
	}
}
