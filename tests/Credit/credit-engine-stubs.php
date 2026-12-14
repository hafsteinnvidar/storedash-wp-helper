<?php
/**
 * Shared doubles for the Credit engine hook-level suites (Earn_Handler,
 * Refund_Handler cancel flow). Not a test file: loaded via require_once.
 *
 * Every stub is guarded so a richer definition loaded earlier wins, and the
 * ones that need per-test behaviour dispatch through globals.
 *
 * @package StoreDash\Tests\Credit
 */

foreach ( array( 'Money', 'Settings', 'Ledger', 'Credit_Webhook', 'Engine/Customer_Resolver', 'Engine/Spend_Handler', 'Engine/Rule_Matcher', 'Engine/Earn_Calculator', 'Engine/Earn_Handler', 'Engine/Refund_Handler' ) as $credit_stub_file ) {
	require_once __DIR__ . '/../../inc/Credit/' . $credit_stub_file . '.php';
}
require_once __DIR__ . '/LedgerTest.php'; // Memory_Ledger.

if ( ! function_exists( 'wc_get_is_paid_statuses' ) ) {
	function wc_get_is_paid_statuses() {
		return array( 'processing', 'completed' );
	}
}

if ( ! function_exists( 'wc_get_orders' ) ) {
	/**
	 * Records the args and delegates to `$GLOBALS['__credit_test_orders_query']`.
	 */
	function wc_get_orders( $args ) {
		$GLOBALS['__credit_test_orders_args'] = $args;
		$query                                = $GLOBALS['__credit_test_orders_query'] ?? null;
		return $query ? call_user_func( $query, $args ) : array();
	}
}

if ( ! function_exists( 'get_user_by' ) ) {
	// Same seam as tests/Auth/Auth_Reentrancy_Test.php, so whichever loads first works.
	function get_user_by( $field, $value ) {
		if ( isset( $GLOBALS['sd_test_user_lookup'] ) ) {
			return call_user_func( $GLOBALS['sd_test_user_lookup'], $field, $value );
		}
		return false;
	}
}

if ( ! function_exists( 'wc_format_decimal' ) ) {
	function wc_format_decimal( $value, $dp = false ) {
		return false === $dp ? (string) $value : number_format( (float) $value, (int) $dp, '.', '' );
	}
}

if ( ! function_exists( 'wp_date' ) ) {
	// Real UTC timestamp → store timezone, offset from `__credit_test_tz_offset` (seconds).
	function wp_date( $format, $timestamp = null, $timezone = null ) {
		return gmdate( $format, (int) $timestamp + (int) ( $GLOBALS['__credit_test_tz_offset'] ?? 0 ) );
	}
}

if ( ! function_exists( 'get_ancestors' ) ) {
	// Ancestor term ids from `$GLOBALS['__credit_test_ancestors'][ taxonomy ][ term_id ]`.
	function get_ancestors( $object_id = 0, $object_type = '', $resource_type = '' ) {
		return $GLOBALS['__credit_test_ancestors'][ $object_type ][ (int) $object_id ] ?? array();
	}
}

if ( ! class_exists( 'WC_Order_Item_Product' ) ) {
	class WC_Order_Item_Product { // phpcs:ignore
	}
}

/**
 * Line item double (subclass, so any earlier WC_Order_Item_Product stub works).
 */
class Credit_Test_Line extends WC_Order_Item_Product {
	public $line_total;
	public $line_tax;
	public $line_product;

	public function __construct( $total, $tax = 0.0, $product = null ) {
		$this->line_total   = (float) $total;
		$this->line_tax     = (float) $tax;
		$this->line_product = $product;
	}
	public function get_total() {
		return $this->line_total;
	}
	public function get_total_tax() {
		return $this->line_tax;
	}
	public function get_product() {
		return $this->line_product ? $this->line_product : false;
	}
}

/**
 * Order double: line items, created date, refunds, meta delete.
 */
class Credit_Test_Order extends WC_Order {
	public $lines          = array();
	public $refunded       = 0.0;
	public $refund_list    = array();
	public $date_created   = null;
	public $shipping_total = 0.0;
	public $shipping_tax   = 0.0;

	public function __construct() {
		$this->date_created = new DateTime( '2026-11-01 00:00:00', new DateTimeZone( 'UTC' ) );
	}
	public function get_items( $type = 'line_item' ) {
		return 'line_item' === $type ? $this->lines : array();
	}
	public function get_date_created() {
		return $this->date_created;
	}
	public function get_total_refunded() {
		return $this->refunded;
	}
	public function get_shipping_total() {
		return $this->shipping_total;
	}
	public function get_shipping_tax() {
		return $this->shipping_tax;
	}
	public function get_refunds() {
		return $this->refund_list;
	}
	public function delete_meta_data( $key ) {
		unset( $this->meta[ $key ] );
	}
}

/**
 * Rules repository double.
 */
class Credit_Test_Rules {
	public $rules = array();

	public function __construct( array $rules ) {
		$this->rules = $rules;
	}
	public function get_enabled() {
		return $this->rules;
	}
}

/**
 * Eligibility double: nothing excluded, nothing on sale, no gift cards, no
 * terms — unless a test fills the lists below (product ids).
 */
class Credit_Test_Eligibility {
	/** @var int[] Product ids that are gift cards (never earn). */
	public $gift_card_ids = array();
	/** @var int[] Product ids on sale. */
	public $sale_ids = array();
	/** @var array Term ids: [ product id ][ taxonomy ] => int[]. */
	public $terms = array();

	public function product_excluded( $product, $settings ) {
		return false;
	}
	public function is_gift_card( $product ) {
		return $product && in_array( (int) $product->get_id(), $this->gift_card_ids, true );
	}
	public function excluded_from_earn( $product, $settings ) {
		return $this->is_gift_card( $product ) || $this->product_excluded( $product, $settings );
	}
	public function is_on_sale( $product ) {
		return $product && in_array( (int) $product->get_id(), $this->sale_ids, true );
	}
	public function get_product_terms( $pid, $taxonomy ) {
		return $this->terms[ (int) $pid ][ $taxonomy ] ?? array();
	}
}
