<?php
/**
 * A failed card UPDATE inside a gift card ledger transaction
 * (audit 2026-12-07 CI-119).
 *
 * Card_Ledger::db_update_card() used to ignore a `false` from wpdb::update().
 * The ledger row (with its `balance_after`) was already inserted, so the
 * transaction committed a spend / adjust the card balance never saw — the
 * card could be redeemed again — or a DISABLE row for a card that stayed
 * active. The update must fail the transaction: roll back, WP_Error
 * `storedash_gift_card_db` (what every caller already handles).
 *
 * Runs the real Card_Ledger storage primitives against a small wpdb double
 * that models the two tables and a transaction (Memory_Card_Ledger overrides
 * those primitives, so it cannot show this), plus the in-memory ledger for
 * the callers' rollback handling.
 *
 * @package StoreDash\Tests\GiftCard
 */

use PHPUnit\Framework\TestCase;
use StoreDash\GiftCard\Card_Ledger;

require_once __DIR__ . '/Card_LedgerTest.php'; // Memory_Card_Ledger + stubs.

/**
 * wpdb double: cards + ledger rows, snapshot transactions, and a switch that
 * makes update() fail the way wpdb reports it (false + last_error).
 */
class Gift_Card_Update_Test_WPDB {
	public $prefix     = 'wp_';
	public $last_error = '';
	public $insert_id  = 0;
	/** @var array id => card */
	public $cards = array();
	/** @var array id => ledger row */
	public $rows = array();
	/** @var bool update() fails. */
	public $fail_update = false;
	/** @var bool update() matches the row but changes nothing (returns 0). */
	public $update_changes_nothing = false;
	/** @var int */
	public $commits = 0;
	/** @var int */
	public $rollbacks = 0;
	/** @var array|null */
	private $snapshot = null;

	public function prepare( $sql, ...$args ) {
		return vsprintf( str_replace( '%s', "'%s'", $sql ), $args );
	}

	public function query( $sql ) {
		$this->last_error = '';
		if ( 'START TRANSACTION' === $sql ) {
			$this->snapshot = array( $this->copy( $this->cards ), $this->copy( $this->rows ) );
		} elseif ( 'COMMIT' === $sql ) {
			$this->snapshot = null;
			++$this->commits;
		} elseif ( 'ROLLBACK' === $sql ) {
			if ( $this->snapshot ) {
				list( $this->cards, $this->rows ) = $this->snapshot;
			}
			$this->snapshot = null;
			++$this->rollbacks;
		}
		return true;
	}

	public function get_row( $sql ) {
		$this->last_error = '';
		if ( false !== strpos( $sql, 'storedash_gift_card_ledger' ) ) {
			if ( preg_match( "/idem_key = '([^']*)'/", $sql, $m ) ) {
				foreach ( $this->rows as $row ) {
					if ( $row->idem_key === $m[1] ) {
						return clone $row;
					}
				}
				return null;
			}
			preg_match( '/WHERE id = (\d+)/', $sql, $m );
			return isset( $this->rows[ (int) $m[1] ] ) ? clone $this->rows[ (int) $m[1] ] : null;
		}
		preg_match( '/WHERE id = (\d+)/', $sql, $m );
		return isset( $this->cards[ (int) $m[1] ] ) ? clone $this->cards[ (int) $m[1] ] : null;
	}

	public function get_results( $sql ) {
		$this->last_error = '';
		$out              = array();
		if ( preg_match( '/WHERE order_id = (\d+)/', $sql, $m ) ) {
			foreach ( $this->rows as $row ) {
				if ( (int) $row->order_id === (int) $m[1] && in_array( $row->type, array( 'spend', 'release', 'refund' ), true ) ) {
					$out[] = clone $row;
				}
			}
		} elseif ( preg_match( '/WHERE card_id = (\d+)/', $sql, $m ) ) {
			foreach ( $this->rows as $row ) {
				if ( (int) $row->card_id === (int) $m[1] ) {
					$out[] = clone $row;
				}
			}
		}
		return $out;
	}

