<?php
/**
 * CI-13 (store-credit ultra audit 2026-12-24): credit earned on order 1 and
 * spent on order 2 (part cash) must be gone once BOTH orders are refunded, in
 * either sequence, also when order 2's credit comes back as refund credit.
 *
 * Real Refund_Handler / Spend_Handler / Ledger logic on the in-memory ledger.
 *
 * @package StoreDash\Tests\Credit
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Credit\Engine\Earn_Handler;
use StoreDash\Credit\Engine\Refund_Handler;
use StoreDash\Credit\Engine\Spend_Handler;
use StoreDash\Credit\Ledger;
use StoreDash\Credit\Settings;

require_once __DIR__ . '/Spend_HandlerTest.php'; // Memory_Ledger, Spend_Test_Order, GC doubles, stubs.
require_once __DIR__ . '/../../inc/Credit/Engine/Earn_Handler.php';

/** Order double that can also drop meta (a fully reversed earn clears its keys). */
class Clawback_Test_Order extends Spend_Test_Order {
	public function delete_meta_data( $key ) {
		unset( $this->meta[ $key ] );
	}
}

/**
 * @covers \StoreDash\Credit\Ledger::refund_spend_as_credit
 * @covers \StoreDash\Credit\Ledger::reverse_earn
 * @covers \StoreDash\Credit\Engine\Refund_Handler
 */
class Refund_Credit_ClawbackTest extends TestCase {

	const KEY = 'shopper@example.com';

	/** @var Memory_Ledger */
	private $ledger;
	/** @var Spend_Handler */
	private $spend;
	/** @var Refund_Handler */
	private $refunds;

	protected function setUp(): void {
		$GLOBALS['__test_price_decimals'] = 0;
		$GLOBALS['sd_test_user_lookup']   = static function ( $field, $user_id ) {
			$user             = new stdClass();
			$user->ID         = (int) $user_id;
			$user->user_email = self::KEY;
			return $user;
		};
		$GLOBALS['__seo_options'][ Settings::OPTION ] = array( 'enabled' => true );

		$this->ledger  = new Memory_Ledger();
		$this->spend   = new Spend_Handler( $this->ledger, new stdClass() );
		$this->refunds = new Refund_Handler( $this->ledger, $this->spend );
	}

	protected function tearDown(): void {
		$GLOBALS['__test_price_decimals'] = 2;
		unset( $GLOBALS['sd_test_user_lookup'], $GLOBALS['__seo_options'][ Settings::OPTION ] );
	}

	private function order( int $id, float $total ): Clawback_Test_Order {
		$order              = new Clawback_Test_Order();
		$order->id          = $id;
		$order->customer_id = 5;
		$order->status      = 'processing';
		$order->total       = $total;
		$order->handler     = $this->spend;
		return $order;
	}

	/** Order of 10,000 that earned credit. */
	private function earning_order( int $id = 1, float $earned = 1000.0 ): Clawback_Test_Order {
		$order = $this->order( $id, 10000.0 );
		$row   = $this->ledger->add_credit(
			array(
				'customer_key' => self::KEY,
				'user_id'      => 5,
				'order_id'     => $id,
				'idem_key'     => 'earn:' . $id,
				'amount'       => $earned,
			)
		)['row'];
		$order->update_meta_data( Earn_Handler::META_EARNED, (string) $earned );
		$order->update_meta_data( Earn_Handler::META_EARNED_ID, (int) $row->id );
		return $order;
	}

	/** Order paid with credit plus 4,000 cash. */
	private function spending_order( int $id = 2, float $credit = 1000.0 ): Clawback_Test_Order {
		$order       = $this->order( $id, 4000.0 );
		$order->fees = array( 99 => new GC_Test_Item( -$credit, 1, array( Spend_Handler::FEE_ITEM_META => '1' ) ) );
		$this->spend->on_classic_order_processed( $id, array(), $order );
		return $order;
	}

	private function refund( Clawback_Test_Order $order, int $refund_id, float $share ): WC_Order_Refund {
		$refund = new WC_Order_Refund( $refund_id, $order->total * $share );
		array_unshift( $order->refunds, $refund );
		$this->refunds->on_refund( $order, $refund );
		return $refund;
	}

	private function balance(): float {
		return $this->ledger->balance_for_user( 5 );
	}

	private function meta( string $idem ): array {
		return (array) json_decode( (string) $this->ledger->find_by_idem( $idem )->meta, true );
	}

