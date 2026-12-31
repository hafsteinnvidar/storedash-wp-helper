<?php
/**
 * WooCommerce doubles for Backorder_Line_MarkerTest (own PHP process per test).
 *
 * @package StoreDash\Tests
 */

if ( ! function_exists( 'add_action' ) ) {
	function add_action( $hook, $callback, $priority = 10, $args = 1 ) {
		$GLOBALS['sd_test_hooks'][ $hook ] = $args;
	}
}
if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
		$GLOBALS['sd_test_hooks'][ $hook ] = $args;
	}
}
class Backorder_Test_Product extends WC_Product { // phpcs:ignore
	public $stock;
	public $backorders;
	public $stock_id;
	public $manage = true;
	public $status = 'instock';
	public $throw  = false;

	public function __construct( $id, $stock, $backorders, $parent_id = 0, $stock_id = null ) {
		parent::__construct( $id );
		$this->stock      = $stock;
		$this->backorders = $backorders;
		$this->parent_id  = $parent_id;
		$this->stock_id   = $stock_id ?? $id;
	}
	public function managing_stock() {
		if ( $this->throw ) {
			throw new RuntimeException( 'boom' );
		}
		return $this->manage;
	}
	public function backorders_allowed() {
		return 'no' !== $this->backorders;
	}
	public function is_on_backorder( $quantity = 0 ) {
		return 'onbackorder' === $this->status;
	}
	public function get_stock_quantity() {
		return $this->stock;
	}
	public function get_stock_managed_by_id() {
		return $this->stock_id;
	}
}

class Backorder_Test_Line { // phpcs:ignore
	public $meta = array();
	private $product;
	private $quantity;

	public function __construct( $product, $quantity ) {
		$this->product  = $product;
		$this->quantity = $quantity;
	}
	public function add_meta_data( $key, $value, $unique = false ) {
		$this->meta[ $key ] = $value;
	}
	public function get_product() {
		return $this->product;
	}
	public function get_product_id() {
		return $this->product->get_parent_id() ? $this->product->get_parent_id() : $this->product->get_id();
	}
	public function get_quantity() {
		return $this->quantity;
	}
}

class Backorder_Test_Order { // phpcs:ignore
	public $type  = 'shop_order';
	public $lines = array();

	public function get_type() {
		return $this->type;
	}
	public function get_items() {
		return $this->lines;
	}
}
