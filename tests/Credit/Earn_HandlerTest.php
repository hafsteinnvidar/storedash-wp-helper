<?php
/**
 * Earn_Handler hook-level tests: first-order identity + date bound (MF-1,
 * CI-34), refunds made before the earn (MF-7), expiry note date (CI-4).
 *
 * Real Earn_Handler / Rule_Matcher / Earn_Calculator / Ledger logic; the
 * ledger runs on the in-memory double, rules + eligibility are doubles.
 *
 * @package StoreDash\Tests\Credit
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Credit\Engine\Earn_Handler;
use StoreDash\Credit\Settings;

require_once __DIR__ . '/credit-engine-stubs.php';

/**
 * Exposes build_context().
 */
class Credit_Test_Earn_Handler extends Earn_Handler {
	public function ctx( $order ) {
		return $this->build_context( $order );
	}
}

/**
 * @covers \StoreDash\Credit\Engine\Earn_Handler
 */
class Earn_HandlerTest extends TestCase {

	/** @var Memory_Ledger */
	private $ledger;

	protected function setUp(): void {
		$GLOBALS['__seo_options'][ Settings::OPTION ]            = array(
			'enabled'        => true,
			'earn_on_status' => 'completed',
		);
		$GLOBALS['__seo_options'][ Settings::ENABLED_AT_OPTION ] = '2026-10-01 00:00:00';
		$GLOBALS['__credit_test_orders_query']                   = null;
		$GLOBALS['__credit_test_orders_args']                    = null;
		$GLOBALS['__credit_test_tz_offset']                      = 0;
		$GLOBALS['sd_test_user_lookup']                          = static function ( $field, $value ) {
			if ( 'id' === $field && 42 === (int) $value ) {
				return (object) array(
					'ID'         => 42,
					'user_email' => 'Old@X.com',
					'roles'      => array( 'customer' ),
				);
			}
			return false;
		};
		$this->ledger = new Memory_Ledger();
	}

	protected function tearDown(): void {
		unset(
			$GLOBALS['__seo_options'][ Settings::OPTION ],
			$GLOBALS['__seo_options'][ Settings::ENABLED_AT_OPTION ],
			$GLOBALS['__seo_options']['date_format'],
			$GLOBALS['__credit_test_orders_query'],
			$GLOBALS['__credit_test_orders_args'],
			$GLOBALS['__credit_test_tz_offset'],
			$GLOBALS['sd_test_user_lookup']
		);
	}

	private function handler(): Credit_Test_Earn_Handler {
		return new Credit_Test_Earn_Handler( $this->ledger, new Credit_Test_Rules( array( self::rule() ) ), new Credit_Test_Eligibility() );
	}

	private static function rule( array $over = array() ): array {
		return array_merge(
			array(
				'supabase_id' => 'r1',
				'name'        => '10%',
				'enabled'     => true,
				'priority'    => 0,
				'kind'        => 'percent',
				'value'       => 10,
				'conditions'  => array(),
			),
			$over
		);
	}

	private static function order( int $id, float $total, array $line_totals ): Credit_Test_Order {
		$order        = new Credit_Test_Order();
		$order->id    = $id;
		$order->total = $total;
		$order->lines = array_map(
			static function ( $t ) {
				return new Credit_Test_Line( $t, 0.0, new WC_Product( 7 ) );
			},
			$line_totals
		);
		return $order;
	}

	/**
	 * WC customer-query semantics (HPOS generate_customer_query / CPT
	 * get_orders_generate_customer_meta_query): numerics → customer_id,
	 * emails → billing_email, ORed; plus the `date_created` '<ts' bound.
	 */
	private static function store( array $orders ): callable {
		return static function ( $args ) use ( $orders ) {
			$vals   = (array) $args['customer'];
			$before = isset( $args['date_created'] ) ? (int) substr( (string) $args['date_created'], 1 ) : null;
			$out    = array();
			foreach ( $orders as $o ) {
				if ( in_array( $o['id'], $args['exclude'], true ) ) {
					continue;
				}
				if ( null !== $before && $o['created'] >= $before ) {
					continue;
				}
				foreach ( $vals as $v ) {
					if ( ( is_numeric( $v ) && (int) $v === $o['customer_id'] ) || ( ! is_numeric( $v ) && strtolower( (string) $v ) === strtolower( $o['billing_email'] ) ) ) {
						$out[] = $o['id'];
						break;
					}
				}
			}
			return array_slice( $out, 0, $args['limit'] );
		};
	}

