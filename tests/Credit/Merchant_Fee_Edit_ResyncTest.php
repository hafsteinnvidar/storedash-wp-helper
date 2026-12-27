<?php
/**
 * A merchant deletes or lowers the Rewards credit line on an order (store-credit
 * ultra audit 2026-12-24 MF-3): the credit no longer on the order goes back to
 * the customer, exactly once, from wp-admin and over WC REST.
 *
 * Listeners are run from Spend_Handler::hooks() with WooCommerce's own argument
 * lists, cut to the accepted count, so a wrong position fails here.
 *
 * @package StoreDash\Tests\Credit
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Credit\Engine\Refund_Handler;
use StoreDash\Credit\Engine\Spend_Handler;
use StoreDash\Credit\Settings;

require_once __DIR__ . '/../GiftCard/Credit_Fee_Shrink_ResyncTest.php'; // Credit_Shrink_Test_Pass + ledger / order doubles.

/**
 * @covers \StoreDash\Credit\Engine\Spend_Handler
 */
class Merchant_Fee_Edit_ResyncTest extends TestCase {

	const KEY = 'a@b.is';

	/** @var Spend_Test_Failing_Ledger */
	private $ledger;
	/** @var Spend_Handler */
	private $handler;

	protected function setUp(): void {
		$GLOBALS['__test_price_decimals'] = 0;
		$GLOBALS['sd_test_user_lookup']   = static function ( $field, $user_id ) {
			return (object) array(
				'ID'         => (int) $user_id,
				'user_email' => self::KEY,
			);
		};
		$GLOBALS['__seo_options'][ Settings::OPTION ] = array( 'enabled' => true );

		$this->ledger  = new Spend_Test_Failing_Ledger();
		$this->handler = new Spend_Handler( $this->ledger, new stdClass() );
	}

	protected function tearDown(): void {
		$GLOBALS['__test_price_decimals'] = 2;
		$GLOBALS['__test_wc_order']       = null;
		unset( $GLOBALS['sd_test_user_lookup'], $GLOBALS['__seo_options'][ Settings::OPTION ] );
	}

	/** 10.000 kr order that holds 4.000 of the customer's 9.000 credit. */
	private function order( string $status = 'on-hold' ): Spend_Test_Order {
		$this->ledger->add_credit( array( 'customer_key' => self::KEY, 'user_id' => 5, 'amount' => 9000, 'idem_key' => 'earn:1', 'order_id' => 100 ) );
		$order                    = new Spend_Test_Order();
		$order->id                = 501;
		$order->customer_id       = 5;
		$order->status            = 'pending';
		$order->lines             = array( 1 => new GC_Test_Item( 10000 ) );
		$order->fees              = array( 20 => new GC_Test_Item( -4000, 1, array( Spend_Handler::FEE_ITEM_META => '1' ) ) );
		$order->handler           = $this->handler;
		$order->pass              = new Credit_Shrink_Test_Pass();
		$order->pass->listeners[] = array( $this->handler, 'on_fees_adjusted' );
		$this->handler->on_classic_order_processed( 501, array(), $order );
		$order->status = $status;
		$this->assertSame( 5000.0, $this->ledger->balance( self::KEY ), 'control: 4.000 held' );
		$GLOBALS['__test_wc_order'] = $order;
		return $order;
	}

	/** do_action(): every listener the handler registers on a hook. */
	private function fire( string $hook_name, array $args ): void {
		foreach ( $this->handler->hooks() as $hook ) {
			if ( $hook_name === $hook[1] ) {
				call_user_func_array( $hook[2], array_slice( $args, 0, $hook[4] ) );
			}
		}
	}

	private function fire_removed( $order ): void {
		$this->fire( 'woocommerce_ajax_order_items_removed', array( 20, false, false, $order ) );
	}
	private function fire_saved(): void {
		$this->fire( 'woocommerce_saved_order_items', array( 501, array( 'order_item_id' => array( 20 ) ) ) );
	}
	private function fire_rest( $order, array $request = array( 'fee_lines' => array( array( 'id' => 20 ) ) ), bool $creating = false ): void {
		$this->fire( 'woocommerce_rest_insert_shop_order_object', array( $order, $request, $creating ) );
	}

	/** Every way WooCommerce tells us about an edit. */
	public static function paths(): array {
		return array(
			'wp-admin item removed' => array( 'fire_removed' ),
			'wp-admin items saved'  => array( 'fire_saved' ),
			'WC REST'               => array( 'fire_rest' ),
		);
	}

