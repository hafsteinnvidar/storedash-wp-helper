<?php
/**
 * Eligibility::is_on_sale() follows WooCommerce's "sale is live now" rule:
 * a sale price that is set, below the regular price and inside its schedule.
 *
 * WooCommerce stores a scheduled sale's price before the sale starts and
 * keeps it after the sale ends (only `price` goes back to regular). In both
 * windows the shopper pays the regular price, so the line is not a sale item:
 * it earns credit and credit can pay for it (audit 2026-12-07 MF-4).
 *
 * @package StoreDash\Tests\Credit
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Credit\Engine\Eligibility;

require_once __DIR__ . '/../../inc/Credit/Engine/Eligibility.php';

/**
 * Product-like object with prices but no sale schedule getters.
 */
class Credit_No_Schedule_Product {

	public function get_regular_price() {
		return '100';
	}

	public function get_sale_price() {
		return '80';
	}
}

/**
 * @covers \StoreDash\Credit\Engine\Eligibility::is_on_sale
 */
class Eligibility_Scheduled_SaleTest extends TestCase {

	const DAY = 86400;

	/**
	 * Bootstrap WC_Product with a sale schedule (WC returns WC_DateTime|null;
	 * DateTime has the same getTimestamp()).
	 */
	private function product( string $regular, string $sale, ?int $from = null, ?int $to = null ): WC_Product {
		$p                    = new WC_Product( 1 );
		$p->regular_price     = $regular;
		$p->sale_price        = $sale;
		$p->price             = $regular;
		$p->date_on_sale_from = null === $from ? null : ( new DateTime() )->setTimestamp( $from );
		$p->date_on_sale_to   = null === $to ? null : ( new DateTime() )->setTimestamp( $to );
		return $p;
	}

	public function test_sale_that_has_not_started_yet_is_not_a_sale_item(): void {
		$p = $this->product( '100', '70', time() + 20 * self::DAY );
		$this->assertFalse( ( new Eligibility() )->is_on_sale( $p ), 'sale starting in 20 days must not count as a sale item today' );

		$p = $this->product( '100', '70', time() + 20 * self::DAY, time() + 30 * self::DAY );
		$this->assertFalse( ( new Eligibility() )->is_on_sale( $p ) );
	}

	public function test_sale_that_already_ended_is_not_a_sale_item(): void {
		$p = $this->product( '100', '70', null, time() - 5 * self::DAY );
		$this->assertFalse( ( new Eligibility() )->is_on_sale( $p ), 'sale that ended 5 days ago must not count as a sale item' );

		$p = $this->product( '100', '70', time() - 30 * self::DAY, time() - 5 * self::DAY );
		$this->assertFalse( ( new Eligibility() )->is_on_sale( $p ) );
	}

	public function test_sale_inside_its_schedule_is_a_sale_item(): void {
		$e = new Eligibility();
		$this->assertTrue( $e->is_on_sale( $this->product( '100', '70', time() - self::DAY, time() + self::DAY ) ) );
		$this->assertTrue( $e->is_on_sale( $this->product( '100', '70', time() - self::DAY ) ), 'started, no end date' );
		$this->assertTrue( $e->is_on_sale( $this->product( '100', '70', null, time() + self::DAY ) ), 'no start date, not ended' );
		$this->assertTrue( $e->is_on_sale( $this->product( '100', '70' ) ), 'unscheduled sale' );
	}

	public function test_sale_price_not_below_the_regular_price_is_not_a_sale_item(): void {
		$e = new Eligibility();
		$this->assertFalse( $e->is_on_sale( $this->product( '100', '100' ) ), 'WooCommerce charges the regular price' );
		$this->assertFalse( $e->is_on_sale( $this->product( '100', '120' ) ) );
		$this->assertTrue( $e->is_on_sale( $this->product( '100', '99.5' ) ) );
	}

	public function test_product_with_no_schedule_set_keeps_the_sale_price_rule(): void {
		$p                = new WC_Product( 2 );
		$p->regular_price = '100';
		$p->sale_price    = '80';
		$this->assertTrue( ( new Eligibility() )->is_on_sale( $p ) );
	}

	public function test_product_without_schedule_getters_keeps_the_sale_price_rule(): void {
		$p = new Credit_No_Schedule_Product();
		$this->assertFalse( method_exists( $p, 'get_date_on_sale_from' ) );
		$this->assertTrue( ( new Eligibility() )->is_on_sale( $p ) );
	}
}
