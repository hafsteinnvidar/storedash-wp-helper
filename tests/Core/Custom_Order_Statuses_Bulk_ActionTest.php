<?php
/**
 * "Change status to Ready for Pickup" bulk action on the admin orders list.
 *
 * The plugin only has to OFFER the action (add it to the dropdown).
 * WooCommerce itself carries out every `mark_<status>` bulk action whose
 * `wc-<status>` is in wc_get_order_statuses() — on the classic orders list
 * (WC_Admin_List_Table_Orders::handle_bulk_actions(), WooCommerce 6.0+) and on
 * the HPOS orders list (ListTable::handle_bulk_actions()) — and shows its own
 * "N order statuses changed." notice. A second handler of ours ran next to
 * WooCommerce's on the classic list (two status updates, two notices) and was
 * never reached on HPOS.
 *
 * Every test runs in its own PHP process: the fixture records add_filter() /
 * add_action() calls through global doubles that must not leak into other
 * suites.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

/**
 * @covers StoreDash_Custom_Order_Statuses
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class Custom_Order_Statuses_Bulk_ActionTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['sd_test_hooks']         = array();
		$GLOBALS['sd_test_post_statuses'] = array();

		if ( ! function_exists( 'add_filter' ) ) {
			function add_filter( $hook, $callback = null, $priority = 10, $args = 1 ) {
				$GLOBALS['sd_test_hooks'][ $hook ][] = is_array( $callback ) ? $callback[1] : $callback;
			}
		}
		if ( ! function_exists( 'add_action' ) ) {
			function add_action( $hook, $callback = null, $priority = 10, $args = 1 ) {
				add_filter( $hook, $callback, $priority, $args );
			}
		}
		if ( ! function_exists( 'register_post_status' ) ) {
			function register_post_status( $status, $args = array() ) {
				$GLOBALS['sd_test_post_statuses'][ $status ] = $args;
			}
		}
		if ( ! function_exists( '_x' ) ) {
			function _x( $text ) {
				return $text;
			}
		}
		if ( ! function_exists( '_n_noop' ) ) {
			function _n_noop( $singular, $plural ) {
				return array( $singular, $plural );
			}
		}

		require_once dirname( __DIR__, 2 ) . '/inc/services/class-custom-order-statuses.php';

		// Fresh singleton: the constructor is what registers the hooks.
		$instance = new ReflectionProperty( 'StoreDash_Custom_Order_Statuses', 'instance' );
		if ( PHP_VERSION_ID < 80100 ) {
			$instance->setAccessible( true );
		}
		$instance->setValue( null, null );
		StoreDash_Custom_Order_Statuses::instance();
	}

	public function order_list_screens(): array {
		return array(
			'HPOS orders list'    => array( 'woocommerce_page_wc-orders' ),
			'classic orders list' => array( 'edit-shop_order' ),
		);
	}

	/**
	 * @dataProvider order_list_screens
	 */
	public function test_the_action_is_still_offered_in_the_bulk_dropdown( string $screen ): void {
		$this->assertSame( array( 'add_bulk_actions' ), $GLOBALS['sd_test_hooks'][ 'bulk_actions-' . $screen ] ?? array() );

		$actions = StoreDash_Custom_Order_Statuses::instance()->add_bulk_actions( array( 'trash' => 'Move to Trash' ) );

		$this->assertSame(
			array(
				'trash'             => 'Move to Trash',
				'mark_ready-pickup' => 'Change status to Ready for Pickup',
			),
			$actions
		);
	}

	/**
	 * @dataProvider order_list_screens
	 */
	public function test_carrying_the_action_out_is_left_to_woocommerce( string $screen ): void {
		$this->assertArrayNotHasKey( 'handle_bulk_actions-' . $screen, $GLOBALS['sd_test_hooks'] );
	}

	public function test_no_second_success_notice_is_registered(): void {
		$this->assertArrayNotHasKey( 'admin_notices', $GLOBALS['sd_test_hooks'] );
	}

	public function test_the_status_is_registered_so_woocommerce_accepts_the_action(): void {
		// WooCommerce only carries out mark_ready-pickup when wc-ready-pickup
		// is in wc_get_order_statuses(): that is this filter.
		$this->assertSame( array( 'add_to_wc_statuses' ), $GLOBALS['sd_test_hooks']['wc_order_statuses'] ?? array() );
		$this->assertArrayHasKey( 'wc-ready-pickup', $GLOBALS['sd_test_post_statuses'] );

		$statuses = StoreDash_Custom_Order_Statuses::instance()->add_to_wc_statuses(
			array(
				'wc-processing' => 'Processing',
				'wc-completed'  => 'Completed',
			)
		);

		$this->assertArrayHasKey( 'wc-ready-pickup', $statuses );
	}
}
