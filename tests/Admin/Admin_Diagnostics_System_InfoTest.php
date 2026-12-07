<?php
/**
 * Diagnostics tab: the system-info collectors, the page render and the
 * admin-ajax actions behind it.
 *
 * Pins:
 * - The admin-ajax actions the page registers are exactly the ones
 *   assets/js/admin-unified.js calls (no orphan endpoint that dumps the full
 *   system info with nothing using it).
 * - The network section carries no "Outbound IP: Not checked (click to
 *   check)" placeholder — nothing on the page could run that check.
 * - `ssl_verify` in the JSON export is the plugin's real SSL-verification
 *   setting, not "is cURL installed".
 * - The whole page renders, and the copy/export text builds, without a PHP
 *   notice (PHPUnit turns notices into failures).
 *
 * @package StoreDash\Tests\Admin
 */

require_once __DIR__ . '/Admin_Test_Case.php';

/**
 * @covers StoreDash_Admin
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class Admin_Diagnostics_System_InfoTest extends Admin_Test_Case {

	protected function setUp(): void {
		parent::setUp();
		// A healthy store: every table the database section lists exists.
		foreach ( array( 'carts', 'discounts', 'product_waitlist', 'product_enquiries', 'customer_tokens', 'credit_ledger', 'credit_rules', 'gift_cards', 'gift_card_ledger' ) as $table ) {
			$this->wpdb->tables[ 'wp_storedash_' . $table ] = 2;
		}
		$GLOBALS['__seo_options'] = array(
			'active_plugins'         => array( 'woocommerce/woocommerce.php', 'storedash/storedash.php' ),
			'woodash_webhook_secret' => 'test-signing-secret',
			'woodash_store_id'       => '42',
		);
	}

	/**
	 * Every `storedash_wp_*` admin-ajax action the admin script names.
	 *
	 * @return string[] Sorted.
	 */
	private function ajax_actions_the_admin_script_calls(): array {
		$script = file_get_contents( self::plugin_path( 'assets/js/admin-unified.js' ) );
		preg_match_all( "/'(storedash_wp_[a-z_]+)'/", $script, $matches );
		$actions = array_values( array_unique( $matches[1] ) );
		sort( $actions );
		return $actions;
	}

	private function render_admin_page(): string {
		ob_start();
		try {
			$this->admin()->render_admin_page();
		} finally {
			$html = ob_get_clean();
		}
		return $html;
	}

	public function test_registered_ajax_actions_are_exactly_the_ones_the_admin_script_calls(): void {
		$this->admin();

		$called = $this->ajax_actions_the_admin_script_calls();
		$this->assertContains( 'storedash_wp_copy_system_info', $called, 'the script scan should find the admin-ajax actions' );

		$this->assertSame( $called, $this->registered_ajax_actions() );
	}

	public function test_every_registered_ajax_action_has_a_handler_method(): void {
		$admin = $this->admin();

		foreach ( $GLOBALS['__admin']['hooks'] as $hook => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$this->assertTrue( is_callable( $callback ), "$hook has a callback that cannot be called" );
			}
		}
		$this->assertInstanceOf( StoreDash_Admin::class, $admin );
	}

	public function test_network_info_has_no_placeholder_outbound_ip(): void {
		$network = $this->call_private( $this->admin(), 'get_network_info' );

		$this->assertArrayNotHasKey( 'outbound_ip', $network );
		$this->assertArrayHasKey( 'server_ip', $network );
		$this->assertArrayHasKey( 'curl_enabled', $network );
		$this->assertArrayHasKey( 'openssl_enabled', $network );
	}

	public function test_ssl_verify_reports_the_plugins_ssl_verification_setting(): void {
		$admin = $this->admin();

		$this->assertTrue( $this->call_private( $admin, 'get_network_info' )['ssl_verify'], 'verification is on by default' );

		// A site that turned verification off (storedash_ssl_verify filter).
		$GLOBALS['__test_ssl_verify'] = false;
		$this->assertFalse( $this->call_private( $admin, 'get_network_info' )['ssl_verify'] );
	}

	public function test_page_renders_without_the_outbound_ip_placeholder(): void {
		$html = $this->render_admin_page();

		$this->assertStringNotContainsString( 'click to check', $html );
		$this->assertStringNotContainsString( 'Outbound IP', $html );
		$this->assertStringNotContainsString( 'not checked on page load', $html );

		// The rest of the network section is still there.
		$this->assertStringContainsString( 'Server IP', $html );
		$this->assertStringContainsString( 'cURL Enabled', $html );
		$this->assertStringContainsString( 'OpenSSL Enabled', $html );
	}

	public function test_page_renders_both_tabs_and_every_button_the_admin_script_binds(): void {
		$html = $this->render_admin_page();

		$this->assertStringContainsString( 'data-panel="cart-settings"', $html );
		$this->assertStringContainsString( 'data-panel="diagnostics"', $html );

		$script = file_get_contents( self::plugin_path( 'assets/js/admin-unified.js' ) );
		preg_match_all( "/\\$\\('#(storedash-wp-[a-z-]+)'\\)\\.on\\('click'/", $script, $matches );
		$this->assertNotEmpty( $matches[1] );
		foreach ( $matches[1] as $button_id ) {
			$this->assertStringContainsString( 'id="' . $button_id . '"', $html, "the admin script binds #$button_id but the page does not render it" );
		}
	}

	public function test_page_never_prints_the_webhook_secret(): void {
		$html = $this->render_admin_page();

		$this->assertStringNotContainsString( 'test-signing-secret', $html );
	}

	public function test_copied_system_info_text_has_no_outbound_ip_line(): void {
		$result = $this->run_ajax( $this->admin(), 'ajax_copy_system_info' );

		$this->assertTrue( $result['success'] );
		$text = $result['data']['text'];
		$this->assertStringNotContainsString( 'Outbound IP', $text );
		$this->assertStringNotContainsString( 'click to check', $text );
		$this->assertStringContainsString( "--- NETWORK & CONNECTIVITY ---\nServer IP: ", $text );
		$this->assertStringContainsString( 'cURL Enabled: ', $text );
		$this->assertStringNotContainsString( 'test-signing-secret', $text );
	}

	public function test_copy_system_info_requires_the_capability_and_a_valid_nonce(): void {
		$admin = $this->admin();

		$GLOBALS['__admin']['caps'] = array();
		$result                     = $this->run_ajax( $admin, 'ajax_copy_system_info' );
		$this->assertFalse( $result['success'] );
		$this->assertSame( 'Insufficient permissions', $result['data']['message'] );

		$GLOBALS['__admin']['caps']     = array( 'manage_woocommerce' );
		$GLOBALS['__admin']['nonce_ok'] = false;
		$result                         = $this->run_ajax( $admin, 'ajax_copy_system_info' );
		$this->assertFalse( $result['success'] );
		$this->assertSame( 'Security check failed', $result['data']['message'] );
	}
}