	public function insert( $table, $data, $format = null ) {
		$this->last_error = '';
		foreach ( $this->rows as $row ) {
			if ( $row->idem_key === $data['idem_key'] ) {
				$this->last_error = 'Duplicate entry';
				return false;
			}
		}
		$id                = count( $this->rows ) + 1;
		$data['id']        = $id;
		$this->rows[ $id ] = (object) $data;
		$this->insert_id   = $id;
		return 1;
	}

	public function update( $table, $fields, $where, $format = null, $where_format = null ) {
		$this->last_error = '';
		if ( $this->fail_update ) {
			$this->last_error = "The table 'wp_storedash_gift_cards' is full";
			return false;
		}
		foreach ( $fields as $key => $value ) {
			$this->cards[ (int) $where['id'] ]->$key = $value;
		}
		return $this->update_changes_nothing ? 0 : 1;
	}

	private function copy( array $items ): array {
		$out = array();
		foreach ( $items as $id => $item ) {
			$out[ $id ] = clone $item;
		}
		return $out;
	}
}

/** In-memory ledger whose card update fails like the real primitive now does. */
class Failing_Update_Card_Ledger extends Memory_Card_Ledger {
	/** @var bool */
	public $fail_update = false;

	protected function db_update_card( int $id, array $fields ): void {
		if ( $this->fail_update ) {
			throw new RuntimeException( 'card update failed' );
		}
		parent::db_update_card( $id, $fields );
	}
}

/**
 * @covers \StoreDash\GiftCard\Card_Ledger
 */
class Card_Ledger_Failed_Card_UpdateTest extends TestCase {

	/** @var mixed */
	private $saved_wpdb;
	/** @var Gift_Card_Update_Test_WPDB */
	private $wpdb;
	/** @var Card_Ledger */
	private $ledger;

	protected function setUp(): void {
		$this->saved_wpdb     = $GLOBALS['wpdb'] ?? null;
		$this->wpdb           = new Gift_Card_Update_Test_WPDB();
		$this->wpdb->cards[1] = (object) array(
			'id'         => 1,
			'status'     => 'active',
			'balance'    => '500.0000',
			'currency'   => 'ISK',
			'code_last4' => 'AB12',
			'updated_at' => '2026-10-01 00:00:00',
		);
		$GLOBALS['wpdb']      = $this->wpdb;
		$this->ledger         = new Card_Ledger();
		StoreDash_Helpers::$logs = array();
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb']         = $this->saved_wpdb;
		StoreDash_Helpers::$logs = array();
	}

	private function assert_nothing_committed(): void {
		$this->assertSame( array(), $this->wpdb->rows, 'no ledger row survives' );
		$this->assertSame( '500.0000', $this->wpdb->cards[1]->balance, 'card balance unchanged' );
		$this->assertSame( 'active', $this->wpdb->cards[1]->status );
		$this->assertSame( 0, $this->wpdb->commits );
		$this->assertSame( 1, $this->wpdb->rollbacks );
	}

	// ── Real primitives ────────────────────────────────────────────────

	public function test_spend_is_rolled_back_when_the_card_update_fails(): void {
		$this->wpdb->fail_update = true;

		$result = $this->ledger->spend_order( 900, array( 1 => 100.0 ) );

		$this->assertInstanceOf( WP_Error::class, $result, 'a spend the card never saw must not be reported as done' );
		$this->assertSame( 'storedash_gift_card_db', $result->get_error_code() );
		$this->assert_nothing_committed();
	}

