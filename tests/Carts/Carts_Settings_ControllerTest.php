<?php
/**
 * `GET|POST storedash/v1/carts/settings` — the settings the dashboard pushes
 * to the store. Pins the stored values and the response shape, including the
 * checkout SMS consent keys the helper accepts (nothing in the dashboard sends
 * them yet).
 *
 * @package StoreDash\Tests
 */

namespace StoreDash\Carts\Controllers {

	// The controller calls these unqualified from its own namespace. Options
	// are shared with the cart-service doubles (Cart_Test_State::$options).
	function get_option( $name, $default = false ) {
		return array_key_exists( $name, \Cart_Test_State::$options ) ? \Cart_Test_State::$options[ $name ] : $default;
	}
	function update_option( $name, $value ) {
		\Cart_Test_State::$options[ $name ] = $value;
		return true;
	}
	function rest_sanitize_boolean( $value ) {
		if ( is_string( $value ) ) {
			return ! in_array( strtolower( $value ), array( 'false', '0', '' ), true );
		}
		return (bool) $value;
	}
	function sanitize_text_field( $text ) {
		return trim( strip_tags( (string) $text ) );
	}
	function wp_unslash( $value ) {
		return $value;
	}
}

namespace {

	use PHPUnit\Framework\TestCase;
	use StoreDash\Carts\Controllers\Carts_Settings_Controller;

	require_once __DIR__ . '/cart-stubs.php';
	require_once __DIR__ . '/../../inc/Carts/Controllers/Carts_Settings_Controller.php';

	/**
	 * @covers \StoreDash\Carts\Controllers\Carts_Settings_Controller
	 */
	class Carts_Settings_ControllerTest extends TestCase {

		/** @var Carts_Settings_Controller */
		private $controller;

		protected function setUp(): void {
			Cart_Test_State::reset();
			$this->controller = new Carts_Settings_Controller();
		}

		/** A request whose JSON body is the given array. */
		private function request( array $params ) {
			return new class( $params ) {
				/** @var array */
				private $params;
				public function __construct( array $params ) {
					$this->params = $params;
				}
				public function get_json_params() {
					return $this->params;
				}
			};
		}

		public function test_controller_stands_on_its_own(): void {
			$this->assertFalse( get_parent_class( $this->controller ), 'Permissions come from Base_Permissions in Route_Registry, not from a base controller.' );
			$this->assertSame( array(), class_implements( $this->controller ) );
		}

		public function test_get_returns_the_defaults_of_an_untouched_store(): void {
			$response = $this->controller->get_settings( $this->request( array() ) );

			$this->assertSame(
				array(
					'enabled'                     => true,
					'abandonment_timeout_minutes' => 60,
					'cart_retention_days'         => 30,
					'checkout_optin_enabled'      => false,
					'checkout_optin_label'        => '',
					'checkout_sms_optin_enabled'  => false,
					'checkout_sms_optin_label'    => '',
				),
				$response->data
			);
		}

		public function test_post_stores_every_setting_and_echoes_the_result(): void {
			$response = $this->controller->update_settings(
				$this->request(
					array(
						'enabled'                     => true,
						'abandonment_timeout_minutes' => 90,
						'cart_retention_days'         => 45,
						'checkout_optin_enabled'      => true,
						'checkout_optin_label'        => 'Send me <b>offers</b>',
						'checkout_sms_optin_enabled'  => 'true',
						'checkout_sms_optin_label'    => 'Text me offers',
					)
				)
			);

			$this->assertSame(
				array(
					'woodash_cart_tracking_enabled'      => '1',
					'woodash_cart_abandon_time'          => 90,
					'woodash_cart_retention_days'        => 45,
					'woodash_checkout_optin_enabled'     => '1',
					'woodash_checkout_optin_label'       => 'Send me offers',
					'woodash_checkout_sms_optin_enabled' => '1',
					'woodash_checkout_sms_optin_label'   => 'Text me offers',
				),
				Cart_Test_State::$options
			);
			$this->assertTrue( $response->data['success'] );
			$this->assertSame(
				array(
					'enabled'                     => true,
					'abandonment_timeout_minutes' => 90,
					'cart_retention_days'         => 45,
					'checkout_optin_enabled'      => true,
					'checkout_optin_label'        => 'Send me offers',
					'checkout_sms_optin_enabled'  => true,
					'checkout_sms_optin_label'    => 'Text me offers',
				),
				$response->data['settings']
			);
		}

		/**
		 * The dashboard sends only the keys it manages; a key that is absent
		 * must leave the stored value alone (the SMS consent toggle is set on
		 * some stores and is not part of the dashboard's request).
		 */
		public function test_post_leaves_settings_it_does_not_mention_untouched(): void {
			Cart_Test_State::$options = array(
				'woodash_checkout_sms_optin_enabled' => '1',
				'woodash_checkout_sms_optin_label'   => 'Text me offers',
			);

			$this->controller->update_settings(
				$this->request(
					array(
						'enabled'                     => true,
						'abandonment_timeout_minutes' => 60,
						'cart_retention_days'         => 30,
						'checkout_optin_enabled'      => false,
						'checkout_optin_label'        => '',
					)
				)
			);

			$this->assertSame( '1', Cart_Test_State::$options['woodash_checkout_sms_optin_enabled'] );
			$this->assertSame( 'Text me offers', Cart_Test_State::$options['woodash_checkout_sms_optin_label'] );
			$this->assertSame( '0', Cart_Test_State::$options['woodash_checkout_optin_enabled'] );
		}

		public function test_post_stores_a_disable_as_a_string_and_clamps_the_ranges(): void {
			$response = $this->controller->update_settings(
				$this->request(
					array(
						'enabled'                     => 'false',
						'abandonment_timeout_minutes' => 1,
						'cart_retention_days'         => 9999,
					)
				)
			);

			$this->assertSame( '0', Cart_Test_State::$options['woodash_cart_tracking_enabled'] );
			$this->assertSame( 10, Cart_Test_State::$options['woodash_cart_abandon_time'] );
			$this->assertSame( 365, Cart_Test_State::$options['woodash_cart_retention_days'] );
			$this->assertSame( 10, $response->data['settings']['abandonment_timeout_minutes'] );
		}
	}
}
