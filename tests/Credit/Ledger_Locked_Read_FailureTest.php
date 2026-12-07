<?php
/**
 * A failed locking read inside a ledger transaction (audit 2026-12-07 CI-94).
 *
 * `SELECT … FOR UPDATE` over a customer's open rows can fail with a deadlock
 * or a lock wait timeout. wpdb::get_results() then returns an empty array —
 * the same thing as "no rows" — so the ledger used to answer "insufficient
 * rewards credit" for a shopper who has plenty, and an account email change
 * committed a no-op re-key without a trace. The locked list reads must throw
 * like db_get( lock ) does, so the callers roll back and report a DB error.
 *
 * Runs the real Ledger storage primitives against a wpdb double (Memory_Ledger
 * overrides those primitives, so it cannot show this).
 *
 * @package StoreDash\Tests\Credit
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Credit\Ledger;

require_once __DIR__ . '/../../inc/Credit/Money.php';
require_once __DIR__ . '/../../inc/Credit/Ledger.php';

/**
 * wpdb double: one account (user 5) holding 1000 open credit. Every read
 * works unless `$fail_locked_reads` is on, in which case a `FOR UPDATE` list
 * read fails the way wpdb reports it: last_error set, empty result.
 */
class Ledger_Locked_Read_WPDB {
	public $prefix     = 'wp_';
	public $last_error = '';
	public $insert_id  = 0;
	/** @var bool */
	public $fail_locked_reads = false;
	/** @var string[] Every statement sent through query(). */
	public $statements = array();
	/** @var int insert() calls. */
	public $inserts = 0;

	public function prepare( $sql, ...$args ) {
		return $sql;
	}
	public function query( $sql ) {
		$this->last_error   = '';
		$this->statements[] = trim( preg_replace( '/\s+/', ' ', $sql ) );
		return 1;
	}
	public function get_row( $sql ) {
		$this->last_error = '';
		if ( false !== strpos( $sql, 'idem_key' ) || 0 === $this->insert_id ) {
			return null; // No row for the idempotency key yet.
		}
		return (object) array(
			'id'           => $this->insert_id,
			'customer_key' => 'old@example.com',
			'user_id'      => 5,
			'type'         => 'spend',
			'amount'       => '-100.0000',
			'remaining'    => null,
			'meta'         => null,
			'revision'     => '2',
		);
	}
	public function get_var( $sql ) {
		$this->last_error = '';
		return null;
	}
	public function get_results( $sql ) {
		$this->last_error = '';
		if ( $this->fail_locked_reads && false !== strpos( $sql, 'FOR UPDATE' ) ) {
			$this->last_error = 'Deadlock found when trying to get lock; try restarting transaction';
			return array(); // wpdb::get_results() after a failed query.
		}
		return array(
			(object) array(
				'id'           => 1,
				'customer_key' => 'old@example.com',
				'user_id'      => 5,
				'type'         => 'earn',
				'amount'       => '1000.0000',
				'remaining'    => '1000.0000',
				'expires_at'   => null,
				'created_at'   => '2026-11-01 00:00:00',
				'revision'     => '1',
			),
		);
	}
	public function insert( $table, $data, $format = null ) {
		++$this->inserts;
		$this->insert_id = 77;
		return 1;
	}

	/** Statements that wrote something or ended the transaction. */
	public function ran( string $needle ): bool {
		foreach ( $this->statements as $sql ) {
			if ( 0 === strpos( $sql, $needle ) ) {
				return true;
			}
		}
		return false;
	}
}

/**
 * @covers \StoreDash\Credit\Ledger
 */
class Ledger_Locked_Read_FailureTest extends TestCase {

	/** @var mixed */
	private $saved_wpdb;
	/** @var Ledger_Locked_Read_WPDB */
	private $wpdb;
	/** @var Ledger */
	private $ledger;

	protected function setUp(): void {
		$this->saved_wpdb        = $GLOBALS['wpdb'] ?? null;
		$this->wpdb              = new Ledger_Locked_Read_WPDB();
		$GLOBALS['wpdb']         = $this->wpdb;
		$this->ledger            = new Ledger( 'ISK' );
		StoreDash_Helpers::$logs = array();
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb']         = $this->saved_wpdb;
		StoreDash_Helpers::$logs = array();
	}

