<?php
/**
 * Stubs + class loading for the standalone Elementor widget suites. Not a
 * test file: loaded via require_once.
 *
 * Elementor is not installed in the test environment, so the three classes
 * the enquiry widget touches are doubled here. The widget classes live in the
 * `StoreDash\Widgets` namespace and every WordPress function they call is
 * stubbed IN that namespace (PHP resolves an unqualified call to the
 * namespaced function first), sharing state with the enquiry stubs through
 * `$GLOBALS['__enquiry']`.
 *
 * @package StoreDash\Tests\Widgets
 */

namespace Elementor {

	if ( ! class_exists( '\Elementor\Widget_Base' ) ) {
		class Widget_Base {

			/** @var array What get_settings_for_display() returns. */
			public $test_settings = array();

			public function get_settings_for_display() {
				return $this->test_settings;
			}

			public function get_id() {
				return 'abc1234';
			}
		}
	}

	if ( ! class_exists( '\Elementor\Plugin' ) ) {
		class Plugin {

			/** @var object|null */
			public static $instance = null;
		}
	}

	if ( ! class_exists( '\Elementor\Icons_Manager' ) ) {
		class Icons_Manager {

			public static function render_icon( $icon, $attributes = array(), $tag = 'i' ) {
				echo '<i class="test-icon"></i>';
			}
		}
	}
}

namespace StoreDash\Widgets {

	function add_action( $hook, $callback = null, $priority = 10, $args = 1 ) {
		$GLOBALS['__enquiry']['hooks'][] = array( $hook, $callback, $priority );
		return true;
	}

	function did_action( $hook ) {
		return 0;
	}

	function is_product() {
		return ! empty( $GLOBALS['__enquiry']['is_product'] );
	}

	function esc_attr( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}

	function esc_html( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}

	function esc_html__( $text, $domain = 'default' ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}

	function wp_create_nonce( $action = -1 ) {
		return 'nonce-' . $action;
	}

	function admin_url( $path = '' ) {
		return 'https://shop.test/wp-admin/' . $path;
	}

	/**
	 * The enquiry widget no longer calls this. It stays so that a
	 * re-introduced call shows up as a failing "no unused nonce field"
	 * assertion instead of an undefined-function fatal.
	 */
	function wp_nonce_field( $action = -1, $name = '_wpnonce', $referer = true, $display = true ) {
		$html = '<input type="hidden" id="' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( wp_create_nonce( $action ) ) . '" />';
		if ( $referer ) {
			$html .= '<input type="hidden" name="_wp_http_referer" value="/product/test/" />';
		}

		if ( $display ) {
			echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}

		return $html;
	}

	function wp_register_style( $handle, $src = '', $deps = array(), $ver = false, $media = 'all' ) {
		return \Enquiry_Test_Env::register_asset( 'styles', $handle, $src, $ver, null );
	}

	function wp_register_script( $handle, $src = '', $deps = array(), $ver = false, $args = array() ) {
		return \Enquiry_Test_Env::register_asset( 'scripts', $handle, $src, $ver, $args );
	}

	function wp_localize_script( $handle, $object_name, $l10n ) {
		return \Enquiry_Test_Env::localize_script( $handle, $object_name, $l10n );
	}
}

namespace {

	require_once dirname( __DIR__ ) . '/Enquiry/enquiry-stubs.php';

	$GLOBALS['__enquiry'] = array( 'hooks' => array() );

	// Widgets_Manager instantiates itself on load, which only records hooks.
	require_once dirname( __DIR__, 2 ) . '/inc/widgets/class-widgets-manager.php';
	require_once dirname( __DIR__, 2 ) . '/inc/widgets/class-product-enquiry-widget.php';

	unset( $GLOBALS['__enquiry'] );

	/**
	 * The enquiry widget with its protected render() opened up.
	 */
	class Product_Enquiry_Widget_Test_Double extends \StoreDash\Widgets\Product_Enquiry_Widget {

		/**
		 * What the widget prints on the page.
		 */
		public function output(): string {
			ob_start();
			$this->render();

			return (string) ob_get_clean();
		}
	}

	/**
	 * Elementor's editor, as far as the widget asks about it.
	 */
	class Enquiry_Widget_Test_Editor {

		/** @var bool */
		public $edit_mode = false;

		public function is_edit_mode() {
			return $this->edit_mode;
		}
	}
}
