<?php
/**
 * Body of the `credit.*` ledger webhooks (audit 2026-12-24 CI-21): the contract
 * with storedash-sync's store_credit receiver. A wrong `remaining` sent with
 * the right revision is never repaired by the reconcile job, because the mirror
 * only takes a newer revision.
 *
 * @package StoreDash\Tests\Credit
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Credit\Credit_Webhook;
use StoreDash\Credit\Money;

require_once __DIR__ . '/../../inc/Credit/Money.php';
require_once __DIR__ . '/../../inc/Credit/Credit_Webhook.php';

/**
 * @covers \StoreDash\Credit\Credit_Webhook::ledger_payload
 */
class Credit_Webhook_Ledger_PayloadTest extends TestCase {

	private static function row() {
		return (object) array(
			'id'           => '42',
			'customer_key' => 'a@b.is',
			'user_id'      => '7',
			'type'         => 'spend',
			'amount'       => '-300.0000',
			'remaining'    => null,
			'currency'     => 'ISK',
			'order_id'     => '31',
			'refund_id'    => null,
			'rule_id'      => null,
			'note'         => null,
			'expires_at'   => null,
			'created_at'   => '2026-09-11 16:00:00',
			'revision'     => '1789128000000002',
		);
	}

	private static function payload( array $affected ): array {
		return Credit_Webhook::ledger_payload( 'spent', self::row(), $affected, '12', 'https://shop.example.com', '2026-09-11 16:00:01', 0 );
	}

	public function test_envelope(): void {
		$this->assertSame(
			array(
				'action'    => 'credit.spent',
				'store_id'  => '12',
				'store_url' => 'https://shop.example.com',
				'timestamp' => '2026-09-11 16:00:01',
				'row'       => Money::format_row( self::row(), '12', 0 ),
				'affected'  => array(),
			),
			self::payload( array() )
		);
	}

	public function test_affected_entries_carry_decimal_string_and_string_revision(): void {
		$affected = self::payload(
			array(
				array(
					'id'        => '5',
					'remaining' => 700.0,
					'revision'  => 1789128000000001,
				),
				array(
					'id'        => 6,
					'remaining' => '0.0000',
					'revision'  => '1789128000000002',
				),
			)
		)['affected'];

		$this->assertSame(
			array(
				array(
					'id'        => 5,
					'remaining' => '700.00',
					'revision'  => '1789128000000001',
				),
				array(
					'id'        => 6,
					'remaining' => '0.00',
					'revision'  => '1789128000000002',
				),
			),
			$affected
		);
	}

	public function test_unknown_revision_is_left_out_and_entries_without_id_are_skipped(): void {
		$affected = self::payload(
			array(
				array( 'remaining' => 10.0 ),
				array(
					'id'        => 5,
					'remaining' => 10.0,
				),
				array(
					'id'        => 6,
					'remaining' => 20.0,
					'revision'  => '',
				),
			)
		)['affected'];

		$this->assertSame(
			array(
				array(
					'id'        => 5,
					'remaining' => '10.00',
				),
				array(
					'id'        => 6,
					'remaining' => '20.00',
				),
			),
			$affected,
			'a JSON list, no gaps'
		);
	}
}
