<?php
/**
 * Unit tests for StoreDash\Services\DK\DK_Kennitala_Field.
 *
 * Hook registration + the classic/block callbacks that decide what is saved.
 * Rendering and WooCommerce's own required-field validation are WordPress
 * glue verified on a live store.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Services\DK\DK_Config;
use StoreDash\Services\DK\DK_Kennitala;
use StoreDash\Services\DK\DK_Kennitala_Field;

require_once __DIR__ . '/dk-stubs.php';

/**
 * @covers \StoreDash\Services\DK\DK_Kennitala_Field
 */
class DK_Kennitala_FieldTest extends TestCase {

	const VALID   = '0101302989';
	const INVALID = '0101302999';

	/**
	 * True when this process loaded the class file while hooks were being
	 * recorded, i.e. the 'mode off → no hooks' check in setUp() was a real one.
	 *
	 * @var bool
	 */
	private static $file_load_was_recorded = false;

	protected function setUp(): void {
		DK_Test_WP::reset();
		$ref = new ReflectionProperty( DK_Config::class, 'cache' );
		if ( PHP_VERSION_ID < 80100 ) {
			$ref->setAccessible( true );
		}
		$ref->setValue( null, null );
		// The file self-instantiates once; load it lazily so the first load
		// happens with a known (off) config and registers nothing.
		if ( ! class_exists( DK_Kennitala_Field::class ) ) {
			$recorded = self::hooks_are_recorded();
			require_once __DIR__ . '/../../inc/services/dk/class-dk-kennitala-field.php';
			$this->assertSame( array(), DK_Test_WP::$hooks, 'mode off → no hooks' );
			self::$file_load_was_recorded = $recorded;
			DK_Test_WP::reset();
		}
	}

	/**
	 * Whether add_action() / add_filter() write to DK_Test_WP::$hooks.
	 *
	 * In a full run another test file defines both as no-ops before dk-stubs.php
	 * loads, and then nothing is recorded. The registration tests below run in
	 * their own process (PHPUnit loads only tests/bootstrap.php + this file
	 * there), so the recording stubs in dk-stubs.php are the ones defined.
	 *
	 * @return bool
	 */
	private static function hooks_are_recorded(): bool {
		$before = DK_Test_WP::$hooks;
		add_filter( 'dk_test_probe_filter', 'dk_test_probe' );
		add_action( 'dk_test_probe_action', 'dk_test_probe' );
		$recorded = isset( DK_Test_WP::$hooks['dk_test_probe_filter'], DK_Test_WP::$hooks['dk_test_probe_action'] );
		DK_Test_WP::$hooks = $before;
		return $recorded;
	}

	/**
	 * Fail loudly (never skip) when hook recording is off: without it every
	 * "registers nothing" check passes whatever the constructor does.
	 */
	private function assert_hooks_are_recorded(): void {
		$this->assertTrue(
			self::hooks_are_recorded(),
			'add_action()/add_filter() must be the recording stubs from dk-stubs.php — this test has to run in its own process'
		);
	}

	private function configure( string $mode, string $position = 'top' ): DK_Kennitala_Field {
		DK_Config::update( array( 'kennitala_mode' => $mode, 'kennitala_position' => $position ) );
		DK_Test_WP::$hooks = array();
		return new DK_Kennitala_Field();
	}

	private function billing_fields(): array {
		return array(
			'billing' => array(
				'billing_first_name' => array( 'priority' => 10 ),
				'billing_country'    => array( 'priority' => 40 ),
				'billing_email'      => array( 'priority' => 110 ),
			),
		);
	}

	// ── Registration ────────────────────────────────────────────────────

