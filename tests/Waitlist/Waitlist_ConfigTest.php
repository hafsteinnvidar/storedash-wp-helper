<?php
/**
 * Unit tests for the waitlist config store: the partial-update contract that
 * keeps billing (`entitled`, written by the worker) and merchant intent
 * (everything else, written by the dashboard) apart, the config hash, the
 * defaults merge and the inbound sanitiser.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Services\Waitlist\Waitlist_Config;

require_once __DIR__ . '/waitlist-stubs.php';
require_once __DIR__ . '/../../inc/services/waitlist/class-waitlist-config.php';

/**
 * @covers \StoreDash\Services\Waitlist\Waitlist_Config
 */
class Waitlist_ConfigTest extends TestCase {

	protected function setUp(): void {
		Optin_Test_WP::reset();
		Waitlist_Config::flush_cache();
	}

	protected function tearDown(): void {
		// The config is cached in a static; never leak it into another suite.
		unset( $GLOBALS['__seo_options'][ Waitlist_Config::OPTION ] );
		Waitlist_Config::flush_cache();
	}

	/** A dashboard save: sanitised payload, then stored. */
	private function dashboard_save( array $payload ): array {
		return Waitlist_Config::update( Waitlist_Config::sanitize( $payload ) );
	}

	// ---- update(): billing and merchant intent stay apart ---------------------------------

	public function test_worker_entitled_push_leaves_merchant_config_and_hash_alone(): void {
		$baseline = $this->dashboard_save(
			array(
				'enabled' => true,
				'tokens'  => array( 'accent' => '#ff0000' ),
				'copy'    => array( 'heading' => 'Tell me' ),
			)
		);
		$this->assertTrue( $baseline['entitled'], 'entitled defaults to true' );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{32}$/', $baseline['config_hash'] );

		// The worker reconcile pushes ONLY `entitled`.
		$after = Waitlist_Config::update( Waitlist_Config::sanitize( array( 'entitled' => false ) ) );

		$this->assertFalse( $after['entitled'] );
		$this->assertTrue( $after['enabled'] );
		$this->assertSame( $baseline['tokens'], $after['tokens'] );
		$this->assertSame( $baseline['copy'], $after['copy'] );
		$this->assertSame( $baseline['config_hash'], $after['config_hash'], 'a downgrade must not look like an unsynced change' );
	}

	public function test_dashboard_save_never_resets_entitled(): void {
		$this->dashboard_save( array( 'enabled' => true ) );
		Waitlist_Config::update( array( 'entitled' => false ) );

		$after = $this->dashboard_save(
			array(
				'enabled'        => true,
				'placement_mode' => 'hook',
				'copy'           => array( 'heading' => 'X' ),
			)
		);

		$this->assertFalse( $after['entitled'] );
		$this->assertSame( 'hook', $after['placement_mode'] );
		$this->assertFalse( Waitlist_Config::is_active(), 'enabled but not entitled must not render' );
	}

	public function test_partial_group_update_keeps_the_other_keys_of_that_group(): void {
		$this->dashboard_save(
			array(
				'copy'   => array(
					'heading'      => 'H',
					'button_label' => 'Notify me',
				),
				'tokens' => array(
					'accent' => '#ff0000',
					'radius' => '4px',
				),
				'fields' => array(
					'name'  => 'required',
					'phone' => 'optional',
				),
			)
		);

		$after = Waitlist_Config::update(
			array(
				'copy'   => array( 'heading' => 'X' ),
				'tokens' => array( 'accent' => '#00ff00' ),
				'fields' => array( 'phone' => 'off' ),
			)
		);

		$this->assertSame( 'X', $after['copy']['heading'] );
		$this->assertSame( 'Notify me', $after['copy']['button_label'] );
		$this->assertSame( '#00ff00', $after['tokens']['accent'] );
		$this->assertSame( '4px', $after['tokens']['radius'] );
		$this->assertSame( 'required', $after['fields']['name'] );
		$this->assertSame( 'off', $after['fields']['phone'] );
		// Every default key of each group is still there.
		$this->assertSame( array_keys( Waitlist_Config::defaults()['copy'] ), array_keys( $after['copy'] ) );
		$this->assertSame( array_keys( Waitlist_Config::defaults()['tokens'] ), array_keys( $after['tokens'] ) );
	}

	public function test_hash_changes_when_what_the_storefront_renders_changes(): void {
		$first  = $this->dashboard_save( array( 'copy' => array( 'heading' => 'A' ) ) );
		$second = $this->dashboard_save( array( 'copy' => array( 'heading' => 'B' ) ) );
		$third  = $this->dashboard_save( array( 'copy' => array( 'heading' => 'B' ) ) );

		$this->assertNotSame( $first['config_hash'], $second['config_hash'] );
		$this->assertSame( $second['config_hash'], $third['config_hash'], 'saving the same config twice keeps the hash' );
	}