	public function test_earning_order_refunded_first_then_the_spending_order(): void {
		$one = $this->earning_order();
		$two = $this->spending_order();

		$this->refund( $one, 901, 1.0 );
		$refund = $this->refund( $two, 902, 1.0 );

		$this->assertSame( 0.0, $this->balance() );
		$row = $this->ledger->find_by_idem( 'refund_credit:902' );
		$this->assertSame( 0.0, (float) $row->amount );
		$this->assertSame( 0.0, $row->remaining, 'credit-holding row, not NULL' );
		$this->assertEquals( 1000.0, $this->meta( 'refund_credit:902' )['gross'] );
		$this->assertEquals( 0.0, $this->meta( 'earn:1' )['clawback_owed'] );
		$this->assertSame( 1000.0, $this->ledger->refunded_as_credit_total( 2 ), 'gross counts as returned' );
		$this->assertStringContainsString( 'was not returned', end( $two->notes ) );

		$before = $this->ledger->rows;
		$this->refunds->on_refund( $two, $refund );
		$this->assertEquals( $before, $this->ledger->rows, 'replay of a net-0 refund changes nothing' );

		$two->update_status( 'cancelled' );
		$this->assertSame( 0.0, $this->balance(), 'a later cancel hands nothing back' );
	}

	public function test_spending_order_refunded_first_then_the_earning_order(): void {
		$one = $this->earning_order();
		$two = $this->spending_order();

		$this->refund( $two, 902, 1.0 );
		$this->assertSame( 1000.0, $this->balance(), 'order 1 still stands: credit back in full' );
		$refund = $this->refund( $one, 901, 1.0 );

		$this->assertSame( 0.0, $this->balance() );
		$credit = $this->ledger->find_by_idem( 'refund_credit:902' );
		$row    = $this->ledger->find_by_idem( 'reverse:901' );
		$this->assertEquals( -1000.0, (float) $row->amount );
		$this->assertEquals( array( $credit->id => 1000 ), $this->meta( 'reverse:901' )['allocated'] );
		$this->assertEquals( 0.0, $this->meta( 'earn:1' )['clawback_owed'], 'nothing left owed' );

		$this->refunds->on_refund( $one, $refund );
		$this->assertSame( 0.0, $this->balance() );
	}

	public function test_partial_refunds_settle_the_debt_once_and_a_cancel_returns_only_the_rest(): void {
		$one = $this->earning_order();
		$two = $this->spending_order();
		$this->refund( $one, 901, 0.5 ); // Owes 500.

		$this->refund( $two, 902, 0.25 );
		$this->assertSame( 0.0, $this->balance(), '250 back, all of it owed' );
		$this->refund( $two, 903, 0.5 );
		$this->assertSame( 250.0, $this->balance(), '500 back, 250 still owed' );

		$two->update_status( 'cancelled' );
		$this->assertSame( 500.0, $this->balance(), 'customer keeps the unrefunded half of the earn' );
	}

	public function test_refund_then_cancel_of_the_spending_order_with_a_full_debt(): void {
		$one = $this->earning_order();
		$two = $this->spending_order();
		$this->refund( $one, 901, 1.0 );
		$this->refund( $two, 902, 0.4 );
		$two->update_status( 'cancelled' );

		$this->assertSame( 0.0, $this->balance() );
		$this->assertEquals( 0.0, $this->meta( 'earn:1' )['clawback_owed'] );
	}

	public function test_debt_on_one_earn_never_eats_credit_from_another(): void {
		$one = $this->earning_order( 1, 600.0 );
		$this->earning_order( 3, 400.0 );
		$two = $this->spending_order();
		$this->refund( $one, 901, 1.0 ); // 600 owed.

		$this->refund( $two, 902, 0.5 );
		$this->assertSame( 0.0, $this->balance() );
		$two->update_status( 'cancelled' );

		$this->assertSame( 400.0, $this->balance(), 'order 3 still stands' );
		$this->assertEquals( 0.0, (float) $this->ledger->find_by_idem( 'earn:1' )->remaining );
		$this->assertEquals( 400.0, (float) $this->ledger->find_by_idem( 'earn:3' )->remaining );
	}

	public function test_claw_back_takes_only_its_own_part_of_a_mixed_refund_credit_row(): void {
		$one = $this->earning_order( 1, 600.0 );
		$this->earning_order( 3, 400.0 );
		$two = $this->spending_order();
		$this->refund( $two, 902, 1.0 );

		$this->refund( $one, 901, 1.0 );

		$this->assertSame( 400.0, $this->balance() );
		$this->assertEquals( -600.0, (float) $this->ledger->find_by_idem( 'reverse:901' )->amount );
	}

	public function test_cancel_after_a_reversal_taken_from_refund_credit_lets_a_reopened_order_earn_again(): void {
		$one = $this->earning_order();
		$two = $this->spending_order();
		$this->refund( $two, 902, 1.0 );
		$this->refund( $one, 901, 0.4 );

		$one->status = 'cancelled';
		$this->refunds->on_cancelled( $one );

		$this->assertSame( 0.0, $this->balance() );
		$this->assertSame( '', (string) $one->get_meta( Earn_Handler::META_EARNED ), '400 + 600 = the whole earn is back' );
	}

	public function test_replay_of_a_debt_only_claw_back_never_takes_refund_credit(): void {
		$one    = $this->earning_order();
		$two    = $this->spending_order();
		$refund = $this->refund( $one, 901, 0.5 ); // Nothing unspent: owes 500, no row.
		$this->refund( $two, 902, 1.0 );
		$this->assertSame( 500.0, $this->balance() );

		$this->refunds->on_refund( $one, $refund );

		$this->assertSame( 500.0, $this->balance(), 'the 500 was settled already' );
	}

