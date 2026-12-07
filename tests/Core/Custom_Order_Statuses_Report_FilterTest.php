<?php
/**
 * StoreDash_Custom_Order_Statuses::add_to_report_statuses() — the callback on
 * WooCommerce's `woocommerce_reports_order_statuses` filter.
 *
 * WooCommerce does not always pass an array through that filter: the legacy
 * "Sales by date" report (also behind `wc/v3/reports/sales` and the dashboard
 * status widget) runs its refund queries with `'order_status' => false`,
 * meaning "no status filter". The callback must hand that value back
 * untouched instead of fataling on an `array` type hint, and must keep
 * appending `ready-pickup` to real status lists.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/inc/services/class-custom-order-statuses.php';

/**
 * @covers StoreDash_Custom_Order_Statuses::add_to_report_statuses
 */
class Custom_Order_Statuses_Report_FilterTest extends TestCase {

	/**
	 * The class is a private-constructor singleton whose constructor only
	 * registers hooks; build it without running the constructor.
	 *
	 * @return StoreDash_Custom_Order_Statuses
	 */
	private function statuses() {
		$ref = new ReflectionClass( 'StoreDash_Custom_Order_Statuses' );
		return $ref->newInstanceWithoutConstructor();
	}

	public function test_false_from_the_refund_queries_passes_through_unchanged(): void {
		$this->assertFalse(
			$this->statuses()->add_to_report_statuses( false ),
			'false means "no status filter" to WooCommerce and must stay false'
		);
	}

	/**
	 * @return array<string, array{0:mixed}>
	 */
	public function non_array_values(): array {
		return array(
			'null'         => array( null ),
			'empty string' => array( '' ),
			'status slug'  => array( 'completed' ),
		);
	}

	/**
	 * Another plugin on the same filter may hand over any non-array value.
	 *
	 * @dataProvider non_array_values
	 * @param mixed $value Filter value.
	 */
	public function test_other_non_array_values_pass_through_unchanged( $value ): void {
		$this->assertSame( $value, $this->statuses()->add_to_report_statuses( $value ) );
	}

	public function test_status_list_gets_ready_pickup_appended(): void {
		$this->assertSame(
			array( 'completed', 'processing', 'on-hold', 'ready-pickup' ),
			$this->statuses()->add_to_report_statuses( array( 'completed', 'processing', 'on-hold' ) )
		);
	}

	public function test_ready_pickup_is_not_added_twice(): void {
		$this->assertSame(
			array( 'ready-pickup', 'completed' ),
			$this->statuses()->add_to_report_statuses( array( 'ready-pickup', 'completed' ) )
		);
	}

	public function test_keyed_and_empty_lists_keep_todays_result(): void {
		$sut = $this->statuses();

		$this->assertSame( array( 'ready-pickup' ), $sut->add_to_report_statuses( array() ) );
		$this->assertSame(
			array(
				'a' => 'refunded',
				0   => 'ready-pickup',
			),
			$sut->add_to_report_statuses( array( 'a' => 'refunded' ) )
		);
	}
}
