<?php
/**
 * Issuer must not mint for an order that reached 'processing' without being
 * paid. WooCommerce's Cash on Delivery gateway sets 'processing' with no
 * payment_complete(), so date_paid stays empty until the order is completed.
 *
 * @package StoreDash\Tests\GiftCard
 */

use PHPUnit\Framework\TestCase;
use StoreDash\GiftCard\Card_Ledger;
use StoreDash\GiftCard\Engine\Issuer;
use StoreDash\GiftCard\Product\Gift_Card_Product;
use StoreDash\GiftCard\Settings;

require_once __DIR__ . '/gift-card-stubs.php';

if ( ! class_exists( 'WC_Order_Item_Product' ) ) {
	class WC_Order_Item_Product { // phpcs:ignore
	}
}

/**
 * Gift card purchase line double (1 × 10000).
 */
class GC_Issuer_Test_Line extends WC_Order_Item_Product {
	public $meta = array();

	public function get_id() {
		return 501;
	}
	public function get_product_id() {
		return 990077;
	}
	public function get_variation_id() {
		return 0;
	}
	public function get_quantity() {
		return 1;
	}
	public function get_subtotal() {
		return 10000.0;
	}
	public function get_meta( $key, $single = true ) {
		return $this->meta[ $key ] ?? '';
	}
	public function update_meta_data( $key, $value ) {
		$this->meta[ $key ] = $value;
	}
	public function save() {
	}
}

/**
 * Order double with a paid date.
 */
class GC_Issuer_Test_Order extends WC_Order {
	public $lines     = array();
	public $date_paid = null;

	public function get_items( $type = 'line_item' ) {
		return 'line_item' === $type ? $this->lines : array();
	}
	public function get_qty_refunded_for_item( $item_id ) {
		return 0;
	}
	public function get_date_paid() {
		return $this->date_paid;
	}
}

/**
 * Ledger double: records the issue keys, never persists.
 */
class GC_Issuer_Test_Ledger extends Card_Ledger {
	public $calls = array();

	public function __construct() {
	}
	public function issue( array $card, string $idem_key, string $code = '' ) {
		$this->calls[] = $idem_key;
		return new WP_Error( 'test_stop', 'recorded, not persisted' );
	}
}

/**
 * @covers \StoreDash\GiftCard\Engine\Issuer
 */
class Issuer_Unpaid_ProcessingTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['__test_post_meta'][990077] = array( Gift_Card_Product::META => 'yes' );
		$this->set_issue_on( 'processing' );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['__test_post_meta'][990077] );
		update_option( Settings::OPTION, array() );
	}

	private function set_issue_on( string $status ): void {
		update_option(
			Settings::OPTION,
			array(
				'enabled'         => true,
				'issue_on_status' => $status,
			)
		);
	}

	private function order( string $status, $date_paid ): GC_Issuer_Test_Order {
		$order            = new GC_Issuer_Test_Order();
		$order->id        = 9001;
		$order->status    = $status;
		$order->date_paid = $date_paid;
		$order->lines     = array( 501 => new GC_Issuer_Test_Line() );
		return $order;
	}

	private function issue_keys( GC_Issuer_Test_Order $order ): array {
		$ledger = new GC_Issuer_Test_Ledger();
		( new Issuer( $ledger ) )->maybe_issue( $order );
		return $ledger->calls;
	}

	public function test_paid_processing_order_mints(): void {
		$this->assertSame( array( 'issue:501:1' ), $this->issue_keys( $this->order( 'processing', new DateTime( '2026-12-07' ) ) ) );
	}

	public function test_unpaid_processing_order_does_not_mint(): void {
		// Cash on Delivery: "Payment to be made upon delivery", date_paid empty.
		$this->assertSame(
			array(),
			$this->issue_keys( $this->order( 'processing', null ) ),
			'Unpaid order (processing, date_paid empty) minted a gift card'
		);
	}

	public function test_completed_order_mints_even_without_a_paid_date(): void {
		// The unpaid 'processing' order above gets its cards here, once completed.
		$this->assertSame( array( 'issue:501:1' ), $this->issue_keys( $this->order( 'completed', null ) ) );
		$this->assertSame( array( 'issue:501:1' ), $this->issue_keys( $this->order( 'completed', new DateTime( '2026-12-07' ) ) ) );
	}

	public function test_issue_on_completed_setting_is_unchanged(): void {
		$this->set_issue_on( 'completed' );
		$this->assertSame( array(), $this->issue_keys( $this->order( 'processing', new DateTime( '2026-12-07' ) ) ) );
		$this->assertSame( array( 'issue:501:1' ), $this->issue_keys( $this->order( 'completed', null ) ) );
	}
}
