<?php
/**
 * Order lines get the quantity that was on backorder at checkout.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

/**
 * @covers StoreDash_Backorder_Line_Marker
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class Backorder_Line_MarkerTest extends TestCase {

	protected function setUp(): void {
		require_once __DIR__ . '/fixtures/backorder-line-marker-doubles.php';
		$GLOBALS['sd_test_hooks'] = array();
		StoreDash_Helpers::$logs  = array();
		require_once __DIR__ . '/../../inc/services/class-backorder-line-marker.php';
	}

	/**
	 * Run the hook for one cart line, then add the line like WooCommerce does.
	 */
	private function add_line( $product, $quantity, $order ) {
		$item = new Backorder_Test_Line( $product, $quantity );
		StoreDash_Backorder_Line_Marker::instance()->mark_line(
			$item,
			'key',
			array(
				'data'     => $product,
				'quantity' => $quantity,
			),
			$order
		);
		$order->lines[] = $item;
		return $item->meta[ StoreDash_Backorder_Line_Marker::META_KEY ] ?? null;
	}

	public function test_registers_the_checkout_hook_with_all_four_arguments(): void {
		StoreDash_Backorder_Line_Marker::instance();
		$this->assertSame( 4, $GLOBALS['sd_test_hooks']['woocommerce_checkout_create_order_line_item'] );
		$this->assertArrayHasKey( 'woocommerce_hidden_order_itemmeta', $GLOBALS['sd_test_hooks'] );
	}

	/**
	 * @dataProvider managed_stock
	 */
	public function test_managed_stock( $backorders, $stock, $quantity, $expected ): void {
		$product = new Backorder_Test_Product( 10, $stock, $backorders );
		$this->assertSame( $expected, $this->add_line( $product, $quantity, new Backorder_Test_Order() ) );
	}

	public static function managed_stock(): array {
		return array(
			'allow, none left'           => array( 'yes', 0, 2, 2.0 ),
			'allow + notify, none left'  => array( 'notify', 0, 2, 2.0 ),
			'allow, some left'           => array( 'yes', 2, 5, 3.0 ),
			'stock already below zero'   => array( 'yes', -4, 2, 2.0 ),
			'enough in stock'            => array( 'yes', 5, 5, null ),
			'backorders off'             => array( 'no', 0, 1, null ),
			'no stock number stored yet' => array( 'yes', null, 1, 1.0 ),
		);
	}

	public function test_unmanaged_product_with_status_on_backorder_is_fully_backordered(): void {
		$product         = new Backorder_Test_Product( 10, null, 'no' );
		$product->manage = false;
		$this->assertNull( $this->add_line( $product, 3, new Backorder_Test_Order() ) );
		$product->status = 'onbackorder';
		$this->assertSame( 3.0, $this->add_line( $product, 3, new Backorder_Test_Order() ) );
	}

	public function test_two_lines_of_one_product_share_the_stock(): void {
		$order   = new Backorder_Test_Order();
		$product = new Backorder_Test_Product( 10, 3, 'yes' );
		$this->assertNull( $this->add_line( $product, 2, $order ) );
		$this->assertSame( 1.0, $this->add_line( $product, 2, $order ) );
	}

	public function test_variations_share_stock_only_when_it_is_set_on_the_parent(): void {
		$order = new Backorder_Test_Order();
		$a     = new Backorder_Test_Product( 11, 2, 'yes', 10, 10 );
		$b     = new Backorder_Test_Product( 12, 2, 'yes', 10, 10 );
		$this->assertNull( $this->add_line( $a, 2, $order ) );
		$this->assertSame( 1.0, $this->add_line( $b, 1, $order ) );

		$own = new Backorder_Test_Product( 13, 2, 'yes', 10, 13 );
		$this->assertNull( $this->add_line( $own, 2, $order ) );
	}

	public function test_subscriptions_are_not_marked(): void {
		$order       = new Backorder_Test_Order();
		$order->type = 'shop_subscription';
		$this->assertNull( $this->add_line( new Backorder_Test_Product( 10, 0, 'yes' ), 1, $order ) );
	}

	public function test_a_failure_never_reaches_the_checkout(): void {
		$product        = new Backorder_Test_Product( 10, 0, 'yes' );
		$product->throw = true;
		$this->assertNull( $this->add_line( $product, 1, new Backorder_Test_Order() ) );
		$this->assertCount( 1, StoreDash_Helpers::$logs );
	}

	public function test_missing_hook_arguments_do_not_stop_the_checkout(): void {
		$item = new Backorder_Test_Line( new Backorder_Test_Product( 10, 0, 'yes' ), 1 );
		StoreDash_Backorder_Line_Marker::instance()->mark_line( $item );
		$this->assertSame( array(), $item->meta );
		$this->assertCount( 0, StoreDash_Helpers::$logs );
	}

	public function test_the_mark_is_hidden_in_the_order_screen(): void {
		$keys = StoreDash_Backorder_Line_Marker::instance()->hide_in_admin( array( '_qty' ) );
		$this->assertSame( array( '_qty', '_storedash_backordered' ), $keys );
	}
}
