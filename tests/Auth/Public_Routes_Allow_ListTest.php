<?php
/**
 * The plugin's unauthenticated REST routes are a closed list.
 *
 * CLAUDE.md documents exactly which routes use
 * `permission_callback => '__return_true'` and how each is gated. This test
 * reads the source and fails when a route file joins or leaves that list, so
 * a new public route cannot ship without the list (and its gate) being
 * looked at.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

class Public_Routes_Allow_ListTest extends TestCase {

	/**
	 * Files allowed to register a `__return_true` route, with how many each has.
	 *
	 * @var array<string,int>
	 */
	const ALLOWED = array(
		'inc/Credit/Route_Registry.php'         => 1, // /credit/claim — single-use emailed token + rate limit.
		'inc/Seo/Route_Registry.php'            => 1, // /seo/catalog.txt — static token, public storefront data.
		'inc/api/api.php'                       => 1, // /ping — booleans only.
		'inc/services/cart/Cart_Recovery.php'   => 1, // /recover-cart — cart token + rate limit.
	);

	public function test_only_the_documented_routes_are_public() {
		$root  = dirname( __DIR__, 2 );
		$found = array();

		$files = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $root . '/inc', FilesystemIterator::SKIP_DOTS )
		);
		foreach ( $files as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			$count = preg_match_all(
				'/[\'"]permission_callback[\'"]\s*=>\s*[\'"]__return_true[\'"]/',
				(string) file_get_contents( $file->getPathname() )
			);
			if ( $count > 0 ) {
				$found[ ltrim( str_replace( $root, '', $file->getPathname() ), '/' ) ] = $count;
			}
		}

		ksort( $found );
		$expected = self::ALLOWED;
		ksort( $expected );

		$this->assertSame(
			$expected,
			$found,
			'The set of unauthenticated (__return_true) REST routes changed. Check the new route\'s gate, then update CLAUDE.md and this list together.'
		);
	}
}
