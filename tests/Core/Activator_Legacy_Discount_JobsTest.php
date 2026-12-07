<?php
/**
 * The discount schema 1.6.0 step really cancels the legacy Action Scheduler jobs.
 *
 * Until 1.26.0 the plugin queued one `storedash_activate_discount` and one
 * `storedash_deactivate_discount` job per scheduled discount. Their handlers
 * are gone, so the 1.6.0 step cancels whatever is still pending.
 *
 * Bug this pins (helper audit 2026-12-07, CI-144): on a plugin UPDATE the
 * step runs from `plugins_loaded`, before `init`. Action Scheduler's data
 * store is only initialized on `init` (priority 1); before that
 * as_unschedule_all_actions() cancels nothing and raises a _doing_it_wrong
 * notice. The step was stamped as done anyway, so the jobs stayed queued and
 * later failed with "no callbacks registered".
 *
 * The cancel now waits for `init` when `init` has not run yet, and still runs
 * right away on a real activation (the activation hook fires after `init`).
 * Only these two hook names are ever cancelled, and without WooCommerce's
 * queue the step does nothing.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/fixtures/child-php-runner.php';

/**
 * @covers StoreDash_Activator::activate
 */
class Activator_Legacy_Discount_JobsTest extends TestCase {

	use SD_Runs_Child_Php;

	const HARNESS = __DIR__ . '/fixtures/activator-harness.php';

	const LEGACY_HOOKS = array( 'storedash_activate_discount', 'storedash_deactivate_discount' );

	/** An install whose discount schema predates 1.6.0. */
	private function old_install( array $overrides ): array {
		return $this->run_child_php(
			self::HARNESS,
			array_merge(
				array( 'options' => array( 'storedash_discount_db_version' => '1.5.0' ) ),
				$overrides
			)
		);
	}

	public function test_on_update_the_queue_is_not_touched_before_init(): void {
		$result = $this->old_install( array( 'init_done' => false ) );

		$this->assertNull( $result['error'] );
		$this->assertSame( array(), $result['queue'], 'Action Scheduler is not ready before init' );
		$this->assertSame( array( 20 ), $result['init_hooks'], 'the cancel waits for init, after Action Scheduler (priority 1)' );
		$this->assertSame( '1.6.0', $result['options']['storedash_discount_db_version'] );
	}

	public function test_on_update_both_legacy_hooks_are_cancelled_once_init_runs(): void {
		$result = $this->old_install(
			array(
				'init_done' => false,
				'fire_init' => true,
			)
		);

		$this->assertNull( $result['error'] );
		$this->assertSame(
			array(
				array(
					'hook'      => 'storedash_activate_discount',
					'cancelled' => true,
				),
				array(
					'hook'      => 'storedash_deactivate_discount',
					'cancelled' => true,
				),
			),
			$result['queue']
		);
	}

	public function test_on_activation_the_jobs_are_cancelled_right_away(): void {
		// register_activation_hook fires after init: nothing to wait for.
		$result = $this->old_install( array( 'init_done' => true ) );

		$this->assertSame( self::LEGACY_HOOKS, array_column( $result['queue'], 'hook' ) );
		$this->assertSame( array( true, true ), array_column( $result['queue'], 'cancelled' ) );
		$this->assertSame( array(), $result['init_hooks'] );
	}

	public function test_without_woocommerce_the_step_does_nothing(): void {
		foreach ( array( true, false ) as $init_done ) {
			$result = $this->old_install(
				array(
					'wc_queue'  => false,
					'init_done' => $init_done,
					'fire_init' => ! $init_done,
				)
			);

			$this->assertNull( $result['error'] );
			$this->assertSame( array(), $result['queue'] );
			$this->assertSame( array(), $result['init_hooks'] );
			$this->assertSame( '1.6.0', $result['options']['storedash_discount_db_version'], 'the step is still stamped' );
		}
	}

	public function test_an_install_already_on_1_6_0_never_touches_the_queue(): void {
		$result = $this->run_child_php(
			self::HARNESS,
			array(
				'options'   => array( 'storedash_discount_db_version' => '1.6.0' ),
				'fire_init' => true,
			)
		);

		$this->assertSame( array(), $result['queue'] );
		$this->assertSame( array(), $result['init_hooks'] );
	}

	public function test_a_fresh_install_never_touches_the_queue(): void {
		$result = $this->run_child_php(
			self::HARNESS,
			array(
				'discount_table_exists' => false,
				'init_done'             => true,
			)
		);

		$this->assertSame( array(), $result['queue'] );
	}
}
