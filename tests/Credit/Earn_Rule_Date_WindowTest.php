<?php
/**
 * Rule start/end dates are checked against the time the order was placed,
 * not the time it earns (store-credit audit 2026-12-14 MF-1).
 *
 * Earning runs on the status hook (default `completed`) and on claim of past
 * guest orders, both of which can be days after the purchase.
 *
 * @package StoreDash\Tests\Credit
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Credit\Engine\Earn_Handler;
use StoreDash\Credit\Settings;

require_once __DIR__ . '/credit-engine-stubs.php';

/**
 * @covers \StoreDash\Credit\Engine\Earn_Handler
 */
class Earn_Rule_Date_WindowTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['__seo_options'][ Settings::OPTION ] = array(
			'enabled'        => true,
			'earn_on_status' => 'completed',
		);
		$GLOBALS['__credit_test_orders_query']        = null;
		$GLOBALS['sd_test_user_lookup']               = static function () {
			return false;
		};
	}

	protected function tearDown(): void {
		unset( $GLOBALS['__seo_options'][ Settings::OPTION ], $GLOBALS['__credit_test_orders_query'], $GLOBALS['sd_test_user_lookup'] );
	}

	private function handler( array $conditions ): Earn_Handler {
		$rule = array(
			'supabase_id' => 'camp',
			'name'        => 'campaign',
			'enabled'     => true,
			'priority'    => 0,
			'kind'        => 'percent',
			'value'       => 10,
			'conditions'  => $conditions,
		);
		return new Earn_Handler( new Memory_Ledger(), new Credit_Test_Rules( array( $rule ) ), new Credit_Test_Eligibility() );
	}

	private function order( ?string $created ): Credit_Test_Order {
		$o               = new Credit_Test_Order();
		$o->id           = 501;
		$o->total        = 1000.0;
		$o->lines        = array( new Credit_Test_Line( 1000.0, 0.0, new WC_Product( 7 ) ) );
		$o->date_created = null === $created ? null : new DateTime( $created, new DateTimeZone( 'UTC' ) );
		return $o;
	}

	public function test_order_placed_inside_ended_campaign_still_earns_campaign_rate(): void {
		// Campaign 28-30 Nov 2026 (long over); order placed 30 Nov, earns now.
		$h = $this->handler(
			array(
				'start_date' => '2026-11-28 00:00:00',
				'end_date'   => '2026-11-30 23:59:59',
			)
		);
		$r = $h->calculate( $this->order( '2026-11-30 12:00:00' ), Settings::get() );

		$this->assertNotNull( $r, 'order placed inside the campaign window must earn under the campaign rule' );
		$this->assertSame( 'camp', $r['rule']['supabase_id'] );
		$this->assertEquals( 100.0, $r['amount'] );
	}

	public function test_order_placed_before_campaign_start_does_not_earn_campaign_rate(): void {
		// Campaign running now (far-future end); order placed a month before it started.
		$h = $this->handler(
			array(
				'start_date' => '2026-12-01 00:00:00',
				'end_date'   => '2099-01-31 23:59:59',
			)
		);
		$r = $h->calculate( $this->order( '2026-11-01 00:00:00' ), Settings::get() );

		$this->assertNull( $r, 'order placed before the campaign start must not earn under the campaign rule' );
	}

	public function test_order_placed_after_campaign_end_does_not_earn_campaign_rate(): void {
		$h = $this->handler(
			array(
				'start_date' => '2026-11-28 00:00:00',
				'end_date'   => '2026-11-30 23:59:59',
			)
		);
		$r = $h->calculate( $this->order( '2026-12-01 00:00:00' ), Settings::get() );

		$this->assertNull( $r );
	}

	public function test_order_without_created_date_falls_back_to_now(): void {
		// No created date: the window is checked against the clock, as before.
		$running = $this->handler(
			array(
				'start_date' => '2026-01-01 00:00:00',
				'end_date'   => '2099-01-31 23:59:59',
			)
		);
		$ended   = $this->handler(
			array(
				'start_date' => '2020-01-01 00:00:00',
				'end_date'   => '2020-01-31 23:59:59',
			)
		);

		$this->assertNotNull( $running->calculate( $this->order( null ), Settings::get() ) );
		$this->assertNull( $ended->calculate( $this->order( null ), Settings::get() ) );
	}
}
