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
}