	// --- MF-1 -------------------------------------------------------------

	public function test_mf1_repeat_customer_with_new_billing_email_is_not_first_order(): void {
		$GLOBALS['__credit_test_orders_query'] = self::store(
			array(
				array(
					'id'            => 100,
					'customer_id'   => 42,
					'billing_email' => 'old@x.com',
					'created'       => strtotime( '2026-10-15 00:00:00 UTC' ),
				),
			)
		);
		$order              = self::order( 200, 100.0, array( 100 ) );
		$order->customer_id = 42;
		$order->billing_email = 'old+2@x.com';

		$ctx = $this->handler()->ctx( $order );

		$this->assertFalse( ( $ctx['is_first_order'] )(), 'customer arg = ' . wp_json_encode( $GLOBALS['__credit_test_orders_args']['customer'] ) );
		$this->assertContains( 42, $GLOBALS['__credit_test_orders_args']['customer'] );
		$this->assertContains( 'old+2@x.com', $GLOBALS['__credit_test_orders_args']['customer'] );
	}

	public function test_mf1_customer_values_are_unique_and_include_account_email(): void {
		$order                = self::order( 200, 100.0, array( 100 ) );
		$order->customer_id   = 42;
		$order->billing_email = 'OLD@x.com ';

		( $this->handler()->ctx( $order )['is_first_order'] )();

		$this->assertSame( array( 42, 'old@x.com' ), $GLOBALS['__credit_test_orders_args']['customer'] );
	}

	public function test_mf1_guest_matches_billing_email_only(): void {
		$order                = self::order( 200, 100.0, array( 100 ) );
		$order->billing_email = 'Guest@X.com';

		$ctx = $this->handler()->ctx( $order );

		$this->assertTrue( ( $ctx['is_first_order'] )() );
		$this->assertSame( array( 'guest@x.com' ), $GLOBALS['__credit_test_orders_args']['customer'] );
	}

	public function test_mf1_no_identity_is_not_first_order(): void {
		$order                = self::order( 200, 100.0, array( 100 ) );
		$order->billing_email = '';

		$this->assertFalse( ( $this->handler()->ctx( $order )['is_first_order'] )() );
		$this->assertNull( $GLOBALS['__credit_test_orders_args'] );
	}

	// --- CI-34 ------------------------------------------------------------

	public function test_ci34_only_earlier_orders_disqualify(): void {
		$created = strtotime( '2026-11-01 00:00:00 UTC' );
		$GLOBALS['__credit_test_orders_query'] = self::store(
			array(
				array(
					'id'            => 201,
					'customer_id'   => 0,
					'billing_email' => 'new@x.com',
					'created'       => $created + 3600, // Placed later, already processing.
				),
			)
		);
		$order                = self::order( 200, 100.0, array( 100 ) );
		$order->billing_email = 'new@x.com';

		$this->assertTrue( ( $this->handler()->ctx( $order )['is_first_order'] )() );
		$this->assertSame( '<' . $created, $GLOBALS['__credit_test_orders_args']['date_created'] );
	}

	public function test_ci34_earlier_order_still_disqualifies(): void {
		$GLOBALS['__credit_test_orders_query'] = self::store(
			array(
				array(
					'id'            => 199,
					'customer_id'   => 0,
					'billing_email' => 'new@x.com',
					'created'       => strtotime( '2026-10-31 00:00:00 UTC' ),
				),
			)
		);
		$order                = self::order( 200, 100.0, array( 100 ) );
		$order->billing_email = 'new@x.com';

		$this->assertFalse( ( $this->handler()->ctx( $order )['is_first_order'] )() );
	}

