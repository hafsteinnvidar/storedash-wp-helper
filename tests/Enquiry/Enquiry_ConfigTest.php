<?php
/**
 * Enquiry_Config — the storefront's copy of the merchant's enquiry settings.
 *
 * Pins the rules a regression would break silently:
 *  - sanitize(): unknown keys dropped, every value coerced to a known shape,
 *    the scope term list capped / de-duplicated / whitelisted, and the CSS
 *    token whitelist that guards an inline `style` attribute.
 *  - update(): keyed groups merge, the scope term list is REPLACED (a removed
 *    category must really go), and a partial payload never touches keys it
 *    does not carry — the dashboard-vs-worker split on `entitled`.
 *  - the config hash ignores `entitled`, so a plan change never looks like an
 *    unsynced merchant edit.
 *
 * @package StoreDash\Tests\Enquiry
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Services\Enquiry\Enquiry_Config;

require_once __DIR__ . '/enquiry-stubs.php';

class Enquiry_ConfigTest extends TestCase {

	/** @var array|null */
	private $saved_autoload;

	protected function setUp(): void {
		$this->saved_autoload = $GLOBALS['__seo_option_autoload'] ?? null;
		Enquiry_Test_Env::reset();
	}

	protected function tearDown(): void {
		Enquiry_Test_Env::restore();

		if ( null === $this->saved_autoload ) {
			unset( $GLOBALS['__seo_option_autoload'] );
		} else {
			$GLOBALS['__seo_option_autoload'] = $this->saved_autoload;
		}
	}

	// ------------------------------------------------------------------ get.

	public function test_no_stored_option_gives_the_defaults(): void {
		$config = Enquiry_Config::get();

		$this->assertSame( Enquiry_Config::defaults(), $config );
		$this->assertFalse( $config['enabled'] );
		$this->assertTrue( $config['entitled'] );
		$this->assertSame( 'elementor', $config['placement_mode'] );
		$this->assertSame( 'tab', $config['placement_position'] );
		$this->assertSame( 31, $config['placement_priority'] );
		$this->assertSame(
			array(
				'mode'  => 'all',
				'terms' => array(),
			),
			$config['scope']
		);
	}

	public function test_a_stored_value_that_is_not_an_array_gives_the_defaults(): void {
		$GLOBALS['__seo_options'][ Enquiry_Config::OPTION ] = 'corrupt';

		$this->assertSame( Enquiry_Config::defaults(), Enquiry_Config::get() );
	}

	public function test_stored_groups_are_merged_over_the_defaults_one_level_deep(): void {
		Enquiry_Test_Env::set_config(
			array(
				'enabled' => true,
				'tokens'  => array( 'accent' => '#ff0000' ),
				'copy'    => array( 'heading' => 'Spurðu okkur' ),
				'fields'  => array( 'phone' => 'required' ),
				'consent' => array( 'enabled' => true ),
			)
		);

		$config   = Enquiry_Config::get();
		$defaults = Enquiry_Config::defaults();

		$this->assertTrue( $config['enabled'] );
		$this->assertSame( '#ff0000', $config['tokens']['accent'] );
		$this->assertSame( $defaults['tokens']['border'], $config['tokens']['border'] );
		$this->assertSame( 'Spurðu okkur', $config['copy']['heading'] );
		$this->assertSame( '', $config['copy']['tab_label'] );
		$this->assertSame( 'required', $config['fields']['phone'] );
		$this->assertSame( 'optional', $config['fields']['name'] );
		$this->assertTrue( $config['consent']['enabled'] );
		$this->assertSame( '', $config['consent']['label'] );
	}

	public function test_a_stored_group_that_is_not_an_array_falls_back_to_its_defaults(): void {
		Enquiry_Test_Env::set_config(
			array(
				'tokens' => 'broken',
				'scope'  => 'broken',
			)
		);

		$config   = Enquiry_Config::get();
		$defaults = Enquiry_Config::defaults();

		$this->assertSame( $defaults['tokens'], $config['tokens'] );
		$this->assertSame( $defaults['scope'], $config['scope'] );
	}

	public function test_stored_scope_terms_come_back_as_a_plain_list(): void {
		$cat = array(
			'taxonomy' => 'product_cat',
			'id'       => 12,
		);
		$tag = array(
			'taxonomy' => 'product_tag',
			'id'       => 7,
		);

		Enquiry_Test_Env::set_config(
			array(
				'scope' => array(
					'mode'  => 'only',
					'terms' => array(
						3 => $cat,
						9 => $tag,
					),
				),
			)
		);

		$scope = Enquiry_Config::get()['scope'];

		$this->assertSame( 'only', $scope['mode'] );
		$this->assertSame( array( $cat, $tag ), $scope['terms'] );
	}

	public function test_stored_scope_terms_that_are_not_a_list_become_an_empty_list(): void {
		Enquiry_Test_Env::set_config(
			array(
				'scope' => array(
					'mode'  => 'except',
					'terms' => 'broken',
				),
			)
		);

		$scope = Enquiry_Config::get()['scope'];

		$this->assertSame( 'except', $scope['mode'] );
		$this->assertSame( array(), $scope['terms'] );
	}

	public function test_get_is_read_once_per_request_until_the_cache_is_flushed(): void {
		$this->assertFalse( Enquiry_Config::get()['enabled'] );

		$GLOBALS['__seo_options'][ Enquiry_Config::OPTION ] = array( 'enabled' => true );

		$this->assertFalse( Enquiry_Config::get()['enabled'], 'still the cached copy' );

		Enquiry_Config::flush_cache();

		$this->assertTrue( Enquiry_Config::get()['enabled'] );
	}

	// -------------------------------------------------------------- switches.

	/**
	 * @dataProvider active_cases
	 */
	public function test_the_form_is_active_only_when_enabled_and_entitled( bool $enabled, bool $entitled, bool $expected ): void {
		Enquiry_Test_Env::set_config(
			array(
				'enabled'  => $enabled,
				'entitled' => $entitled,
			)
		);

		$this->assertSame( $expected, Enquiry_Config::is_active() );
		$this->assertSame( $entitled, Enquiry_Config::is_entitled() );
	}

	public function active_cases(): array {
		return array(
			'enabled + entitled'   => array( true, true, true ),
			'enabled, no plan'     => array( true, false, false ),
			'disabled, entitled'   => array( false, true, false ),
			'disabled and no plan' => array( false, false, false ),
		);
	}

	public function test_a_store_that_never_saved_settings_is_entitled_but_not_active(): void {
		$this->assertTrue( Enquiry_Config::is_entitled() );
		$this->assertFalse( Enquiry_Config::is_active() );
		$this->assertFalse( Enquiry_Config::is_auto_placement() );
	}

	public function test_auto_placement_needs_an_active_form_in_hook_mode(): void {
		Enquiry_Test_Env::set_config(
			array(
				'enabled'        => true,
				'placement_mode' => 'hook',
			)
		);
		$this->assertTrue( Enquiry_Config::is_auto_placement() );

		Enquiry_Test_Env::set_config(
			array(
				'enabled'        => true,
				'placement_mode' => 'elementor',
			)
		);
		$this->assertFalse( Enquiry_Config::is_auto_placement() );

		Enquiry_Test_Env::set_config(
			array(
				'enabled'        => false,
				'placement_mode' => 'hook',
			)
		);
		$this->assertFalse( Enquiry_Config::is_auto_placement() );

		Enquiry_Test_Env::set_config(
			array(
				'enabled'        => true,
				'entitled'       => false,
				'placement_mode' => 'hook',
			)
		);
		$this->assertFalse( Enquiry_Config::is_auto_placement() );
	}

	public function test_position_is_summary_only_for_the_exact_summary_value(): void {
		Enquiry_Test_Env::set_config( array( 'placement_position' => 'summary' ) );
		$this->assertSame( 'summary', Enquiry_Config::position() );

		Enquiry_Test_Env::set_config( array( 'placement_position' => 'tab' ) );
		$this->assertSame( 'tab', Enquiry_Config::position() );

		Enquiry_Test_Env::set_config( array( 'placement_position' => 'footer' ) );
		$this->assertSame( 'tab', Enquiry_Config::position() );
	}

	/**
	 * @dataProvider priority_cases
	 */
	public function test_priority_is_clamped_to_the_allowed_set( $stored, int $expected ): void {
		Enquiry_Test_Env::set_config( array( 'placement_priority' => $stored ) );

		$this->assertSame( $expected, Enquiry_Config::priority() );
	}

	public function priority_cases(): array {
		return array(
			'6'             => array( 6, 6 ),
			'11'            => array( 11, 11 ),
			'21'            => array( 21, 21 ),
			'31'            => array( 31, 31 ),
			'41'            => array( 41, 41 ),
			'numeric text'  => array( '21', 21 ),
			'between slots' => array( 25, 31 ),
			'add-to-cart'   => array( 30, 31 ),
			'zero'          => array( 0, 31 ),
			'negative'      => array( -6, 31 ),
			'too high'      => array( 99, 31 ),
			'not a number'  => array( 'top', 31 ),
		);
	}

	// ------------------------------------------------------------- sanitize.

	public function test_sanitize_drops_unknown_keys_and_an_empty_payload_stays_empty(): void {
		$this->assertSame( array(), Enquiry_Config::sanitize( array() ) );
		$this->assertSame(
			array(),
			Enquiry_Config::sanitize(
				array(
					'config_hash' => 'abc',
					'updated_at'  => '2026-01-01',
					'display'     => 'modal',
					'unknown'     => array( 'x' => 1 ),
				)
			)
		);
	}

	public function test_sanitize_only_returns_the_keys_the_payload_carries(): void {
		$this->assertSame( array( 'entitled' => false ), Enquiry_Config::sanitize( array( 'entitled' => false ) ) );
		$this->assertSame( array( 'enabled' => true ), Enquiry_Config::sanitize( array( 'enabled' => 1 ) ) );
	}

	public function test_sanitize_coerces_the_two_switches_to_booleans(): void {
		$clean = Enquiry_Config::sanitize(
			array(
				'enabled'  => 'yes',
				'entitled' => 0,
			)
		);

		$this->assertTrue( $clean['enabled'] );
		$this->assertFalse( $clean['entitled'] );

		// A present-but-null switch is still a write (array_key_exists), and
		// it writes false.
		$clean = Enquiry_Config::sanitize(
			array(
				'enabled'  => null,
				'entitled' => null,
			)
		);

		$this->assertSame(
			array(
				'enabled'  => false,
				'entitled' => false,
			),
			$clean
		);
	}

	public function test_sanitize_placement_falls_back_to_the_safe_values(): void {
		$this->assertSame( 'hook', Enquiry_Config::sanitize( array( 'placement_mode' => 'hook' ) )['placement_mode'] );
		$this->assertSame( 'elementor', Enquiry_Config::sanitize( array( 'placement_mode' => 'elementor' ) )['placement_mode'] );
		$this->assertSame( 'elementor', Enquiry_Config::sanitize( array( 'placement_mode' => 'shortcode' ) )['placement_mode'] );

		$this->assertSame( 'summary', Enquiry_Config::sanitize( array( 'placement_position' => 'summary' ) )['placement_position'] );
		$this->assertSame( 'tab', Enquiry_Config::sanitize( array( 'placement_position' => 'tab' ) )['placement_position'] );
		$this->assertSame( 'tab', Enquiry_Config::sanitize( array( 'placement_position' => 'sidebar' ) )['placement_position'] );
	}

	/**
	 * @dataProvider priority_cases
	 */
	public function test_sanitize_clamps_the_priority_to_the_allowed_set( $raw, int $expected ): void {
		$this->assertSame(
			array( 'placement_priority' => $expected ),
			Enquiry_Config::sanitize( array( 'placement_priority' => $raw ) )
		);
	}

	public function test_sanitize_reduces_the_preset_to_a_key(): void {
		$this->assertSame( 'minimal', Enquiry_Config::sanitize( array( 'preset' => 'minimal' ) )['preset'] );
		$this->assertSame( 'boldcard', Enquiry_Config::sanitize( array( 'preset' => 'Bold Card!' ) )['preset'] );
	}

	// ------------------------------------------------------- sanitize: scope.

	public function test_scope_mode_is_whitelisted_and_defaults_to_all(): void {
		foreach ( array( 'all', 'only', 'except' ) as $mode ) {
			$this->assertSame( $mode, Enquiry_Config::sanitize( array( 'scope' => array( 'mode' => $mode ) ) )['scope']['mode'] );
		}

		$this->assertSame( 'all', Enquiry_Config::sanitize( array( 'scope' => array( 'mode' => 'none' ) ) )['scope']['mode'] );
		$this->assertSame( 'all', Enquiry_Config::sanitize( array( 'scope' => array( 'mode' => 'ONLY' ) ) )['scope']['mode'] );
		$this->assertSame( 'all', Enquiry_Config::sanitize( array( 'scope' => array() ) )['scope']['mode'] );
	}

	public function test_a_scope_that_is_not_an_array_is_ignored(): void {
		$this->assertSame( array(), Enquiry_Config::sanitize( array( 'scope' => 'only' ) ) );
	}

	public function test_scope_terms_that_are_not_a_list_become_an_empty_list(): void {
		$this->assertSame(
			array(
				'mode'  => 'only',
				'terms' => array(),
			),
			Enquiry_Config::sanitize(
				array(
					'scope' => array(
						'mode'  => 'only',
						'terms' => '12,13',
					),
				)
			)['scope']
		);

		$this->assertSame( array(), Enquiry_Config::sanitize( array( 'scope' => array( 'mode' => 'only' ) ) )['scope']['terms'] );
	}

	public function test_scope_terms_keep_only_whitelisted_taxonomies_with_a_positive_id(): void {
		$clean = Enquiry_Config::sanitize(
			array(
				'scope' => array(
					'mode'  => 'only',
					'terms' => array(
						array(
							'taxonomy' => 'product_cat',
							'id'       => 12,
						),
						array(
							'taxonomy' => 'product_tag',
							'id'       => '7',
						),
						array(
							'taxonomy' => 'product_brand',
							'id'       => 3,
						),
						// Not offered: attributes, other taxonomies.
						array(
							'taxonomy' => 'pa_color',
							'id'       => 4,
						),
						array(
							'taxonomy' => 'category',
							'id'       => 5,
						),
						// No usable id.
						array(
							'taxonomy' => 'product_cat',
							'id'       => 0,
						),
						array(
							'taxonomy' => 'product_cat',
							'id'       => 'abc',
						),
						array( 'taxonomy' => 'product_cat' ),
						// No taxonomy.
						array( 'id' => 9 ),
						// Not a term at all.
						'product_cat:9',
						15,
					),
				),
			)
		);

		$this->assertSame(
			array(
				array(
					'taxonomy' => 'product_cat',
					'id'       => 12,
				),
				array(
					'taxonomy' => 'product_tag',
					'id'       => 7,
				),
				array(
					'taxonomy' => 'product_brand',
					'id'       => 3,
				),
			),
			$clean['scope']['terms']
		);
	}

	public function test_scope_term_taxonomy_is_normalised_and_extra_keys_are_dropped(): void {
		$clean = Enquiry_Config::sanitize(
			array(
				'scope' => array(
					'terms' => array(
						array(
							'taxonomy' => 'Product_Cat',
							'id'       => 12,
							'name'     => 'Kitchen',
						),
					),
				),
			)
		);

		$this->assertSame(
			array(
				array(
					'taxonomy' => 'product_cat',
					'id'       => 12,
				),
			),
			$clean['scope']['terms']
		);
	}

	public function test_a_negative_scope_term_id_is_stored_as_its_absolute_value(): void {
		// absint(), not a "<= 0" rejection: -5 becomes term 5.
		$clean = Enquiry_Config::sanitize(
			array(
				'scope' => array(
					'terms' => array(
						array(
							'taxonomy' => 'product_cat',
							'id'       => -5,
						),
					),
				),
			)
		);

		$this->assertSame( 5, $clean['scope']['terms'][0]['id'] );
	}

	public function test_scope_terms_are_deduplicated_per_taxonomy(): void {
		$clean = Enquiry_Config::sanitize(
			array(
				'scope' => array(
					'terms' => array(
						array(
							'taxonomy' => 'product_cat',
							'id'       => 12,
						),
						array(
							'taxonomy' => 'product_cat',
							'id'       => '12',
						),
						// Same id in ANOTHER taxonomy is a different term.
						array(
							'taxonomy' => 'product_tag',
							'id'       => 12,
						),
						array(
							'taxonomy' => 'product_cat',
							'id'       => 12,
						),
					),
				),
			)
		);

		$this->assertSame(
			array(
				array(
					'taxonomy' => 'product_cat',
					'id'       => 12,
				),
				array(
					'taxonomy' => 'product_tag',
					'id'       => 12,
				),
			),
			$clean['scope']['terms']
		);
	}

	public function test_scope_terms_are_capped_at_one_hundred(): void {
		$this->assertSame( 100, Enquiry_Config::MAX_SCOPE_TERMS );

		$terms = array();
		for ( $id = 1; $id <= 150; $id++ ) {
			$terms[] = array(
				'taxonomy' => 'product_cat',
				'id'       => $id,
			);
		}

		$clean = Enquiry_Config::sanitize( array( 'scope' => array( 'terms' => $terms ) ) )['scope']['terms'];

		$this->assertCount( 100, $clean );
		$this->assertSame( 1, $clean[0]['id'] );
		$this->assertSame( 100, $clean[99]['id'] );
	}

	public function test_the_scope_term_cap_counts_accepted_terms_not_submitted_ones(): void {
		$terms = array();

		// 60 rejected entries first; they must not use up the cap.
		for ( $i = 0; $i < 60; $i++ ) {
			$terms[] = array(
				'taxonomy' => 'pa_color',
				'id'       => $i + 1,
			);
		}
		for ( $id = 1; $id <= 100; $id++ ) {
			$terms[] = array(
				'taxonomy' => 'product_tag',
				'id'       => $id,
			);
		}

		$clean = Enquiry_Config::sanitize( array( 'scope' => array( 'terms' => $terms ) ) )['scope']['terms'];

		$this->assertCount( 100, $clean );
		$this->assertSame( 'product_tag', $clean[0]['taxonomy'] );
		$this->assertSame( 100, $clean[99]['id'] );
	}

	// ------------------------------------------- sanitize: tokens/copy/fields.

	public function test_tokens_keep_only_known_keys(): void {
		$clean = Enquiry_Config::sanitize(
			array(
				'tokens' => array(
					'accent'  => '#ff0000',
					'radius'  => '12px',
					'unknown' => 'red',
					'border'  => null,
				),
			)
		);

		$this->assertSame(
			array(
				'accent' => '#ff0000',
				'radius' => '12px',
			),
			$clean['tokens']
		);
	}

	public function test_tokens_that_are_not_an_array_are_ignored(): void {
		$this->assertSame( array(), Enquiry_Config::sanitize( array( 'tokens' => '#ff0000' ) ) );
	}

	/**
	 * @dataProvider css_value_cases
	 */
	public function test_token_values_cannot_break_out_of_the_style_attribute( string $raw, string $expected ): void {
		$clean = Enquiry_Config::sanitize( array( 'tokens' => array( 'accent' => $raw ) ) );

		$this->assertSame( $expected, $clean['tokens']['accent'] );
	}

	public function css_value_cases(): array {
		return array(
			'hex colour'             => array( '#1A2b3C', '#1A2b3C' ),
			'rgba()'                 => array( 'rgba(0, 0, 0, 0.5)', 'rgba(0, 0, 0, 0.5)' ),
			'percent + slash'        => array( 'rgb(0 0 0 / 50%)', 'rgb(0 0 0 / 50%)' ),
			'length'                 => array( '12.5px', '12.5px' ),
			'keyword'                => array( 'transparent', 'transparent' ),
			'var()'                  => array( 'var(--my_token-2)', 'var(--my_token-2)' ),
			'surrounding whitespace' => array( "  8px \n", '8px' ),
			'ends the declaration'   => array( 'red; background: blue', 'red background blue' ),
			'ends the attribute'     => array( 'red" onmouseover="alert(1)', 'red onmouseoveralert(1)' ),
			'single quote'           => array( "red' x='y", 'red xy' ),
			'markup'                 => array( '</style><script>', '/stylescript' ),
			'url scheme colon'       => array( 'url(javascript:alert(1))', 'url(javascriptalert(1))' ),
			'braces + bang'          => array( 'red !important {}', 'red important ' ),
			'backslash escape'       => array( '\\3b red', '3b red' ),
			'non-ascii'              => array( 'rauður', 'rauur' ),
		);
	}

	public function test_token_values_are_cut_to_64_characters(): void {
		$clean = Enquiry_Config::sanitize( array( 'tokens' => array( 'accent' => str_repeat( 'a', 100 ) ) ) );

		$this->assertSame( str_repeat( 'a', 64 ), $clean['tokens']['accent'] );
	}

	public function test_copy_keeps_only_known_keys_as_plain_text(): void {
		$clean = Enquiry_Config::sanitize(
			array(
				'copy' => array(
					'heading'       => '  <b>Spurðu</b> okkur  ',
					'tab_label'     => '',
					'consent_label' => 'not a copy key',
					'unknown'       => 'x',
					'description'   => null,
				),
			)
		);

		$this->assertSame(
			array(
				'tab_label' => '',
				'heading'   => 'Spurðu okkur',
			),
			$clean['copy']
		);
	}

	public function test_every_default_copy_key_can_be_written(): void {
		$raw = array();
		foreach ( array_keys( Enquiry_Config::defaults()['copy'] ) as $key ) {
			$raw[ $key ] = 'value for ' . $key;
		}

		$this->assertSame( $raw, Enquiry_Config::sanitize( array( 'copy' => $raw ) )['copy'] );
	}

	public function test_field_modes_are_whitelisted_and_fall_back_to_off(): void {
		$clean = Enquiry_Config::sanitize(
			array(
				'fields' => array(
					'name'    => 'required',
					'phone'   => 'optional',
					'company' => 'required',
				),
			)
		);

		$this->assertSame(
			array(
				'name'  => 'required',
				'phone' => 'optional',
			),
			$clean['fields']
		);

		$clean = Enquiry_Config::sanitize(
			array(
				'fields' => array(
					'name'  => 'mandatory',
					'phone' => 'off',
				),
			)
		);

		$this->assertSame(
			array(
				'name'  => 'off',
				'phone' => 'off',
			),
			$clean['fields']
		);
	}

	public function test_consent_is_coerced_to_a_switch_and_a_plain_label(): void {
		$clean = Enquiry_Config::sanitize(
			array(
				'consent' => array(
					'enabled' => 1,
					'label'   => ' <i>Sendu mér</i> fréttir ',
					'other'   => true,
				),
			)
		);

		$this->assertSame(
			array(
				'enabled' => true,
				'label'   => 'Sendu mér fréttir',
			),
			$clean['consent']
		);

		$this->assertSame( array( 'consent' => array() ), Enquiry_Config::sanitize( array( 'consent' => array() ) ) );
	}

	// --------------------------------------------------------------- update.

	public function test_update_merges_keyed_groups_instead_of_replacing_them(): void {
		Enquiry_Config::update(
			array(
				'tokens'  => array(
					'accent' => '#ff0000',
					'radius' => '2px',
				),
				'copy'    => array( 'heading' => 'First' ),
				'fields'  => array( 'phone' => 'required' ),
				'consent' => array( 'label' => 'Fréttir' ),
			)
		);

		$config = Enquiry_Config::update(
			array(
				'tokens'  => array( 'accent' => '#00ff00' ),
				'copy'    => array( 'tab_label' => 'Spyrja' ),
				'fields'  => array( 'name' => 'off' ),
				'consent' => array( 'enabled' => true ),
			)
		);

		$this->assertSame( '#00ff00', $config['tokens']['accent'] );
		$this->assertSame( '2px', $config['tokens']['radius'] );
		$this->assertSame( '#e5e7eb', $config['tokens']['border'] );
		$this->assertSame( 'First', $config['copy']['heading'] );
		$this->assertSame( 'Spyrja', $config['copy']['tab_label'] );
		$this->assertSame( 'required', $config['fields']['phone'] );
		$this->assertSame( 'off', $config['fields']['name'] );
		$this->assertTrue( $config['consent']['enabled'] );
		$this->assertSame( 'Fréttir', $config['consent']['label'] );
	}

	public function test_update_replaces_the_scope_term_list_so_a_removed_category_is_gone(): void {
		$kitchen = array(
			'taxonomy' => 'product_cat',
			'id'       => 12,
		);
		$garden  = array(
			'taxonomy' => 'product_cat',
			'id'       => 13,
		);

		Enquiry_Config::update(
			array(
				'scope' => array(
					'mode'  => 'only',
					'terms' => array( $kitchen, $garden ),
				),
			)
		);

		$config = Enquiry_Config::update(
			array(
				'scope' => array(
					'mode'  => 'only',
					'terms' => array( $garden ),
				),
			)
		);

		$this->assertSame( array( $garden ), $config['scope']['terms'] );

		$config = Enquiry_Config::update(
			array(
				'scope' => array(
					'mode'  => 'all',
					'terms' => array(),
				),
			)
		);

		$this->assertSame(
			array(
				'mode'  => 'all',
				'terms' => array(),
			),
			$config['scope']
		);
	}

	public function test_a_scope_update_without_terms_keeps_the_stored_terms(): void {
		$kitchen = array(
			'taxonomy' => 'product_cat',
			'id'       => 12,
		);

		Enquiry_Config::update(
			array(
				'scope' => array(
					'mode'  => 'only',
					'terms' => array( $kitchen ),
				),
			)
		);

		$config = Enquiry_Config::update( array( 'scope' => array( 'mode' => 'except' ) ) );

		$this->assertSame( 'except', $config['scope']['mode'] );
		$this->assertSame( array( $kitchen ), $config['scope']['terms'] );
	}

	public function test_a_dashboard_save_never_touches_the_plan_switch(): void {
		Enquiry_Config::update( array( 'entitled' => false ) );

		$config = Enquiry_Config::update(
			array(
				'enabled' => true,
				'tokens'  => array( 'accent' => '#ff0000' ),
			)
		);

		$this->assertFalse( $config['entitled'] );
		$this->assertTrue( $config['enabled'] );
	}

	public function test_a_plan_only_update_leaves_styling_and_the_config_hash_alone(): void {
		$before = Enquiry_Config::update(
			array(
				'enabled'        => true,
				'placement_mode' => 'hook',
				'tokens'         => array( 'accent' => '#ff0000' ),
				'copy'           => array( 'heading' => 'Spurðu okkur' ),
				'scope'          => array(
					'mode'  => 'only',
					'terms' => array(
						array(
							'taxonomy' => 'product_cat',
							'id'       => 12,
						),
					),
				),
			)
		);

		$after = Enquiry_Config::update( array( 'entitled' => false ) );

		$this->assertFalse( $after['entitled'] );
		$this->assertSame( $before['config_hash'], $after['config_hash'] );

		foreach ( array( 'enabled', 'placement_mode', 'placement_position', 'placement_priority', 'preset', 'scope', 'tokens', 'copy', 'fields', 'consent' ) as $key ) {
			$this->assertSame( $before[ $key ], $after[ $key ], $key . ' changed' );
		}

		$restored = Enquiry_Config::update( array( 'entitled' => true ) );

		$this->assertTrue( $restored['entitled'] );
		$this->assertSame( $before['config_hash'], $restored['config_hash'] );
	}

	public function test_the_config_hash_changes_when_something_the_storefront_renders_changes(): void {
		$first  = Enquiry_Config::update( array( 'enabled' => true ) );
		$second = Enquiry_Config::update( array( 'tokens' => array( 'accent' => '#ff0000' ) ) );
		$third  = Enquiry_Config::update( array( 'tokens' => array( 'accent' => '#ff0000' ) ) );

		$this->assertNotSame( $first['config_hash'], $second['config_hash'] );
		$this->assertSame( $second['config_hash'], $third['config_hash'], 'an identical save is the same config' );
	}

	public function test_the_config_hash_covers_everything_but_the_hash_the_timestamp_and_the_plan_switch(): void {
		$config = Enquiry_Config::update(
			array(
				'enabled'  => true,
				'entitled' => false,
				'copy'     => array( 'heading' => 'Spurðu okkur' ),
			)
		);

		$hashable = $config;
		unset( $hashable['config_hash'], $hashable['updated_at'], $hashable['entitled'] );

		$this->assertSame( md5( (string) json_encode( $hashable ) ), $config['config_hash'] );
		$this->assertSame( 32, strlen( $config['config_hash'] ) );
	}

	public function test_update_stamps_the_time_and_saves_one_autoloaded_option(): void {
		$config = Enquiry_Config::update( array( 'enabled' => true ) );

		$this->assertSame( current_time( 'mysql', true ), $config['updated_at'] );
		$this->assertSame( $config, $GLOBALS['__seo_options'][ Enquiry_Config::OPTION ] );
		$this->assertTrue( $GLOBALS['__seo_option_autoload'][ Enquiry_Config::OPTION ] );
	}

	public function test_update_returns_the_full_config_and_the_next_read_sees_it(): void {
		$config = Enquiry_Config::update( array( 'placement_position' => 'summary' ) );

		$this->assertSame( array_keys( Enquiry_Config::defaults() ), array_keys( $config ) );
		$this->assertSame( $config, Enquiry_Config::get() );
		$this->assertSame( 'summary', Enquiry_Config::position() );

		// And it survives a new request (cache dropped, option re-read).
		Enquiry_Config::flush_cache();

		$this->assertSame( $config, Enquiry_Config::get() );
	}

	public function test_a_sanitized_dashboard_payload_round_trips_through_update(): void {
		$config = Enquiry_Config::update(
			Enquiry_Config::sanitize(
				array(
					'enabled'            => true,
					'placement_mode'     => 'hook',
					'placement_position' => 'summary',
					'placement_priority' => 21,
					'scope'              => array(
						'mode'  => 'except',
						'terms' => array(
							array(
								'taxonomy' => 'product_brand',
								'id'       => 4,
							),
						),
					),
					'fields'             => array( 'phone' => 'optional' ),
				)
			)
		);

		$this->assertTrue( Enquiry_Config::is_active() );
		$this->assertTrue( Enquiry_Config::is_auto_placement() );
		$this->assertSame( 'summary', Enquiry_Config::position() );
		$this->assertSame( 21, Enquiry_Config::priority() );
		$this->assertSame( 'except', $config['scope']['mode'] );
		$this->assertSame( 'optional', $config['fields']['phone'] );
		$this->assertSame( 'optional', $config['fields']['name'] );
	}
}
