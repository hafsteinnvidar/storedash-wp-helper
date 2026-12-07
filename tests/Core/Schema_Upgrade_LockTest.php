<?php
/**
 * The schema upgrade runs once per plugin update, not once per concurrent request.
 *
 * Problem this pins (helper audit 2026-12-07, CI-129): after a plugin update
 * every request that arrived before the first one finished saw the old
 * `storedash_db_schema_version` and ran StoreDash_Activator::activate() itself
 * — a plugin-wide OPcache scan, dbDelta on every table and check-then-ALTER
 * steps racing each other ("Duplicate column" / "Duplicate key name" errors).
 *
 * The upgrade now takes a MySQL named lock. Requests that arrive meanwhile
 * wait for it, then see the version stamped and skip the work.
 *
 * The lock must fail OPEN — a store must never be left on the old schema
 * because of the lock:
 *  - not acquired (timeout), unsupported (NULL) or a throwing database
 *    drop-in → the upgrade runs anyway, exactly as before;
 *  - the version is re-read only when the lock is ours;
 *  - the lock is released on success and on failure (and MySQL frees it by
 *    itself when the connection closes, so a crashed request cannot leave a
 *    stale lock behind).
 * And a store that is up to date must not touch the lock at all.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/fixtures/child-php-runner.php';

/**
 * @covers StoreDash_Bootstrap
 */
class Schema_Upgrade_LockTest extends TestCase {

	use SD_Runs_Child_Php;

	const HARNESS = __DIR__ . '/fixtures/schema-upgrade-harness.php';

	/** The version the bootstrap upgrades to, read from the source so a bump needs no test edit. */
	private function target_version(): string {
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/inc/core/class-storedash-bootstrap.php' );
		$this->assertSame( 1, preg_match( '/\$current_version\s*=\s*\'([0-9.]+)\'/', $source, $m ), 'schema version constant not found' );
		return $m[1];
	}

	private function upgrade( array $overrides ): array {
		return $this->run_child_php(
			self::HARNESS,
			array_merge(
				array(
					'cached_version'  => '1.0.0',
					'db_version'      => '1.0.0',
					'get_lock'        => '1',
					'activate_throws' => false,
				),
				$overrides
			)
		);
	}

	public function test_an_up_to_date_store_never_touches_the_lock(): void {
		$result = $this->upgrade( array( 'cached_version' => $this->target_version() ) );

		$this->assertSame( array(), $result['events'] );
		$this->assertNull( $result['stamped'] );
	}

	public function test_a_lone_request_upgrades_stamps_then_releases(): void {
		$target = $this->target_version();
		$result = $this->upgrade( array() );

		$this->assertSame(
			array( 'get_lock', 'read_db_version', 'activate', 'stamp ' . $target, 'release_lock' ),
			$result['events']
		);
		$this->assertSame( $target, $result['stamped'] );
		$this->assertNull( $result['error'] );
	}

	public function test_a_request_that_waited_skips_the_work_another_request_finished(): void {
		// get_option() still answers with what this request read before waiting;
		// the options row says the other request stamped the new version.
		$result = $this->upgrade( array( 'db_version' => $this->target_version() ) );

		$this->assertSame( array( 'get_lock', 'read_db_version', 'release_lock' ), $result['events'] );
		$this->assertNotContains( 'activate', $result['events'] );
		$this->assertNull( $result['stamped'] );
	}

	/**
	 * @dataProvider lock_not_acquired
	 */
	public function test_without_the_lock_the_upgrade_still_runs( $get_lock ): void {
		$target = $this->target_version();
		// Even if the row already looks stamped: without the lock nothing new is trusted.
		$result = $this->upgrade(
			array(
				'get_lock'   => $get_lock,
				'db_version' => $target,
			)
		);

		$this->assertSame( array( 'get_lock', 'activate', 'stamp ' . $target ), $result['events'] );
		$this->assertSame( $target, $result['stamped'] );
		$this->assertNull( $result['error'] );
	}

	public function lock_not_acquired(): array {
		return array(
			'timed out waiting'          => array( '0' ),
			'locks unsupported (NULL)'   => array( null ),
			'database drop-in throws'    => array( 'throw' ),
			'unexpected answer'          => array( 'yes' ),
		);
	}

	public function test_an_unreadable_version_row_means_upgrade(): void {
		$target = $this->target_version();
		$result = $this->upgrade( array( 'db_version' => null ) );

		$this->assertContains( 'activate', $result['events'] );
		$this->assertSame( $target, $result['stamped'] );
	}

	public function test_the_lock_is_released_when_the_upgrade_throws(): void {
		$result = $this->upgrade( array( 'activate_throws' => true ) );

		$this->assertSame( array( 'get_lock', 'read_db_version', 'activate', 'release_lock' ), $result['events'] );
		$this->assertNull( $result['stamped'], 'a failed upgrade must not be stamped' );
		$this->assertSame( 'activate failed', $result['error'], 'the failure still surfaces' );
	}
}
