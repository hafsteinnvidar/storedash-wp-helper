<?php
/**
 * CI-9 (store-credit ultra audit 2026-12-02): the daily expiry run works
 * through full batches (up to MAX_BATCHES) and stops on a short batch or a
 * batch that made no progress.
 *
 * @package StoreDash\Tests\Credit
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Credit\Engine\Expiry_Cron;
use StoreDash\Credit\Ledger;

/** Ledger double returning canned batches. */
class Expiry_Test_Ledger {
	public $batches = array();
	public $calls   = 0;
	public function expire_batch(): array {
		++$this->calls;
		$next = array_shift( $this->batches );
		return $next ? $next : array(
			'results'    => array(),
			'selected'   => 0,
			'progressed' => 0,
		);
	}
}

/**
 * @covers \StoreDash\Credit\Engine\Expiry_Cron
 */
class Expiry_CronTest extends TestCase {

	private static function batch( int $selected, int $progressed ): array {
		return array(
			'results'    => array(),
			'selected'   => $selected,
			'progressed' => $progressed,
		);
	}

	public function test_full_batches_loop_until_a_short_one(): void {
		$ledger          = new Expiry_Test_Ledger();
		$ledger->batches = array(
			self::batch( Ledger::EXPIRE_BATCH, Ledger::EXPIRE_BATCH ),
			self::batch( Ledger::EXPIRE_BATCH, Ledger::EXPIRE_BATCH ),
			self::batch( 12, 12 ),
		);

		( new Expiry_Cron( $ledger ) )->run();

		$this->assertSame( 3, $ledger->calls );
	}

	public function test_a_full_batch_with_no_progress_stops(): void {
		$ledger          = new Expiry_Test_Ledger();
		$ledger->batches = array( self::batch( Ledger::EXPIRE_BATCH, 0 ), self::batch( Ledger::EXPIRE_BATCH, 0 ) );

		( new Expiry_Cron( $ledger ) )->run();

		$this->assertSame( 1, $ledger->calls );
	}

	public function test_backlog_is_capped_per_run(): void {
		$ledger = new Expiry_Test_Ledger();
		for ( $i = 0; $i < 50; $i++ ) {
			$ledger->batches[] = self::batch( Ledger::EXPIRE_BATCH, Ledger::EXPIRE_BATCH );
		}

		( new Expiry_Cron( $ledger ) )->run();

		$this->assertSame( Expiry_Cron::MAX_BATCHES, $ledger->calls );
	}
}
