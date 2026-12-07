<?php
/**
 * is_search() switch for Head_Renderer_Product_SearchTest.
 *
 * The shared main-query fixture (head-renderer-main-query-stubs.php) pins
 * is_search() to false. This file must be required BEFORE it, and only from
 * inside a test that runs in its own PHP process
 * (`@runTestsInSeparateProcesses`), so the override cannot leak into the
 * other suites.
 *
 * is_search() returns `$GLOBALS['__seo_is_search']`.
 *
 * @package StoreDash\Tests\Seo
 */

$GLOBALS['__seo_is_search'] = false;

if ( ! function_exists( 'is_search' ) ) {
	function is_search() {
		return (bool) $GLOBALS['__seo_is_search'];
	}
}