	public function test_update_stores_one_autoloaded_option_and_refreshes_the_cache(): void {
		$after = $this->dashboard_save( array( 'enabled' => true ) );

		$this->assertSame( $after, $GLOBALS['__seo_options'][ Waitlist_Config::OPTION ] );
		$this->assertTrue( $GLOBALS['__seo_option_autoload'][ Waitlist_Config::OPTION ] );
		$this->assertSame( $after, Waitlist_Config::get() );
		$this->assertNotSame( '', $after['updated_at'] );
	}

	// ---- get() / merge_defaults() -----------------------------------------------------------

	public function test_get_returns_defaults_when_nothing_is_stored(): void {
		$this->assertSame( Waitlist_Config::defaults(), Waitlist_Config::get() );
		$this->assertFalse( Waitlist_Config::is_active() );
	}

	public function test_broken_stored_option_falls_back_to_defaults(): void {
		$GLOBALS['__seo_options'][ Waitlist_Config::OPTION ] = 'junk';

		$this->assertSame( Waitlist_Config::defaults(), Waitlist_Config::get() );
	}

	public function test_broken_stored_group_falls_back_to_that_groups_defaults(): void {
		$GLOBALS['__seo_options'][ Waitlist_Config::OPTION ] = array(
			'enabled' => true,
			'tokens'  => 'junk',
			'copy'    => null,
			'fields'  => array( 'name' => 'required' ),
		);

		$config = Waitlist_Config::get();

		$this->assertTrue( $config['enabled'] );
		$this->assertSame( Waitlist_Config::defaults()['tokens'], $config['tokens'] );
		$this->assertSame( Waitlist_Config::defaults()['copy'], $config['copy'] );
		$this->assertSame(
			array(
				'name'  => 'required',
				'phone' => 'off',
			),
			$config['fields']
		);
		$this->assertSame( Waitlist_Config::defaults()['consent'], $config['consent'] );
	}

	// ---- is_active() / is_auto_placement() / priority() ---------------------------------------

	public function test_is_active_needs_both_enabled_and_entitled(): void {
		$cases = array(
			array( true, true, true ),
			array( true, false, false ),
			array( false, true, false ),
			array( false, false, false ),
		);

		foreach ( $cases as $case ) {
			list( $enabled, $entitled, $expected ) = $case;
			$GLOBALS['__seo_options'][ Waitlist_Config::OPTION ] = array(
				'enabled'  => $enabled,
				'entitled' => $entitled,
			);
			Waitlist_Config::flush_cache();

			$this->assertSame( $expected, Waitlist_Config::is_active() );
		}
	}

	public function test_auto_placement_needs_an_active_form_in_hook_mode(): void {
		$GLOBALS['__seo_options'][ Waitlist_Config::OPTION ] = array(
			'enabled'        => true,
			'placement_mode' => 'hook',
		);
		$this->assertTrue( Waitlist_Config::is_auto_placement() );

		$GLOBALS['__seo_options'][ Waitlist_Config::OPTION ]['entitled'] = false;
		Waitlist_Config::flush_cache();
		$this->assertFalse( Waitlist_Config::is_auto_placement() );

		$GLOBALS['__seo_options'][ Waitlist_Config::OPTION ] = array(
			'enabled'        => true,
			'placement_mode' => 'elementor',
		);
		Waitlist_Config::flush_cache();
		$this->assertFalse( Waitlist_Config::is_auto_placement() );
	}

	public function test_priority_is_clamped_to_the_allowed_set_on_read(): void {
		$GLOBALS['__seo_options'][ Waitlist_Config::OPTION ] = array( 'placement_priority' => '21' );
		$this->assertSame( 21, Waitlist_Config::priority() );

		$GLOBALS['__seo_options'][ Waitlist_Config::OPTION ] = array( 'placement_priority' => 30 );
		Waitlist_Config::flush_cache();
		$this->assertSame( 31, Waitlist_Config::priority() );
	}

	// ---- sanitize() ---------------------------------------------------------------------------

	public function test_sanitize_touches_only_the_keys_that_were_sent(): void {
		$this->assertSame( array(), Waitlist_Config::sanitize( array() ) );
		$this->assertSame( array( 'entitled' => false ), Waitlist_Config::sanitize( array( 'entitled' => 0 ) ) );
		$this->assertSame( array( 'enabled' => true ), Waitlist_Config::sanitize( array( 'enabled' => 'yes' ) ) );
	}

