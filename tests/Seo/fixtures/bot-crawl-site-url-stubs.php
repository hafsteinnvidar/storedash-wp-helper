<?php
/**
 * Site-URL stub for Bot_Crawl_Logger_Site_PathTest.
 *
 * NOT part of the shared stubs on purpose: seo-stubs.php pins get_site_url()
 * to a root install. This file must be required BEFORE seo-stubs.php, and
 * only from inside a test that runs in its own PHP process
 * (`@runTestsInSeparateProcesses`), so the override cannot leak into the
 * other suites.
 *
 * get_site_url() returns `$GLOBALS['__seo_site_url']` (the `siteurl` option:
 * where WordPress itself lives).
 *
 * @package StoreDash\Tests\Seo
 */

$GLOBALS['__seo_site_url'] = 'https://shop.test';

if ( ! function_exists( 'get_site_url' ) ) {
	function get_site_url() {
		return $GLOBALS['__seo_site_url'];
	}
}
