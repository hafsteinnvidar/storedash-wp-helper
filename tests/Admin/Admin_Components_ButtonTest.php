<?php
/**
 * StoreDash_Admin_Components::button() — the admin page's buttons.
 *
 * Pins that an inline SVG icon reaches the page. The icon used to be printed
 * through wp_kses_post(), whose allow-list has no SVG elements, so every
 * button (Save Settings, Copy / Download / Export System Info) rendered
 * without its icon. The icon is still sanitised: only the SVG drawing
 * elements and attributes the icons use get through.
 *
 * (Real wp_kses() may lowercase `viewBox` to `viewbox`; the HTML parser maps
 * it back for inline SVG, so the icon still scales. The kses double in the
 * fixture keeps the attribute's case.)
 *
 * @package StoreDash\Tests\Admin
 */

require_once __DIR__ . '/Admin_Test_Case.php';

/**
 * @covers StoreDash_Admin_Components
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class Admin_Components_ButtonTest extends Admin_Test_Case {

	/**
	 * The icons the admin page passes to button(), read from its source so a
	 * new icon that uses an element the allow-list lacks fails here.
	 *
	 * @return array[] name => [ svg markup ]
	 */
	public function admin_page_icons(): array {
		$source = file_get_contents( dirname( __DIR__, 2 ) . '/inc/admin/class-storedash-admin.php' );
		preg_match_all( '/\$(\w+_icon)\s*=\s*\'(<svg.*?<\/svg>)\';/s', $source, $matches, PREG_SET_ORDER );

		$icons = array();
		foreach ( $matches as $match ) {
			$icons[ $match[1] ] = array( $match[2] );
		}
		return $icons;
	}

	public function test_the_admin_page_defines_button_icons(): void {
		$this->assertSame(
			array( 'save_icon', 'copy_icon', 'download_icon', 'export_icon' ),
			array_keys( $this->admin_page_icons() )
		);
	}

	/**
	 * @dataProvider admin_page_icons
	 */
	public function test_button_prints_its_svg_icon_intact( string $icon ): void {
		$html = StoreDash_Admin_Components::button(
			array(
				'text' => 'Save Settings',
				'icon' => $icon,
				'id'   => 'storedash-wp-save-cart-settings',
			),
			false
		);

		$this->assertStringContainsString( $icon, $html, 'every element and attribute of the icon must survive sanitising' );
		$this->assertStringContainsString( 'Save Settings', $html );
		$this->assertStringContainsString( 'id="storedash-wp-save-cart-settings"', $html );
	}

	public function test_button_icon_is_still_sanitised(): void {
		$html = StoreDash_Admin_Components::button(
			array(
				'text' => 'Go',
				'icon' => '<svg width="16" onload="alert(1)"><script>alert(2)</script><path d="M1 1" onclick="alert(3)"></path></svg><img src="x" onerror="alert(4)">',
			),
			false
		);

		$this->assertStringContainsString( '<svg width="16">', $html );
		$this->assertStringContainsString( '<path d="M1 1">', $html );
		$this->assertStringNotContainsString( 'onload', $html );
		$this->assertStringNotContainsString( 'onclick', $html );
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringNotContainsString( '<img', $html );
	}

	public function test_button_without_icon_and_text_escaping(): void {
		$html = StoreDash_Admin_Components::button(
			array(
				'text'    => 'Run <b>test</b>',
				'variant' => 'primary',
			),
			false
		);

		$this->assertStringNotContainsString( '<svg', $html );
		$this->assertStringContainsString( 'Run &lt;b&gt;test&lt;/b&gt;', $html );
		$this->assertStringContainsString( 'class="storedash-wp-btn storedash-wp-btn-primary"', $html );
		$this->assertStringContainsString( '<button ', $html );
	}

	public function test_toggle_renders_a_checked_checkbox(): void {
		$html = StoreDash_Admin_Components::toggle(
			array(
				'name'    => 'clean_uninstall',
				'id'      => 'clean_uninstall',
				'checked' => true,
			),
			false
		);

		$this->assertStringContainsString( '<input type="checkbox" id="clean_uninstall" name="clean_uninstall" checked>', $html );
		$this->assertStringContainsString( 'class="storedash-wp-toggle"', $html );
	}
}
