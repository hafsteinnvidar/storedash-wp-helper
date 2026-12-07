<?php
/**
 * Classic checkout: a kennitala the helper drops must not survive on the order
 * under WooCommerce core's own `_billing_kennitala` copy.
 *
 * WC_Checkout::create_order() stores every posted `billing_*` field that has no
 * setter as `_billing_*` order meta — raw, for any country — and only then
 * fires `woocommerce_checkout_create_order`. The field is merely hidden (not
 * removed) for a non-Icelandic billing country and is prefilled from the
 * customer's saved kennitala, so a foreign-billing order used to keep the
 * value under `_billing_kennitala`, the first key the DK invoice builder reads.
 *
 * Also pins what must NOT change: a valid kennitala for an Icelandic address is
 * stored exactly as before (core's raw copy untouched + the normalised
 * `billing_kennitala`), and another plugin's kennitala field keeps its own meta.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Services\DK\DK_Config;
use StoreDash\Services\DK\DK_Kennitala_Field;

require_once __DIR__ . '/dk-stubs.php';

if ( ! class_exists( 'DK_Test_Checkout_Order' ) ) {
	/**
	 * Order stub with WC_Data::delete_meta_data() (the shared stub has none).
	 */
	class DK_Test_Checkout_Order extends WC_Order { // phpcs:ignore
		public function delete_meta_data( $key ) {
			unset( $this->meta[ $key ] );
		}
	}
}

/**
 * @covers \StoreDash\Services\DK\DK_Kennitala_Field
 */
class DK_Kennitala_Field_Classic_Core_CopyTest extends TestCase {

	const VALID   = '0101302989';
	const INVALID = '0101302999';

	protected function setUp(): void {
		DK_Test_WP::reset();
		$ref = new ReflectionProperty( DK_Config::class, 'cache' );
		if ( PHP_VERSION_ID < 80100 ) {
			$ref->setAccessible( true );
		}
		$ref->setValue( null, null );
		// The file self-instantiates once; first load happens with the mode off.
		if ( ! class_exists( DK_Kennitala_Field::class ) ) {
			require_once __DIR__ . '/../../inc/services/dk/class-dk-kennitala-field.php';
			DK_Test_WP::reset();
		}
	}

	private function configure( string $mode ): DK_Kennitala_Field {
		DK_Config::update( array( 'kennitala_mode' => $mode, 'kennitala_position' => 'top' ) );
		return new DK_Kennitala_Field();
	}

	private function billing_fields(): array {
		return array(
			'billing' => array(
				'billing_first_name' => array( 'priority' => 10 ),
				'billing_country'    => array( 'priority' => 40 ),
			),
		);
	}

	/**
	 * Order as WC_Checkout::create_order() hands it to the hook: core's loop has
	 * already copied the raw posted value to `_billing_kennitala`.
	 *
	 * @param mixed $posted Raw posted `billing_kennitala`.
	 */
	private function order_after_core_loop( $posted ): DK_Test_Checkout_Order {
		$order                             = new DK_Test_Checkout_Order();
		$order->meta['_billing_kennitala'] = $posted;
		return $order;
	}

	public function test_foreign_billing_order_does_not_keep_the_hidden_prefilled_kennitala(): void {
		$field = $this->configure( 'optional' );
		$field->add_classic_field( $this->billing_fields() );

		$order = $this->order_after_core_loop( '010130-2989' );
		$field->save_to_order_classic( $order, array( 'billing_country' => 'NO', 'billing_kennitala' => '010130-2989' ) );

		$this->assertArrayNotHasKey( '_billing_kennitala', $order->meta, 'core\'s raw copy must be dropped together with the helper\'s own key' );
		$this->assertArrayNotHasKey( 'billing_kennitala', $order->meta );
	}

	public function test_bad_checksum_value_is_dropped_from_cores_copy_too(): void {
		$field = $this->configure( 'optional' );
		$field->add_classic_field( $this->billing_fields() );

		$order = $this->order_after_core_loop( self::INVALID );
		$field->save_to_order_classic( $order, array( 'billing_country' => 'IS', 'billing_kennitala' => self::INVALID ) );

		$this->assertArrayNotHasKey( '_billing_kennitala', $order->meta );
		$this->assertArrayNotHasKey( 'billing_kennitala', $order->meta );
	}

	public function test_valid_icelandic_kennitala_is_stored_exactly_as_before(): void {
		$field = $this->configure( 'required' );
		$field->add_classic_field( $this->billing_fields() );

		$order = $this->order_after_core_loop( '010130-2989' );
		$field->save_to_order_classic( $order, array( 'billing_country' => 'IS', 'billing_kennitala' => '010130-2989' ) );

		$this->assertSame(
			array(
				'_billing_kennitala' => '010130-2989', // Core's copy, as typed.
				'billing_kennitala'  => self::VALID,   // The helper's normalised key.
			),
			$order->meta
		);
		$this->assertSame( 0, $order->saves, 'create_order hook: WooCommerce saves afterwards' );
	}

	public function test_empty_field_leaves_the_order_as_core_built_it(): void {
		$field = $this->configure( 'optional' );
		$field->add_classic_field( $this->billing_fields() );

		$order = $this->order_after_core_loop( '' );
		$field->save_to_order_classic( $order, array( 'billing_country' => 'NO', 'billing_kennitala' => '' ) );

		$this->assertSame( array( '_billing_kennitala' => '' ), $order->meta );
	}

	public function test_another_plugins_kennitala_field_keeps_its_own_meta(): void {
		$field  = $this->configure( 'optional' );
		$fields = $this->billing_fields();
		$fields['billing']['billing_kennitala'] = array( 'priority' => 5 ); // Owned by another plugin.
		$this->assertSame( $fields, $field->add_classic_field( $fields ), 'ours is not added' );

		$order = $this->order_after_core_loop( self::VALID );
		$field->save_to_order_classic( $order, array( 'billing_country' => 'NO', 'billing_kennitala' => self::VALID ) );

		$this->assertSame( array( '_billing_kennitala' => self::VALID ), $order->meta, 'not our field → not our meta to remove' );
	}
}