	public function test_older_refund_credit_rows_are_read_as_before(): void {
		$one = $this->earning_order();
		$two = $this->spending_order();
		$this->ledger->add_credit(
			array(
				'customer_key' => self::KEY,
				'user_id'      => 5,
				'order_id'     => 2,
				'idem_key'     => 'refund_credit:902',
				'amount'       => 400,
				'type'         => Ledger::TYPE_REVERSE,
				'meta'         => array( 'refund_of_spend_id' => (int) $two->get_meta( Spend_Handler::META_SPEND_ID ) ),
			)
		);
		$this->assertSame( 400.0, $this->ledger->refunded_as_credit_total( 2 ) );

		$this->refund( $one, 901, 1.0 );
		$this->assertSame( 400.0, $this->balance(), 'no link to the earn: left alone' );

		$two->update_status( 'cancelled' );
		$this->assertSame( 400.0, $this->balance(), 'the other 600 is kept for the debt' );
	}

	public function test_expired_refund_credit_is_not_clawed_back(): void {
		$one = $this->earning_order();
		$two = $this->spending_order();
		$this->refund( $two, 902, 1.0 );
		$this->ledger->rows[ $this->ledger->find_by_idem( 'refund_credit:902' )->id ]->expires_at = '2026-01-01 00:00:00';

		$this->refund( $one, 901, 1.0 );

		$this->assertNull( $this->ledger->find_by_idem( 'reverse:901' ) );
	}

	public function test_live_refund_credit_is_clawed_back_after_the_earn_row_expired(): void {
		$one = $this->earning_order();
		$two = $this->spending_order();
		$this->refund( $two, 902, 1.0 );
		$this->ledger->rows[ $this->ledger->find_by_idem( 'earn:1' )->id ]->expires_at = '2026-01-01 00:00:00';

		$this->refund( $one, 901, 1.0 );

		$this->assertSame( 0.0, $this->balance() );
	}

	public function test_spend_released_meanwhile_returns_no_credit_twice(): void {
		$this->earning_order();
		$two = $this->spending_order();
		$this->ledger->release_order( 2, 'release:2' ); // Parallel cancel: order meta not saved yet.

		$this->refund( $two, 902, 1.0 );

		$this->assertNull( $this->ledger->find_by_idem( 'refund_credit:902' ) );
		$this->assertSame( 1000.0, $this->balance() );
	}

	public function test_failed_write_rolls_everything_back_and_a_retry_works(): void {
		$one = $this->earning_order();
		$two = $this->spending_order();
		$this->refund( $two, 902, 1.0 );
		$id                           = (int) $this->ledger->find_by_idem( 'earn:1' )->id;
		$credit_id                    = (int) $this->ledger->find_by_idem( 'refund_credit:902' )->id;
		$before                       = $this->ledger->rows;
		$this->ledger->before_lock    = static function ( $row_id ) use ( $credit_id ) {
			if ( $row_id === $credit_id ) {
				throw new RuntimeException( 'Deadlock found when trying to get lock' );
			}
		};
		$this->assertInstanceOf( WP_Error::class, $this->ledger->reverse_earn( $id, 1000, 'reverse:901' ) );
		$this->assertEquals( $before, $this->ledger->rows );

		$this->ledger->before_lock = null;
		$this->refund( $one, 901, 1.0 );
		$this->assertSame( 0.0, $this->balance() );
	}

	/**
	 * Whatever the sequence and split, once order 2 is fully undone the customer
	 * holds exactly the part of the earn whose goods were kept.
	 */
	public function test_every_sequence_ends_at_the_unrefunded_part_of_the_earn(): void {
		mt_srand( 13 );
		for ( $run = 0; $run < 400; $run++ ) {
			$this->setUp();
			$one   = $this->earning_order();
			$two   = $this->spending_order();
			$steps = array( array( 1, 0.2 ), array( 1, 0.3 ), array( 2, 0.1 ), array( 2, 0.4 ), array( 2, 0.25 ) );
			shuffle( $steps ); // Seeded by mt_srand.
			$steps[] = 0 === $run % 2 ? array( 2, 0.25 ) : array( 2, 'cancel' );
			if ( 0 === $run % 3 ) {
				array_unshift( $steps, array_pop( $steps ) );
				$steps = 'cancel' === $steps[0][1] ? array_merge( array_slice( $steps, 1 ), array( $steps[0] ) ) : $steps;
			}
			$log = array();
			foreach ( $steps as $i => $step ) {
				$order = 1 === $step[0] ? $one : $two;
				$log[] = implode( ':', $step );
				if ( 'cancel' === $step[1] ) {
					$order->update_status( 'cancelled' );
				} else {
					$this->refund( $order, 900 + $i, $step[1] );
				}
			}
			$this->assertSame( 500.0, $this->balance(), implode( ' → ', $log ) );
		}
	}
}
