<?php
/**
 * Elementor Widget Compat (base adapter)
 *
 * Opens a Display_Price_Scope around the Elementor widgets of ONE third-party
 * add-on, so that add-on's own discount badge / price arithmetic sees the
 * Storedash discount price. See Display_Price_Scope for the why.
 *
 * Supporting another Elementor add-on is a subclass that answers one question
 * — "is this widget one of yours that renders product cards?" — plus one line
 * in Discounts_Manager::init_discount_hooks().
 *
 * @package StoreDash\Discounts\Compat
 * @since   1.35.0
 */

namespace StoreDash\Discounts\Compat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Scopes discounted prices to a third-party add-on's Elementor widgets.
 *
 * @since 1.35.0
 */
abstract class Elementor_Widget_Compat {

	/**
	 * Shared price scope.
	 *
	 * @since 1.35.0
	 * @var Display_Price_Scope
	 */
	protected $scope;

	/**
	 * Widgets we opened a scope for and have not closed yet (object ids, in
	 * render order). Only the widget that opened a scope may close it.
	 *
	 * @since 1.35.0
	 * @var int[]
	 */
	protected $open = array();

	/**
	 * Constructor.
	 *
	 * @since 1.35.0
	 *
	 * @param Display_Price_Scope $scope Shared price scope.
	 */
	public function __construct( Display_Price_Scope $scope ) {
		$this->scope = $scope;
	}

	/**
	 * Whether a widget belongs to this add-on AND renders product cards.
	 *
	 * Keep this an allow-list in spirit: a widget wrongly left out only keeps
	 * its "0%" badge, while a cart/checkout widget wrongly let in would show a
	 * display-context price on a cart line.
	 *
	 * @since 1.35.0
	 *
	 * @param string $widget_name Elementor widget name (Widget_Base::get_name()).
	 * @return bool
	 */
	abstract protected function supports_widget( $widget_name );

	/**
	 * Register the Elementor render hooks.
	 *
	 * Elementor fires these as a pair around every widget it prints. They cost
	 * nothing when Elementor (or the add-on) is not installed — the actions
	 * simply never fire.
	 *
	 * @since 1.35.0
	 */
	public function register_hooks() {
		// First in / last out, so the scope wraps everything else hooked here.
		add_action( 'elementor/frontend/widget/before_render', array( $this, 'before_widget' ), 1 );
		add_action( 'elementor/frontend/widget/after_render', array( $this, 'after_widget' ), 999 );
	}

	/**
	 * Open the scope when one of our widgets starts rendering.
	 *
	 * @since 1.35.0
	 *
	 * @param object $widget Elementor widget instance.
	 */
	public function before_widget( $widget ) {
		if ( ! $this->should_scope( $widget ) ) {
			return;
		}

		$this->open[] = spl_object_id( $widget );
		$this->scope->enter();
	}

	/**
	 * Close the scope when the widget that opened it finishes rendering.
	 *
	 * @since 1.35.0
	 *
	 * @param object $widget Elementor widget instance.
	 */
	public function after_widget( $widget ) {
		if ( ! is_object( $widget ) || empty( $this->open ) ) {
			return;
		}

		if ( end( $this->open ) !== spl_object_id( $widget ) ) {
			return;
		}

		array_pop( $this->open );
		$this->scope->leave();
	}

	/**
	 * Whether this widget render should get discounted prices.
	 *
	 * @since 1.35.0
	 *
	 * @param mixed $widget Elementor widget instance.
	 * @return bool
	 */
	protected function should_scope( $widget ) {
		if ( ! is_object( $widget ) || ! method_exists( $widget, 'get_name' ) ) {
			return false;
		}

		// Cart and checkout are priced by the cart engine, same rule
		// Dynamic_Price_Display follows.
		if ( $this->is_cart_or_checkout() ) {
			return false;
		}

		$name     = (string) $widget->get_name();
		$supports = $this->supports_widget( $name );

		/**
		 * Override which Elementor widgets get Storedash discount prices.
		 *
		 * @since 1.35.0
		 *
		 * @param bool   $supports Whether the widget is scoped.
		 * @param string $name     Elementor widget name.
		 * @param object $widget   Elementor widget instance.
		 */
		if ( function_exists( 'apply_filters' ) ) {
			$supports = (bool) apply_filters( 'storedash_discount_compat_widget', $supports, $name, $widget );
		}

		return $supports;
	}

	/**
	 * Whether the current page is the cart or the checkout.
	 *
	 * @since 1.35.0
	 *
	 * @return bool
	 */
	protected function is_cart_or_checkout() {
		return ( function_exists( 'is_cart' ) && is_cart() )
			|| ( function_exists( 'is_checkout' ) && is_checkout() );
	}
}
