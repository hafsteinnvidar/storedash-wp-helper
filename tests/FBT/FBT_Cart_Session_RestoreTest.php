<?php
/**
 * FBT_Cart::restore_session_data() — `woocommerce_get_cart_item_from_session`.
 *
 * WooCommerce stores every cart-item key in the session and hands this filter
 * the restored line with all of them already merged in, so on its own the
 * callback changes nothing. It is a safety net only: FBT keys another
 * plugin's earlier filter dropped are copied back from the raw session values.
 *
 * @package StoreDash\Tests\FBT
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Services\FBT\FBT_Cart;

require_once __DIR__ . '/fbt-stubs.php';

class FBT_Cart_Session_RestoreTest extends TestCase {

	/** @var FBT_Cart */
	private $handler;

	protected function setUp(): void {
		$this->handler = ( new ReflectionClass( FBT_Cart::class ) )->newInstanceWithoutConstructor();
	}

	/**
	 * A companion line as WooCommerce stores it in the session.
	 *
	 * @return array
	 */
	private function stored_companion(): array {
		return array(
			'key'                      => 'comp_a',
			'product_id'               => 900,
			'variation_id'             => 0,
			'variation'                => array(),
			'quantity'                 => 2,
			'data_hash'                => 'abc',
			'storedash_fbt_parent_id'  => 600,
			'storedash_fbt_parent_key' => 'main_key',
			'storedash_fbt_price_item' => '90',
		);
	}

	public function test_line_as_woocommerce_restores_it_comes_back_unchanged(): void {
		$values = $this->stored_companion();
		// WC_Cart_Session: array_merge( $values, array( 'data' => $product ) ).
		$restored = array_merge( $values, array( 'data' => new FBT_Test_Product( 900 ) ) );

		$this->assertSame( $restored, $this->handler->restore_session_data( $restored, $values ) );
	}

	public function test_main_line_keeps_its_companion_keys(): void {
		$values   = array(
			'key'                => 'main_key',
			'product_id'         => 600,
			'quantity'           => 1,
			'storedash_fbt_keys' => array( 'comp_a', 'comp_b' ),
		);
		$restored = array_merge( $values, array( 'data' => new FBT_Test_Product( 600 ) ) );

		$this->assertSame( $restored, $this->handler->restore_session_data( $restored, $values ) );
	}

	public function test_line_without_fbt_meta_comes_back_unchanged(): void {
		$values   = array(
			'key'        => 'plain',
			'product_id' => 950,
			'quantity'   => 1,
		);
		$restored = array_merge( $values, array( 'data' => new FBT_Test_Product( 950 ) ) );

		$out = $this->handler->restore_session_data( $restored, $values );

		$this->assertSame( $restored, $out );
		$this->assertArrayNotHasKey( 'storedash_fbt_price_item', $out );
	}

	public function test_fbt_keys_dropped_by_an_earlier_filter_are_copied_back_from_the_session(): void {
		$values = $this->stored_companion();
		$line   = array(
			'key'        => 'comp_a',
			'product_id' => 900,
			'quantity'   => 2,
			'data'       => new FBT_Test_Product( 900 ),
		);

		$out = $this->handler->restore_session_data( $line, $values );

		$this->assertSame( 600, $out['storedash_fbt_parent_id'] );
		$this->assertSame( 'main_key', $out['storedash_fbt_parent_key'] );
		$this->assertSame( '90', $out['storedash_fbt_price_item'] );
		// Only the FBT keys are copied; nothing else from the raw values.
		$this->assertArrayNotHasKey( 'data_hash', $out );
		$this->assertSame( $line['data'], $out['data'] );
	}

	public function test_nothing_is_invented_for_a_line_whose_session_has_no_fbt_meta(): void {
		$line = array(
			'key'                      => 'comp_a',
			'product_id'               => 900,
			'storedash_fbt_price_item' => '90',
		);

		// The session wins only for keys it actually holds.
		$this->assertSame( $line, $this->handler->restore_session_data( $line, array( 'product_id' => 900 ) ) );
	}
}
