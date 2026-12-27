<?php
/**
 * Daily expiry sweep.
 *
 * Bookkeeping only: the balance query already ignores expired rows, so a
 * missed run never lets expired credit be spent. The sweep writes `expire`
 * rows (and fires `credit.expired`) so Storedash reports see the movement.
 *
 * @package StoreDash\Credit\Engine
 * @since   1.17.0
 */

namespace StoreDash\Credit\Engine;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use StoreDash\Credit\Credit_Webhook;
use StoreDash\Credit\Ledger;

/**
 * WP-Cron expiry job.
 *
 * @since 1.17.0
 */
class Expiry_Cron {

	/**
	 * Cron hook.
	 */
	const HOOK = 'storedash_credit_expire';

	/**
	 * Most batches (of Ledger::EXPIRE_BATCH rows) one run works through.
	 */
	const MAX_BATCHES = 10;

	/**
	 * Ledger.
	 *
	 * @var Ledger
	 */
	protected $ledger;

	/**
	 * Constructor.
	 *
	 * @param Ledger|null $ledger Ledger.
	 */
	public function __construct( $ledger = null ) {
		$this->ledger = $ledger ? $ledger : new Ledger();
	}

	/**
	 * Register the handler and self-heal the daily schedule.
	 */
	public function register_hooks(): void {
		add_action( self::HOOK, array( $this, 'run' ) );

		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK );
		}
	}

	/**
	 * Expire due rows: up to MAX_BATCHES batches, webhooks after each. Stops
	 * at a short batch (nothing more is due) or a batch with no progress (a
	 * stuck head of failing rows must not spin) — audit 2026-12-02 CI-9.
	 */
	public function run(): void {
		for ( $i = 0; $i < self::MAX_BATCHES; $i++ ) {
			$batch = $this->ledger->expire_batch();
			foreach ( $batch['results'] as $result ) {
				$this->send_webhook( $result['row'], $result['affected'] );
			}
			if ( $batch['selected'] < Ledger::EXPIRE_BATCH || 0 === $batch['progressed'] ) {
				break;
			}
		}
	}

	/**
	 * Send the ledger webhook for one expired row.
	 *
	 * @param object $row      Ledger row.
	 * @param array  $affected Earn rows whose `remaining` changed.
	 */
	protected function send_webhook( $row, array $affected ): void {
		Credit_Webhook::send( 'expired', $row, $affected );
	}
}
