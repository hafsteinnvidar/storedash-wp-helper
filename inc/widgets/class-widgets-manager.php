<?php
/**
 * Widgets Manager
 *
 * @package StoreDash\Widgets
 * @since   1.0.0
 */

namespace StoreDash\Widgets;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Widgets Manager Class
 */
class Widgets_Manager {

	/**
	 * Instance
	 *
	 * @var Widgets_Manager
	 */
	private static $instance = null;

	/**
	 * Get instance
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor
	 */
	public function __construct() {
		// The widgets' styles and scripts (named by their get_style_depends() /
		// get_script_depends()) are NOT registered here. Waitlist_Placement,
		// Enquiry_Placement and Signup_Shortcode register and localize them on
		// `wp_enqueue_scripts` priority 5 on every site, Elementor or not.
		// Registering them again here printed each script's data object a
		// second time, and the later copy overrode the first.
		add_action( 'elementor/widgets/register', array( $this, 'register_widgets' ) );
	}

	/**
	 * Register widgets
	 */
	public function register_widgets( $widgets_manager ) {
		if ( ! did_action( 'elementor/loaded' ) ) {
			return;
		}

		require_once STOREDASH_PATH . 'inc/widgets/class-back-in-stock-widget.php';
		require_once STOREDASH_PATH . 'inc/widgets/class-product-enquiry-widget.php';
		require_once STOREDASH_PATH . 'inc/widgets/class-signup-widget.php';

		$widgets_manager->register( new Back_In_Stock_Widget() );
		$widgets_manager->register( new Product_Enquiry_Widget() );
		$widgets_manager->register( new Signup_Widget() );
	}
}

// Initialize
Widgets_Manager::instance();
