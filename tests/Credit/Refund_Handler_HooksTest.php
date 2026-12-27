<?php
/**
 * Which WooCommerce hooks Refund_Handler listens to (store-credit ultra audit
 * 2026-12-24 CI-9: a failed order; CI-10: a deleted refund).
 *
 * @package StoreDash\Tests\Credit
 */

namespace StoreDash\Credit\Engine {

	/** Records while a test asks for it; otherwise the global stub, if any. */
	function add_action( ...$args ) {
		if ( isset( $GLOBALS['__credit_refund_hooks'] ) ) {
			$GLOBALS['__credit_refund_hooks'][ $args[0] ] = array( $args[1][1], $args[3] ?? 1 );
			return true;
		}
		return \function_exists( 'add_action' ) ? \add_action( ...$args ) : true;
	}
}

namespace {

	use PHPUnit\Framework\TestCase;
	use StoreDash\Credit\Engine\Refund_Handler;

	require_once __DIR__ . '/credit-engine-stubs.php';

	/**
	 * @covers \StoreDash\Credit\Engine\Refund_Handler::register_hooks
	 */
	class Refund_Handler_HooksTest extends TestCase {

		protected function tearDown(): void {
			unset( $GLOBALS['__credit_refund_hooks'] );
		}

		public function test_registered_hooks(): void {
			$GLOBALS['__credit_refund_hooks'] = array();

			( new Refund_Handler( new Memory_Ledger() ) )->register_hooks();

			$this->assertEquals(
				array(
					'woocommerce_order_refunded'         => array( 'on_refund', 2 ),
					'woocommerce_order_status_cancelled' => array( 'on_cancelled', 1 ),
					'woocommerce_order_status_failed'    => array( 'on_cancelled', 1 ),
					'woocommerce_order_status_refunded'  => array( 'on_status_refunded', 1 ),
					'woocommerce_refund_deleted'         => array( 'on_refund_deleted', 2 ),
					'woocommerce_rest_delete_shop_order_refund_object' => array( 'on_rest_refund_deleted', 3 ),
				),
				$GLOBALS['__credit_refund_hooks']
			);
		}
	}
}