	private function fire_path( string $path, $order ): void {
		if ( 'fire_saved' === $path ) {
			$this->fire_saved();
			return;
		}
		$this->$path( $order );
	}

	/** Net credit the order still holds, from the ledger rows alone. */
	private function held(): float {
		return 9000.0 - $this->ledger->balance( self::KEY );
	}

	/** @dataProvider paths */
	public function test_deleted_line_gives_all_the_credit_back( string $path ): void {
		$order = $this->order();
		unset( $order->fees[20] );
		$order->calculate_totals();
		$this->fire_path( $path, $order );

		$this->assertSame( 10000.0, $order->get_total() );
		$this->assertSame( 0.0, $this->held() );
		$this->assertSame( '1', $order->meta[ Spend_Handler::META_RELEASED ] );
		// Present and 0 (storedash-sync puts a missing key back); the earn basis reads it.
		$this->assertSame( '0', $order->meta[ Spend_Handler::META_APPLIED ] );
		$this->assertNull( $this->ledger->find_by_idem( 'spend:501:2' ) );
	}

	/** @dataProvider paths */
	public function test_lowered_line_holds_only_the_new_amount( string $path ): void {
		$order = $this->order();
		$order->fees[20]->set_total( -1000 );
		$order->calculate_totals();
		$this->fire_path( $path, $order );

		$this->assertSame( 9000.0, $order->get_total() );
		$this->assertSame( 1000.0, $this->held() );
		$this->assertSame( -1000.0, (float) $this->ledger->find_by_idem( 'spend:501:2' )->amount );
		$this->assertSame( 1000.0, (float) $order->meta[ Spend_Handler::META_APPLIED ] );
		$this->assertSame( '0', $order->meta[ Spend_Handler::META_RELEASED ] );

		$order->update_status( 'cancelled' );
		$this->assertSame( 0.0, $this->held(), 'cancel returns only the new spend' );
		$this->assertSame( 9000.0, $this->ledger->balance( self::KEY ) );
	}

	public function test_one_edit_seen_by_every_path_moves_the_credit_once(): void {
		foreach ( array( null, -1000.0 ) as $new_total ) {
			$this->setUp();
			$order = $this->order();
			if ( null === $new_total ) {
				unset( $order->fees[20] );
			} else {
				$order->fees[20]->set_total( $new_total );
			}
			$order->calculate_totals();
			$this->fire_saved();
			$rows = count( $this->ledger->rows );

			$order->calculate_totals(); // Recalculate.
			$this->fire_saved();
			$this->fire_removed( $order );
			$this->fire_rest( $order );

			$this->assertCount( $rows, $this->ledger->rows );
			$this->assertSame( null === $new_total ? 0.0 : 1000.0, $this->held() );
		}
	}

	public function test_automatic_shrink_followed_by_the_edit_hooks_moves_the_credit_once(): void {
		$order           = $this->order();
		$order->lines[1] = new GC_Test_Item( 3000 ); // Goods lowered below the credit.
		$order->calculate_totals();
		$this->assertSame( 3000.0, $this->held() );
		$rows = count( $this->ledger->rows );

		$this->fire_saved();
		$this->fire_removed( $order );
		$this->fire_rest( $order );

		$this->assertCount( $rows, $this->ledger->rows );
	}

	/** @dataProvider paths */
	public function test_raised_or_unchanged_line_writes_nothing( string $path ): void {
		$order = $this->order();
		$rows  = count( $this->ledger->rows );
		$this->fire_path( $path, $order );
		$order->fees[20]->set_total( -6000 );
		$order->calculate_totals();
		$this->fire_path( $path, $order );

		$this->assertCount( $rows, $this->ledger->rows, 'never takes more of the customer\'s credit' );
		$this->assertSame( 4000.0, $this->held() );
	}

	public function test_rest_create_and_rest_updates_without_fee_lines_are_ignored(): void {
		$order = $this->order();
		$rows  = count( $this->ledger->rows );
		$order->fees[20]->set_total( -1000 );

		$this->fire_rest( $order, array( 'status' => 'completed' ) );
		$this->fire_rest( $order, array( 'fee_lines' => array( array( 'id' => 20 ) ) ), true );

		$this->assertCount( $rows, $this->ledger->rows );
	}

