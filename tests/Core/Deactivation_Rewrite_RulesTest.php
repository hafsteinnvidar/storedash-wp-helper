<?php
/**
 * Deactivation must not write the plugin's own rewrite rules back.
 *
 * Bug this pins (helper audit 2026-12-07, CI-46): deactivate() called
 * flush_rewrite_rules() while the plugin was still loaded. By then `init` had
 * put the plugin's rules (headless checkout, and the sitemap rules when the
 * SEO module is on) into $wp_rewrite->extra_rules_top, and a flush rebuilds
 * the stored list FROM that — so the rules were saved straight back. After
 * deactivation `/sitemap.xml` kept matching the plugin's rule, whose query var
 * no longer existed, and served the homepage instead of WordPress' sitemap.
 *
 * Deactivation now empties the stored rules, so WordPress rebuilds them on the
 * next request — when this plugin is no longer loaded. It also drops the
 * "checkout rules flushed" flag, so a later reactivation registers the
 * checkout rules again instead of relying on the request-URI fallback.
 *
 * Nothing else is deleted on deactivation: data is only removed on uninstall.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/fixtures/child-php-runner.php';

/**
 * @covers StoreDash_Deactivator::deactivate
 */
class Deactivation_Rewrite_RulesTest extends TestCase {

	use SD_Runs_Child_Php;

	const HARNESS = __DIR__ . '/fixtures/deactivate-uninstall-harness.php';

	private function deactivate(): array {
		return $this->run_child_php( self::HARNESS, array( 'run' => 'deactivate' ) );
	}

	public function test_it_does_not_flush_while_the_plugin_rules_are_still_registered(): void {
		$this->assertSame( 0, $this->deactivate()['rewrite_flush'] );
	}

	public function test_it_empties_the_stored_rules_so_wordpress_rebuilds_them_without_the_plugin(): void {
		$result = $this->deactivate();

		// WP_Rewrite::wp_rewrite_rules() regenerates the rules whenever the option is empty.
		$this->assertSame( array( array( 'rewrite_rules', '' ) ), $result['option_writes'] );
	}

	public function test_it_resets_the_checkout_flush_flag_for_a_later_reactivation(): void {
		$result = $this->deactivate();

		$this->assertSame( array( 'storedash_headless_checkout_rewrite_flushed' ), $result['option_deletes'] );
	}

	public function test_it_runs_no_database_queries_of_its_own(): void {
		$result = $this->deactivate();

		$this->assertSame( array(), $result['queries'], 'tables and data are only removed on uninstall' );
		$this->assertSame( 0, $result['cache_flush'] );
	}

	/**
	 * The module that owns the flag re-flushes when the flag is missing: this
	 * is what makes the rules correct again after deactivate → reactivate.
	 */
	public function test_the_checkout_module_flushes_again_when_the_flag_is_missing(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/inc/modules/headless-checkout.php' );

		$this->assertMatchesRegularExpression(
			"/if \( ! get_option\( 'storedash_headless_checkout_rewrite_flushed' \) \) \{\s*flush_rewrite_rules\( false \);/",
			$source
		);
	}
}