	public function test_ci34_no_created_date_means_no_date_bound(): void {
		$order                = self::order( 200, 100.0, array( 100 ) );
		$order->billing_email = 'new@x.com';
		$order->date_created  = null;

		( $this->handler()->ctx( $order )['is_first_order'] )();

		$this->assertArrayNotHasKey( 'date_created', $GLOBALS['__credit_test_orders_args'] );
	}

	// --- MF-7 -------------------------------------------------------------

	public function test_mf7_partial_refund_before_earn_is_excluded_from_earn_basis(): void {
		// Two lines of 50 (total 100). Line B refunded (50) while processing, then completed.
		$order           = self::order( 901, 100.0, array( 50, 50 ) );
		$order->status   = 'completed';
		$order->customer_id = 42;
		$order->refunded = 50.0;

		$result = $this->handler()->maybe_earn( $order, Settings::get() );

		$this->assertNotNull( $result );
		$this->assertEquals( 5.0, (float) $result['row']->amount, 'earned credit on refunded amount' );
		$this->assertSame( '50.00', $order->get_meta( Earn_Handler::META_EARNED_REFUNDED_BASE ) );
	}

	public function test_mf7_no_refund_earns_full_basis_and_records_zero_base(): void {
		$order         = self::order( 902, 100.0, array( 50, 50 ) );
		$order->status = 'completed';
		$order->customer_id = 42;

		$result = $this->handler()->maybe_earn( $order, Settings::get() );

		$this->assertEquals( 10.0, (float) $result['row']->amount );
		$this->assertSame( 'earn:902', $result['row']->idem_key );
		$this->assertSame( '0.00', $order->get_meta( Earn_Handler::META_EARNED_REFUNDED_BASE ) );
	}

	// --- CI-4 -------------------------------------------------------------

	public function test_ci4_expiry_in_note_is_store_local_date(): void {
		$GLOBALS['__seo_options'][ Settings::OPTION ]['expiry_days'] = 30;
		$GLOBALS['__seo_options']['date_format']                     = 'Y-m-d H';
		$GLOBALS['__credit_test_tz_offset']                          = 12 * 3600;
		$order         = self::order( 903, 100.0, array( 100 ) );
		$order->status = 'completed';
		$order->customer_id = 42;

		$result = $this->handler()->maybe_earn( $order, Settings::get() );

		$expires = strtotime( $result['row']->expires_at . ' UTC' );
		$this->assertStringContainsString( ', expires ' . gmdate( 'Y-m-d H', $expires + 12 * 3600 ), end( $order->notes ) );
	}

	// --- Status gate: which hook earns (on_status / on_payment_complete) ----

	/** Account order of 100 (10% rule = 10 credit) placed after the enable date. */
	private static function account_order( int $id, string $status ): Credit_Test_Order {
		$order              = self::order( $id, 100.0, array( 100 ) );
		$order->status      = $status;
		$order->customer_id = 42;
		return $order;
	}

	private static function earn_on( string $status ): void {
		$GLOBALS['__seo_options'][ Settings::OPTION ]['earn_on_status'] = $status;
	}

	/**
	 * Fire a hook the way WooCommerce does: with the order id, resolved
	 * through wc_get_order() (bootstrap stub reads `__test_wc_order`).
	 */
	private function fire( string $method, Credit_Test_Order $order ): void {
		$GLOBALS['__test_wc_order'] = $order;
		try {
			$this->handler()->$method( $order->id );
		} finally {
			$GLOBALS['__test_wc_order'] = null;
		}
	}

	private function assert_earned_once( Credit_Test_Order $order, string $why ): void {
		$row = $this->ledger->find_by_idem( 'earn:' . $order->id );
		$this->assertNotNull( $row, $why );
		$this->assertEquals( 10.0, (float) $row->amount, $why );
		$this->assertCount( 1, $this->ledger->rows, $why );
		$this->assertSame( (int) $row->id, $order->get_meta( Earn_Handler::META_EARNED_ID ), $why );
	}