	public function test_adjust_is_rolled_back_when_the_card_update_fails(): void {
		$this->wpdb->fail_update = true;

		$result = $this->ledger->move( 1, -100.0, Card_Ledger::TYPE_ADJUST, 'adjust:k1', array( 'note' => 'fix' ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'storedash_gift_card_db', $result->get_error_code() );
		$this->assert_nothing_committed();
	}

	public function test_refund_back_to_the_card_is_rolled_back_when_the_card_update_fails(): void {
		$this->wpdb->fail_update = true;

		$result = $this->ledger->move( 1, 100.0, Card_Ledger::TYPE_REFUND, 'refund:900:1:5', array( 'order_id' => 900 ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'storedash_gift_card_db', $result->get_error_code() );
		$this->assert_nothing_committed();
	}

	public function test_disable_is_rolled_back_when_the_card_update_fails(): void {
		$this->wpdb->fail_update = true;

		$result = $this->ledger->set_status( 1, Card_Ledger::STATUS_DISABLED, 'lost' );

		$this->assertInstanceOf( WP_Error::class, $result, 'a card that stayed active must not be reported as disabled' );
		$this->assertSame( 'storedash_gift_card_db', $result->get_error_code() );
		$this->assert_nothing_committed();
	}

	public function test_the_failed_update_is_logged_with_the_card_id_only(): void {
		$this->wpdb->fail_update = true;

		$this->ledger->move( 1, -100.0, Card_Ledger::TYPE_ADJUST, 'adjust:k2' );

		$this->assertCount( 1, StoreDash_Helpers::$logs );
		$this->assertStringContainsString( 'Gift card update failed', StoreDash_Helpers::$logs[0]['message'] );
		$this->assertSame( array( 'card_id' => 1 ), StoreDash_Helpers::$logs[0]['context'] );
	}

	public function test_working_update_still_commits_row_and_balance_together(): void {
		$spend = $this->ledger->spend_order( 901, array( 1 => 100.0 ) );

		$this->assertIsArray( $spend );
		$this->assertCount( 1, $spend );
		$this->assertSame( 400.0, (float) $this->wpdb->cards[1]->balance );
		$this->assertCount( 1, $this->wpdb->rows );
		$this->assertSame( 400.0, (float) $this->wpdb->rows[1]->balance_after );
		$this->assertSame( 1, $this->wpdb->commits );
		$this->assertSame( 0, $this->wpdb->rollbacks );

		$status = $this->ledger->set_status( 1, Card_Ledger::STATUS_DISABLED, 'lost' );
		$this->assertTrue( $status['created'] );
		$this->assertSame( 'disabled', $this->wpdb->cards[1]->status );
		$this->assertSame( 2, $this->wpdb->commits );
		$this->assertSame( array(), StoreDash_Helpers::$logs );
	}

	public function test_an_update_that_changes_no_row_is_not_a_failure(): void {
		// wpdb::update() answers 0 (not false) when the row already holds the values.
		$this->wpdb->update_changes_nothing = true;

		$result = $this->ledger->move( 1, -100.0, Card_Ledger::TYPE_ADJUST, 'adjust:k3' );

		$this->assertIsArray( $result );
		$this->assertTrue( $result['created'] );
		$this->assertSame( 1, $this->wpdb->commits );
		$this->assertSame( 0, $this->wpdb->rollbacks );
		$this->assertSame( array(), StoreDash_Helpers::$logs );
	}

	// ── Callers' handling, on the in-memory ledger ─────────────────────

	public function test_in_memory_ledger_rolls_every_mutator_back_when_the_card_update_throws(): void {
		$ledger = new Failing_Update_Card_Ledger();
		$issued = $ledger->issue(
			array(
				'initial_amount' => 500,
				'currency'       => 'ISK',
			),
			'issue:manual:a'
		);
		$card_id = (int) $issued['card']->id;
		$rows    = count( $ledger->rows );

		$ledger->fail_update = true;

		foreach (
			array(
				$ledger->spend_order( 900, array( $card_id => 100.0 ) ),
				$ledger->move( $card_id, -100.0, Card_Ledger::TYPE_ADJUST, 'adjust:k1' ),
				$ledger->set_status( $card_id, Card_Ledger::STATUS_DISABLED ),
			) as $result
		) {
			$this->assertInstanceOf( WP_Error::class, $result );
			$this->assertSame( 'storedash_gift_card_db', $result->get_error_code() );
		}

		$this->assertCount( $rows, $ledger->rows, 'only the issue row' );
		$this->assertSame( 500.0, (float) $ledger->cards[ $card_id ]->balance );
		$this->assertSame( 'active', $ledger->cards[ $card_id ]->status );
		$this->assertSame( 3, $ledger->rollbacks );
	}
}