	/** @dataProvider paths */
	public function test_order_with_refund_credit_or_returned_items_is_left_alone( string $path ): void {
		foreach ( array( 'refund credit', 'returned items' ) as $case ) {
			$this->setUp();
			$order = $this->order( 'processing' );
			if ( 'refund credit' === $case ) {
				$this->ledger->add_credit( array( 'customer_key' => self::KEY, 'user_id' => 5, 'order_id' => 501, 'amount' => 2000, 'idem_key' => 'refund_credit:900', 'type' => 'reverse' ) );
			} else {
				$this->handler->release_share( $order, 2000.0, 'release_refund:900' );
			}
			$this->assertSame( 7000.0, $this->ledger->balance( self::KEY ), $case );
			$rows = count( $this->ledger->rows );

			unset( $order->fees[20] );
			$order->calculate_totals();
			$this->fire_path( $path, $order );

			$this->assertCount( $rows, $this->ledger->rows, $case );
			$this->assertSame( '4000', $order->meta[ Spend_Handler::META_APPLIED ], $case );
		}
	}

	/** @dataProvider paths */
	public function test_paid_order_follows_the_line_once_and_a_later_refund_gives_nothing_more( string $path ): void {
		$order = $this->order( 'processing' );
		unset( $order->fees[20] );
		$order->calculate_totals();
		$this->fire_path( $path, $order );
		$this->fire_path( $path, $order );
		$this->assertSame( 0.0, $this->held() );
		$rows = count( $this->ledger->rows );

		$refund_as_credit = new ReflectionMethod( Refund_Handler::class, 'refund_as_credit' );
		if ( PHP_VERSION_ID < 80100 ) {
			$refund_as_credit->setAccessible( true );
		}
		$refund_as_credit->invoke( new Refund_Handler( $this->ledger ), $order, new WC_Order_Refund( 900, 10000.0 ), 1.0, 0 );
		$order->update_status( 'refunded' );
		$order->update_status( 'cancelled' );

		$this->assertCount( $rows, $this->ledger->rows );
		$this->assertSame( 0.0, $this->held() );
	}

	/** @dataProvider paths */
	public function test_cancelled_order_is_not_released_twice_and_a_reopen_spends_nothing( string $path ): void {
		$order = $this->order();
		$order->update_status( 'cancelled' );
		$rows = count( $this->ledger->rows );

		unset( $order->fees[20] );
		$order->calculate_totals();
		$this->fire_path( $path, $order );
		$order->update_status( 'pending' );

		$this->assertCount( $rows, $this->ledger->rows );
		$this->assertSame( 0.0, $this->held() );
	}

	public function test_cancel_and_reopen_after_a_deleted_line_move_nothing_more(): void {
		$order = $this->order();
		unset( $order->fees[20] );
		$order->calculate_totals();
		$this->fire_removed( $order );
		$rows = count( $this->ledger->rows );

		$order->update_status( 'cancelled' );
		$order->update_status( 'processing' );

		$this->assertCount( $rows, $this->ledger->rows );
		$this->assertSame( 0.0, $this->held() );
	}

	/** @dataProvider paths */
	public function test_orders_without_held_credit_write_nothing( string $path ): void {
		$order       = new Spend_Test_Order(); // Paid with a gift card only.
		$order->id   = 501;
		$order->fees = array( 21 => new GC_Test_Item( -3000, 1, array( '_storedash_gift_card_id' => '7' ) ) );
		$GLOBALS['__test_wc_order'] = $order;
		$this->fire_path( $path, $order );
		$this->assertSame( array(), $order->meta );
		$this->assertSame( 0, $order->saves );

		$GLOBALS['__test_wc_order'] = false; // Order gone.
		$this->fire_path( $path, false );
		$this->assertCount( 0, $this->ledger->rows );
	}

	public function test_failed_release_leaves_the_order_as_it_was_so_a_later_edit_retries(): void {
		$order  = $this->order();
		$broken = new class( $this->ledger ) extends Memory_Ledger {
			private $inner;
			public function __construct( $inner ) {
				$this->inner = $inner;
			}
			public function find_by_idem( string $idem_key ) {
				return $this->inner->find_by_idem( $idem_key );
			}
			public function refunded_as_credit_total( int $order_id ): float {
				return 0.0;
			}
			public function release_order( int $order_id, string $idem_key, array $args = array(), ?float $cap = null, bool $partial = false ) {
				return new WP_Error( 'storedash_credit_db', 'Deadlock' );
			}
		};
		unset( $order->fees[20] );
		$order->calculate_totals();

		$working       = $this->handler;
		$this->handler = new Spend_Handler( $broken, new stdClass() );
		$this->fire_removed( $order );
		$this->assertSame( '4000', $order->meta[ Spend_Handler::META_APPLIED ] );
		$this->assertSame( '0', $order->meta[ Spend_Handler::META_RELEASED ] );

		$this->handler = $working;
		$this->fire_saved();
		$this->assertSame( 0.0, $this->held() );
	}
}