	private function assert_earned_nothing( Credit_Test_Order $order, string $why ): void {
		$this->assertCount( 0, $this->ledger->rows, $why );
		$this->assertSame( '', (string) $order->get_meta( Earn_Handler::META_EARNED ), $why );
		$this->assertSame( array(), $order->notes, $why );
	}

	public function test_gate_earn_on_completed_ignores_the_processing_hook(): void {
		$order = self::account_order( 910, 'processing' );

		$this->fire( 'on_status', $order );

		$this->assert_earned_nothing( $order, 'merchant chose completed: no credit before fulfilment' );
	}

	public function test_gate_earn_on_completed_earns_when_the_order_completes(): void {
		$order = self::account_order( 911, 'processing' );
		$this->fire( 'on_status', $order );
		$this->assert_earned_nothing( $order, 'still processing' );

		$order->status = 'completed';
		$this->fire( 'on_status', $order );

		$this->assert_earned_once( $order, 'completed hook earns' );
	}

	public function test_gate_earn_on_processing_earns_at_processing(): void {
		self::earn_on( 'processing' );
		$order = self::account_order( 912, 'processing' );

		$this->fire( 'on_status', $order );

		$this->assert_earned_once( $order, 'processing hook earns' );
	}

	public function test_gate_earn_on_processing_also_earns_an_order_that_goes_straight_to_completed(): void {
		self::earn_on( 'processing' );
		$order = self::account_order( 913, 'completed' ); // Never passed through processing.

		$this->fire( 'on_status', $order );

		$this->assert_earned_once( $order, 'completed counts when the setting is processing' );
	}

	public function test_gate_processing_then_completed_earns_only_once(): void {
		self::earn_on( 'processing' );
		$order = self::account_order( 914, 'processing' );

		$this->fire( 'on_payment_complete', $order );
		$this->fire( 'on_status', $order );
		$order->status = 'completed';
		$this->fire( 'on_status', $order );

		$this->assert_earned_once( $order, 'three hooks, one earn row' );
	}

	public function test_gate_other_statuses_never_earn_through_the_status_hook(): void {
		foreach ( array( 'completed', 'processing' ) as $setting ) {
			self::earn_on( $setting );
			foreach ( array( 'pending', 'on-hold', 'failed', 'cancelled', 'refunded' ) as $status ) {
				$order = self::account_order( 915, $status );
				$this->fire( 'on_status', $order );
				$this->assert_earned_nothing( $order, "setting {$setting}, status {$status}" );
			}
		}
	}

	public function test_gate_payment_complete_does_nothing_when_earning_on_completed(): void {
		foreach ( array( 'processing', 'completed' ) as $status ) {
			$order = self::account_order( 916, $status );

			$this->fire( 'on_payment_complete', $order );

			$this->assert_earned_nothing( $order, "payment complete, status {$status}: the completed hook earns, not this one" );
		}
	}

	public function test_gate_payment_complete_earns_when_earning_on_processing(): void {
		self::earn_on( 'processing' );
		$order = self::account_order( 917, 'processing' );

		$this->fire( 'on_payment_complete', $order );

		$this->assert_earned_once( $order, 'paid order earns' );
	}

	public function test_gate_hooks_ignore_an_id_that_is_not_an_order(): void {
		self::earn_on( 'processing' );
		$handler = $this->handler();

		$handler->on_status( 999 ); // wc_get_order() gives false.
		$handler->on_payment_complete( 999 );

		$this->assertCount( 0, $this->ledger->rows );
	}

	public function test_gate_guest_order_earns_nothing_through_either_hook(): void {
		self::earn_on( 'processing' );
		$order              = self::account_order( 918, 'processing' );
		$order->customer_id = 0;

		$this->fire( 'on_status', $order );
		$this->fire( 'on_payment_complete', $order );

		$this->assertCount( 0, $this->ledger->rows, 'guests never earn' );
		$this->assertSame( '', (string) $order->get_meta( Earn_Handler::META_EARNED ) );
		$this->assertSame( array( 'No rewards credit: guest order.' ), $order->notes, 'noted once' );
	}
}
