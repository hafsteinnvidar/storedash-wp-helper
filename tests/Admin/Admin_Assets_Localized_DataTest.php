<?php
/**
 * The `storedashWpAdmin` object handed to assets/js/admin-unified.js.
 *
 * Pins the contract both ways: the page localizes exactly the keys the admin
 * script reads — nothing the script needs is missing, and no dead data
 * (untranslatable-in-practice strings, a version nobody reads) is shipped.
 *
 * @package StoreDash\Tests\Admin
 */

require_once __DIR__ . '/Admin_Test_Case.php';

/**
 * @covers StoreDash_Admin_Assets
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class Admin_Assets_Localized_DataTest extends Admin_Test_Case {

	const SCREEN = 'toplevel_page_storedash-wp';

	/**
	 * What the page localizes for the admin script on a given screen.
	 *
	 * @return array|null Null when nothing was localized.
	 */
	private function localized_on( string $hook_suffix ) {
		$assets = new StoreDash_Admin_Assets();
		$assets->register_assets();
		$assets->enqueue_admin_assets( $hook_suffix );

		$localized = $GLOBALS['__admin']['localized'];
		return isset( $localized['storedash-wp-admin']['storedashWpAdmin'] ) ? $localized['storedash-wp-admin']['storedashWpAdmin'] : null;
	}

	/**
	 * Every `storedashWpAdmin.<key>` the admin script reads.
	 *
	 * @return string[]
	 */
	private function keys_the_admin_script_reads(): array {
		$script = file_get_contents( self::plugin_path( 'assets/js/admin-unified.js' ) );
		preg_match_all( '/\bstoredashWpAdmin\.([A-Za-z_$][\w$]*)/', $script, $matches );
		$keys = array_values( array_unique( $matches[1] ) );
		sort( $keys );
		return $keys;
	}

	public function test_localized_keys_are_exactly_the_ones_the_admin_script_reads(): void {
		$read = $this->keys_the_admin_script_reads();
		$this->assertNotEmpty( $read, 'the admin script should read the localized object' );

		$localized = array_keys( (array) $this->localized_on( self::SCREEN ) );
		sort( $localized );

		$this->assertSame( $read, $localized );
	}

	public function test_ajax_url_and_nonce_match_what_the_ajax_handlers_check(): void {
		$data = $this->localized_on( self::SCREEN );

		$this->assertSame( 'https://shop.test/wp-admin/admin-ajax.php', $data['ajaxUrl'] );
		// Every handler runs check_ajax_referer( 'storedash-wp-admin', 'nonce' ).
		$this->assertSame( 'nonce-for-storedash-wp-admin', $data['nonce'] );
	}

	public function test_assets_load_only_on_the_storedash_admin_page(): void {
		$this->assertNull( $this->localized_on( 'plugins.php' ) );
		$this->assertSame( array(), $GLOBALS['__admin']['enqueued'] );

		$this->assertNotNull( $this->localized_on( self::SCREEN ) );
		$this->assertSame(
			array( 'style:storedash-wp-admin', 'script:storedash-wp-admin' ),
			$GLOBALS['__admin']['enqueued']
		);
	}
}