	private function primitive( string $name, array $args ) {
		$method = new ReflectionMethod( Ledger::class, $name );
		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}
		return $method->invokeArgs( $this->ledger, $args );
	}

	private function locked_reads(): array {
		return array(
			array( 'db_open_rows', array( 'old@example.com', '2026-12-01 00:00:00', true ) ),
			array( 'db_open_rows_for_user', array( 5, '2026-12-01 00:00:00', true ) ),
			array( 'db_user_rows_not_keyed', array( 5, 'new@example.com', true ) ),
		);
	}

	public function test_spend_reports_a_db_error_not_an_empty_balance_when_the_locked_read_fails(): void {
		$this->wpdb->fail_locked_reads = true;

		$result = $this->ledger->consume_for_user(
			5,
			'old@example.com',
			100.0,
			array(
				'idem_key' => 'spend:900',
				'order_id' => 900,
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'storedash_credit_db', $result->get_error_code(), 'a deadlock is not "insufficient rewards credit"' );
		$this->assertStringContainsString( 'Deadlock', $result->get_error_message() );
		$this->assertTrue( $this->wpdb->ran( 'ROLLBACK' ) );
		$this->assertFalse( $this->wpdb->ran( 'COMMIT' ) );
		$this->assertFalse( $this->wpdb->ran( 'UPDATE' ), 'no row touched' );
		$this->assertSame( 0, $this->wpdb->inserts, 'no spend row written' );
	}

	public function test_email_keyed_consume_reports_a_db_error_too(): void {
		$this->wpdb->fail_locked_reads = true;

		$result = $this->ledger->consume( 'old@example.com', 100.0, array( 'idem_key' => 'adjust:1' ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'storedash_credit_db', $result->get_error_code() );
		$this->assertTrue( $this->wpdb->ran( 'ROLLBACK' ) );
		$this->assertFalse( $this->wpdb->ran( 'COMMIT' ) );
	}

	public function test_rekey_rolls_back_and_logs_when_the_locked_read_fails(): void {
		$this->wpdb->fail_locked_reads = true;

		$moved = $this->ledger->rekey_user( 5, 'new@example.com' );

		$this->assertSame( array(), $moved );
		$this->assertTrue( $this->wpdb->ran( 'ROLLBACK' ), 'a failed read is rolled back, not committed as "nothing to move"' );
		$this->assertFalse( $this->wpdb->ran( 'COMMIT' ) );
		$this->assertFalse( $this->wpdb->ran( 'UPDATE' ) );
		$this->assertCount( 1, StoreDash_Helpers::$logs );
		$this->assertStringContainsString( 'Rewards credit re-key failed', StoreDash_Helpers::$logs[0]['message'] );
		$this->assertStringContainsString( 'Deadlock', StoreDash_Helpers::$logs[0]['message'] );
	}

	public function test_locked_list_reads_throw_on_failed_sql(): void {
		$this->wpdb->fail_locked_reads = true;

		foreach ( $this->locked_reads() as $call ) {
			// No $this->fail() inside the try: PHPUnit's failure is itself a RuntimeException.
			$thrown = null;
			try {
				$this->primitive( $call[0], $call[1] );
			} catch ( RuntimeException $e ) {
				$thrown = $e;
			}
			$this->assertNotNull( $thrown, $call[0] . ' swallowed the SQL error' );
			$this->assertStringContainsString( 'Deadlock', $thrown->getMessage(), $call[0] );
		}
	}

	public function test_locked_list_reads_return_the_rows_when_the_sql_works(): void {
		foreach ( $this->locked_reads() as $call ) {
			$rows = $this->primitive( $call[0], $call[1] );
			$this->assertCount( 1, $rows, $call[0] );
			$this->assertSame( 1, $rows[0]->id, $call[0] );
		}
	}

	public function test_unlocked_list_reads_never_throw(): void {
		// A plain read (balance display) keeps its "no rows" answer on a DB error.
		$failing = new class() extends Ledger_Locked_Read_WPDB {
			public function get_results( $sql ) {
				$this->last_error = 'MySQL server has gone away';
				return array();
			}
		};
		$GLOBALS['wpdb'] = $failing;
		$this->ledger    = new Ledger( 'ISK' );

		foreach ( $this->locked_reads() as $call ) {
			$args    = $call[1];
			$args[2] = false;
			$this->assertSame( array(), $this->primitive( $call[0], $args ), $call[0] );
		}
		$this->assertSame( 0.0, $this->ledger->open_summary_for_user( 5 )['balance'] );
	}

	public function test_spend_still_succeeds_when_the_locked_read_works(): void {
		$result = $this->ledger->consume_for_user(
			5,
			'old@example.com',
			100.0,
			array(
				'idem_key' => 'spend:901',
				'order_id' => 901,
			)
		);

		$this->assertNotInstanceOf( WP_Error::class, $result );
		$this->assertTrue( $this->wpdb->ran( 'COMMIT' ) );
		$this->assertFalse( $this->wpdb->ran( 'ROLLBACK' ) );
		$this->assertTrue( $this->wpdb->ran( 'UPDATE' ) );
		$this->assertSame( 1, $this->wpdb->inserts );
	}

	public function test_insufficient_balance_is_still_reported_as_insufficient(): void {
		$result = $this->ledger->consume_for_user( 5, 'old@example.com', 5000.0, array( 'idem_key' => 'spend:902' ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'storedash_credit_insufficient', $result->get_error_code() );
		$this->assertSame( 1000.0, $result->get_error_data()['available'] );
	}
}