	public function test_sanitize_coerces_placement_and_display_values(): void {
		$this->assertSame( 31, Waitlist_Config::sanitize( array( 'placement_priority' => 7 ) )['placement_priority'] );
		$this->assertSame( 21, Waitlist_Config::sanitize( array( 'placement_priority' => '21' ) )['placement_priority'] );

		$this->assertSame( 'hook', Waitlist_Config::sanitize( array( 'placement_mode' => 'hook' ) )['placement_mode'] );
		$this->assertSame( 'elementor', Waitlist_Config::sanitize( array( 'placement_mode' => 'sidebar' ) )['placement_mode'] );

		$this->assertSame( 'modal', Waitlist_Config::sanitize( array( 'display_mode' => 'modal' ) )['display_mode'] );
		$this->assertSame( 'inline', Waitlist_Config::sanitize( array( 'display_mode' => 'popup' ) )['display_mode'] );

		$this->assertSame( 'sms', Waitlist_Config::sanitize( array( 'default_channel' => 'SMS' ) )['default_channel'] );
		$this->assertSame( 'email', Waitlist_Config::sanitize( array( 'default_channel' => 'pigeon' ) )['default_channel'] );
	}

	public function test_sanitize_field_modes_fall_back_to_off(): void {
		$clean = Waitlist_Config::sanitize(
			array(
				'fields' => array(
					'name'    => 'required',
					'phone'   => 'mandatory',
					'address' => 'required',
				),
			)
		);

		$this->assertSame(
			array(
				'name'  => 'required',
				'phone' => 'off',
			),
			$clean['fields']
		);
	}

	public function test_sanitize_consent_branch(): void {
		$clean = Waitlist_Config::sanitize(
			array(
				'consent' => array(
					'enabled' => 1,
					'label'   => 'Send me offers',
					'extra'   => 'x',
				),
			)
		);

		$this->assertSame(
			array(
				'enabled' => true,
				'label'   => 'Send me offers',
			),
			$clean['consent']
		);
		$this->assertSame( array( 'consent' => array() ), Waitlist_Config::sanitize( array( 'consent' => array() ) ) );
		$this->assertArrayNotHasKey( 'consent', Waitlist_Config::sanitize( array( 'consent' => 'yes' ) ) );
	}

	/** Token values land inside a `<style>` block: nothing that can close it may survive. */
	public function test_sanitize_strips_css_breakout_characters_from_tokens(): void {
		$clean = Waitlist_Config::sanitize(
			array( 'tokens' => array( 'accent' => ' red;}</style><script>"x:\'\\ ' ) )
		);

		$this->assertSame( 'red/stylescriptx', $clean['tokens']['accent'] );
		$this->assertDoesNotMatchRegularExpression( '/[;:"\'<>{}\\\\]/', $clean['tokens']['accent'] );
	}

	public function test_sanitize_keeps_ordinary_css_values_and_caps_them_at_64_chars(): void {
		$clean = Waitlist_Config::sanitize(
			array(
				'tokens' => array(
					'accent'     => '#FF00aa',
					'background' => 'rgba(0, 0, 0, 0.5)',
					'radius'     => '12px',
					'padding'    => '1.5rem 50%',
					'border'     => str_repeat( 'a', 100 ),
				),
			)
		);

		$this->assertSame( '#FF00aa', $clean['tokens']['accent'] );
		$this->assertSame( 'rgba(0, 0, 0, 0.5)', $clean['tokens']['background'] );
		$this->assertSame( '12px', $clean['tokens']['radius'] );
		$this->assertSame( '1.5rem 50%', $clean['tokens']['padding'] );
		$this->assertSame( 64, strlen( $clean['tokens']['border'] ) );
	}

	public function test_sanitize_drops_unknown_keys_at_every_level(): void {
		$clean = Waitlist_Config::sanitize(
			array(
				'enabled'     => true,
				'config_hash' => 'forged',
				'updated_at'  => 'forged',
				'evil'        => 'x',
				'tokens'      => array(
					'accent' => '#000000',
					'evil'   => 'x',
				),
				'copy'        => array(
					'heading' => 'Hi',
					'evil'    => 'x',
				),
			)
		);

		$this->assertSame(
			array(
				'enabled' => true,
				'tokens'  => array( 'accent' => '#000000' ),
				'copy'    => array( 'heading' => 'Hi' ),
			),
			$clean
		);
	}

	public function test_sanitize_ignores_groups_that_are_not_arrays(): void {
		$clean = Waitlist_Config::sanitize(
			array(
				'tokens' => 'junk',
				'copy'   => 5,
				'fields' => 'required',
			)
		);

		$this->assertSame( array(), $clean );
	}
}