	// These run in a separate process each: see hooks_are_recorded().

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_loading_the_file_with_mode_off_registers_nothing(): void {
		// The file-scope `new DK_Kennitala_Field()` ran in setUp() of this very
		// process, with the mode off, and setUp() asserted an empty hook list.
		$this->assertTrue( self::$file_load_was_recorded, 'the file must have been loaded in this process with hook recording on' );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_off_registers_nothing(): void {
		$this->assert_hooks_are_recorded();
		$this->configure( 'off' );
		$this->assertSame( array(), DK_Test_WP::$hooks );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_optional_registers_classic_and_block_hooks(): void {
		$this->assert_hooks_are_recorded();
		$this->configure( 'optional' );
		$hooks = array_keys( DK_Test_WP::$hooks );
		foreach ( array(
			'woocommerce_checkout_fields',
			'woocommerce_after_checkout_validation',
			'woocommerce_checkout_create_order',
			'woocommerce_checkout_update_customer',
			'woocommerce_checkout_get_value',
			'wp_footer',
			'woocommerce_init',
			'woocommerce_blocks_validate_location_address_fields',
			'woocommerce_store_api_checkout_order_processed',
			'woocommerce_admin_order_data_after_billing_address',
		) as $hook ) {
			$this->assertContains( $hook, $hooks );
		}
		$this->assertSame( 30, DK_Test_WP::$hooks['woocommerce_checkout_fields'][0]['priority'], 'after DKSync add(10)+move(20)' );
	}

	/**
	 * The whole registration contract: exactly these hooks, each once, on these
	 * methods and priorities — for both modes that turn the field on.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @dataProvider enabled_modes
	 *
	 * @param string $mode kennitala_mode.
	 */
	public function test_enabled_modes_register_exactly_the_documented_hooks( string $mode ): void {
		$this->assert_hooks_are_recorded();
		$field = $this->configure( $mode );

		$registered = array();
		foreach ( DK_Test_WP::$hooks as $hook => $entries ) {
			$this->assertCount( 1, $entries, $hook . ' is registered once' );
			$this->assertSame( $field, $entries[0]['callback'][0], $hook . ' calls back into the field instance' );
			$registered[ $hook ] = array( $entries[0]['callback'][1], $entries[0]['priority'] );
		}
		ksort( $registered );

		$expected = array(
			// Classic checkout.
			'woocommerce_checkout_fields'                         => array( 'add_classic_field', 30 ),
			'woocommerce_after_checkout_validation'               => array( 'validate_classic', 10 ),
			'woocommerce_checkout_create_order'                   => array( 'save_to_order_classic', 10 ),
			'woocommerce_checkout_update_customer'                => array( 'save_to_customer_classic', 10 ),
			'woocommerce_checkout_get_value'                      => array( 'prefill_classic', 10 ),
			'wp_footer'                                           => array( 'print_classic_script', 30 ),
			// Block checkout.
			'woocommerce_init'                                    => array( 'register_block_field', 20 ),
			'woocommerce_blocks_validate_location_address_fields' => array( 'validate_block_address', 10 ),
			'woocommerce_store_api_checkout_order_processed'      => array( 'bridge_block_to_order_meta', 15 ),
			// Admin order screen.
			'woocommerce_admin_order_data_after_billing_address'  => array( 'render_admin', 10 ),
		);
		ksort( $expected );

		$this->assertSame( $expected, $registered );
	}

	public function enabled_modes(): array {
		return array(
			'optional' => array( 'optional' ),
			'required' => array( 'required' ),
		);
	}

	// ── Classic: field definition ───────────────────────────────────────

	public function test_classic_field_added_with_position_priority(): void {
		$field  = $this->configure( 'optional', 'after_phone' );
		$fields = $field->add_classic_field( $this->billing_fields() );
		$def    = $fields['billing']['billing_kennitala'];
		$this->assertSame( 105, $def['priority'] );
		$this->assertSame( 'text', $def['type'] );
		$this->assertFalse( $def['required'] );
		$this->assertSame( 'numeric', $def['custom_attributes']['inputmode'] );
	}

	public function test_classic_required_only_for_icelandic_posted_country(): void {
		$field = $this->configure( 'required' );

		$_POST['billing_country'] = 'IS';
		$this->assertTrue( $field->add_classic_field( $this->billing_fields() )['billing']['billing_kennitala']['required'] );

		$_POST['billing_country'] = 'DK';
		$this->assertFalse( $field->add_classic_field( $this->billing_fields() )['billing']['billing_kennitala']['required'] );

		unset( $_POST['billing_country'] );
		$this->assertFalse( $field->add_classic_field( $this->billing_fields() )['billing']['billing_kennitala']['required'], 'unknown country → not required' );
	}

	public function test_classic_field_not_added_when_dksync_has_one(): void {
		$field  = $this->configure( 'required' );
		$fields = $this->billing_fields();
		$fields['billing']['billing_dk_ssn'] = array( 'priority' => 5 );
		$out = $field->add_classic_field( $fields );
		$this->assertArrayNotHasKey( 'billing_kennitala', $out['billing'] );
		$this->assertSame( $fields, $out );
	}

	public function test_classic_field_tolerates_non_array_input(): void {
		$field = $this->configure( 'optional' );
		$this->assertNull( $field->add_classic_field( null ) );
	}

	// ── Classic: validation ─────────────────────────────────────────────

	public function test_classic_validation_rejects_bad_checksum_for_iceland(): void {
		$field  = $this->configure( 'optional' );
		$errors = new DK_Test_Errors();
		$field->validate_classic( array( 'billing_country' => 'IS', 'billing_kennitala' => self::INVALID ), $errors );
		$this->assertSame( array( 'storedash_kennitala' ), $errors->get_error_codes() );
	}

	public function test_classic_validation_accepts_valid_and_empty(): void {
		$field  = $this->configure( 'required' );
		$errors = new DK_Test_Errors();
		$field->validate_classic( array( 'billing_country' => 'IS', 'billing_kennitala' => '010130-2989' ), $errors );
		$field->validate_classic( array( 'billing_country' => 'IS', 'billing_kennitala' => '' ), $errors );
		$field->validate_classic( array( 'billing_country' => 'IS' ), $errors );
		$this->assertSame( array(), $errors->get_error_codes(), 'required is WooCommerce\'s check, not ours' );
	}

	public function test_classic_validation_skips_other_countries(): void {
		$field  = $this->configure( 'required' );
		$errors = new DK_Test_Errors();
		$field->validate_classic( array( 'billing_country' => 'DK', 'billing_kennitala' => self::INVALID ), $errors );
		$this->assertSame( array(), $errors->get_error_codes() );
	}

	// ── Classic: persistence ────────────────────────────────────────────

	public function test_classic_saves_normalised_value_on_order(): void {
		$field = $this->configure( 'optional' );
		$order = new WC_Order();
		$field->save_to_order_classic( $order, array( 'billing_country' => 'IS', 'billing_kennitala' => '010130-2989' ) );
		$this->assertSame( self::VALID, $order->meta['billing_kennitala'] );
		$this->assertSame( 0, $order->saves, 'create_order hook: WooCommerce saves afterwards' );
	}

	public function test_classic_drops_invalid_or_foreign_values(): void {
		$field = $this->configure( 'optional' );

		$order = new WC_Order();
		$field->save_to_order_classic( $order, array( 'billing_country' => 'IS', 'billing_kennitala' => self::INVALID ) );
		$this->assertArrayNotHasKey( 'billing_kennitala', $order->meta );

		$order = new WC_Order();
		$field->save_to_order_classic( $order, array( 'billing_country' => 'NO', 'billing_kennitala' => self::VALID ) );
		$this->assertArrayNotHasKey( 'billing_kennitala', $order->meta );

		$order = new WC_Order();
		$field->save_to_order_classic( $order, array( 'billing_country' => 'IS' ) );
		$this->assertArrayNotHasKey( 'billing_kennitala', $order->meta );
	}

	public function test_classic_saves_to_customer_too(): void {
		$field    = $this->configure( 'optional' );
		$customer = new WC_Order(); // Same meta surface as WC_Customer for this purpose.
		$field->save_to_customer_classic( $customer, array( 'billing_country' => 'IS', 'billing_kennitala' => self::VALID ) );
		$this->assertSame( self::VALID, $customer->meta['billing_kennitala'] );
	}

	public function test_classic_prefill_uses_customer_meta_formatted(): void {
		$field = $this->configure( 'optional' );
		$this->assertSame( 'x', $field->prefill_classic( 'x', 'billing_kennitala' ), 'existing value wins' );
		$this->assertNull( $field->prefill_classic( null, 'billing_kennitala' ), 'guest → untouched' );

		DK_Test_WP::$user_id   = 7;
		DK_Test_WP::$user_meta = array( 'billing_kennitala' => self::VALID );
		$this->assertSame( '010130-2989', $field->prefill_classic( null, 'billing_kennitala' ) );
		$this->assertSame( 'other', $field->prefill_classic( 'other', 'billing_email' ), 'other fields untouched' );
	}

	// ── Block checkout ──────────────────────────────────────────────────

	public function test_block_required_check_only_for_icelandic_billing(): void {
		$field = $this->configure( 'required' );

		$errors = new DK_Test_Errors();
		$field->validate_block_address( $errors, array( 'country' => 'IS', 'storedash/kennitala' => '' ), 'billing' );
		$this->assertSame( array( 'storedash_kennitala_required' ), $errors->get_error_codes() );

		$errors = new DK_Test_Errors();
		$field->validate_block_address( $errors, array( 'country' => 'IS', 'storedash/kennitala' => '' ), 'shipping' );
		$field->validate_block_address( $errors, array( 'country' => 'SE', 'storedash/kennitala' => '' ), 'billing' );
		$field->validate_block_address( $errors, array( 'country' => 'IS', 'storedash/kennitala' => self::VALID ), 'billing' );
		$this->assertSame( array(), $errors->get_error_codes() );
	}

	public function test_block_required_check_is_silent_in_optional_mode(): void {
		$field  = $this->configure( 'optional' );
		$errors = new DK_Test_Errors();
		$field->validate_block_address( $errors, array( 'country' => 'IS', 'storedash/kennitala' => '' ), 'billing' );
		$this->assertSame( array(), $errors->get_error_codes() );
	}

	public function test_block_required_check_skipped_when_another_kennitala_field_exists(): void {
		$field = $this->configure( 'required' );
		$ref   = new ReflectionProperty( DK_Kennitala_Field::class, 'block_conflict' );
		if ( PHP_VERSION_ID < 80100 ) {
			$ref->setAccessible( true );
		}
		$ref->setValue( $field, 'shop/kennitala' );
		$errors = new DK_Test_Errors();
		$field->validate_block_address( $errors, array( 'country' => 'IS' ), 'billing' );
		$this->assertSame( array(), $errors->get_error_codes(), 'headless checkout filling only the other field is not refused' );
	}

	public function test_other_kennitala_field_id(): void {
		$this->assertSame(
			'shop/kennitala',
			DK_Kennitala_Field::other_kennitala_field_id(
				array(
					'storedash/kennitala' => array( 'label' => 'Kennitala' ),
					'shop/kennitala'      => array( 'label' => 'Kennitala' ),
				)
			),
			'id match; our own field is ignored'
		);
		$this->assertSame( 'shop/national-id', DK_Kennitala_Field::other_kennitala_field_id( array( 'shop/national-id' => array( 'label' => 'Kennitala kaupanda' ) ) ), 'label match' );
		$this->assertSame( 'shop/ssn', DK_Kennitala_Field::other_kennitala_field_id( array( 'shop/ssn' => array() ) ) );
		$this->assertSame( 'shop/billing-ssn', DK_Kennitala_Field::other_kennitala_field_id( array( 'shop/billing-ssn' => array() ) ) );
		$this->assertNull(
			DK_Kennitala_Field::other_kennitala_field_id(
				array(
					'storedash/kennitala'  => array( 'label' => 'Kennitala' ),
					'shop/businessname'    => array( 'label' => 'Business name' ),
					'shop/po-number'       => array( 'label' => 'PO number' ),
				)
			)
		);
		$this->assertNull( DK_Kennitala_Field::other_kennitala_field_id( array() ) );
	}

	public function test_block_bridge_copies_to_canonical_meta(): void {
		$field = $this->configure( 'optional' );
		$order = new WC_Order();
		$order->meta['_wc_billing/storedash/kennitala'] = '010130-2989';
		$field->bridge_block_to_order_meta( $order );
		$this->assertSame( self::VALID, $order->meta['billing_kennitala'] );
		$this->assertSame( 1, $order->saves );
	}

	public function test_block_bridge_skips_invalid_foreign_or_already_set(): void {
		$field = $this->configure( 'optional' );

		$order = new WC_Order();
		$order->meta['_wc_billing/storedash/kennitala'] = self::INVALID;
		$field->bridge_block_to_order_meta( $order );
		$this->assertArrayNotHasKey( 'billing_kennitala', $order->meta );

		$order                  = new WC_Order();
		$order->billing_country = 'DE';
		$order->meta['_wc_billing/storedash/kennitala'] = self::VALID;
		$field->bridge_block_to_order_meta( $order );
		$this->assertArrayNotHasKey( 'billing_kennitala', $order->meta );

		$order = new WC_Order();
		$order->meta['billing_kennitala'] = '5302697609';
		$order->meta['_wc_billing/storedash/kennitala'] = self::VALID;
		$field->bridge_block_to_order_meta( $order );
		$this->assertSame( '5302697609', $order->meta['billing_kennitala'], 'classic value kept' );
		$this->assertSame( 0, $order->saves );
	}

	public function test_is_iceland(): void {
		$this->assertTrue( DK_Kennitala_Field::is_iceland( 'is' ) );
		$this->assertTrue( DK_Kennitala_Field::is_iceland( ' IS ' ) );
		$this->assertFalse( DK_Kennitala_Field::is_iceland( '' ) );
		$this->assertFalse( DK_Kennitala_Field::is_iceland( 'ISL' ) );
	}
}
