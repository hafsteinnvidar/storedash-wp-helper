<?php
/**
 * Every file the bootstrap loads with `require_once STOREDASH_PATH . '…'` must
 * exist, or the plugin fatals on every request.
 *
 * Guards file removals (e.g. the no-op module loader, helper audit 2026-12-07
 * CI-121): deleting a file without dropping its require fails here.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

class Bootstrap_Required_Files_ExistTest extends TestCase {

	public function test_every_file_the_bootstrap_requires_exists(): void {
		$root   = dirname( __DIR__, 2 ) . '/';
		$source = (string) file_get_contents( $root . 'inc/core/class-storedash-bootstrap.php' );

		preg_match_all( "/(?:require|include)(?:_once)?\s*\(?\s*STOREDASH_PATH\s*\.\s*'([^']+)'/", $source, $matches );

		$this->assertGreaterThan( 50, count( $matches[1] ), 'the scan must really find the bootstrap requires' );

		$missing = array();
		foreach ( $matches[1] as $relative ) {
			if ( ! is_file( $root . $relative ) ) {
				$missing[] = $relative;
			}
		}

		$this->assertSame( array(), $missing, 'bootstrap requires files that do not exist' );
	}

	public function test_the_removed_module_loader_is_not_referenced(): void {
		$root   = dirname( __DIR__, 2 ) . '/';
		$source = (string) file_get_contents( $root . 'inc/core/class-storedash-bootstrap.php' );

		$this->assertFileDoesNotExist( $root . 'inc/modules/class-module-loader.php' );
		$this->assertStringNotContainsString( 'Module_Loader', $source );
	}
}
