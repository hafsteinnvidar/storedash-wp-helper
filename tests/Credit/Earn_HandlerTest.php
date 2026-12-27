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
use StoreDash\Credit\Engine\Spend_Handler;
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
			$GLOBALS['__credit_test_ancestors'],
			$GLOBALS['sd_test_user_lookup']
		);
	}

	private function handler(): Credit_Test_Earn_Handler {
		return new Credit_Test_Earn_Handler( $this->ledger, new Credit_Test_Rules( array( self::rule() ) ), new Credit_Test_Eligibility() );
	}

	private function handler_with( array $rules, Credit_Test_Eligibility $eligibility ): Credit_Test_Earn_Handler {
		return new Credit_Test_Earn_Handler( $this->ledger, new Credit_Test_Rules( $rules ), $eligibility );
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
		// Account email (user 42 = Old@X.com) differs from the billing email: both are matched.
		$order                = self::order( 200, 100.0, array( 100 ) );
		$order->customer_id   = 42;
		$order->billing_email = 'New@X.com ';

		( $this->handler()->ctx( $order )['is_first_order'] )();

		$this->assertSame( array( 42, 'old@x.com', 'new@x.com' ), $GLOBALS['__credit_test_orders_args']['customer'] );

		// Same address twice (different case / spacing) is sent once.
		$order->billing_email = 'OLD@x.com ';

		( $this->handler()->ctx( $order )['is_first_order'] )();

		$this->assertSame( array( 42, 'old@x.com' ), $GLOBALS['__credit_test_orders_args']['customer'] );
	}

	public function test_mf1_earlier_guest_order_under_the_account_email_is_not_first_order(): void {
		// The only earlier order is a GUEST order placed with the account's email.
		// The new account order uses another billing email, so neither the id
		// nor the billing email finds it: only the account email does.
		$GLOBALS['__credit_test_orders_query'] = self::store(
			array(
				array(
					'id'            => 100,
					'customer_id'   => 0,
					'billing_email' => 'old@x.com',
					'created'       => strtotime( '2026-10-15 00:00:00 UTC' ),
				),
			)
		);
		$order                = self::order( 200, 100.0, array( 100 ) );
		$order->customer_id   = 42;
		$order->billing_email = 'new@x.com';

		$ctx = $this->handler()->ctx( $order );

		$this->assertFalse( ( $ctx['is_first_order'] )(), 'customer arg = ' . wp_json_encode( $GLOBALS['__credit_test_orders_args']['customer'] ) );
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

	/** @return array[] refunded before the earn, expected amount */
	public function fixed_rule_refund_cases(): array {
		return array(
			'nothing refunded' => array( 0.0, 1000.0 ),
			'half refunded'    => array( 5000.0, 500.0 ),
			'90% refunded'     => array( 9000.0, 100.0 ),
			'all refunded'     => array( 10000.0, null ),
		);
	}

	/** @dataProvider fixed_rule_refund_cases */
	public function test_ci8_fixed_rule_earns_only_for_the_unrefunded_part( float $refunded, ?float $expected ): void {
		$rule               = self::rule(
			array(
				'kind'  => 'fixed',
				'value' => 1000,
			)
		);
		$order              = self::order( 903, 10000.0, array( 10000 ) );
		$order->status      = 'completed';
		$order->customer_id = 42;
		$order->refunded    = $refunded;

		$result = $this->handler_with( array( $rule ), new Credit_Test_Eligibility() )->maybe_earn( $order, Settings::get() );

		if ( null === $expected ) {
			$this->assertNull( $result );
			return;
		}
		$this->assertEquals( $expected, (float) $result['row']->amount );
		$this->assertSame( 1000, $rule['value'], 'the rule itself is untouched' );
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

	// --- Rule category / brand context (audit 2026-12-14 CI-8) ---------------

	/** Base 10% rule plus a 20% rule (higher priority) with the given conditions. */
	private static function scoped_rules( array $conditions ): array {
		return array(
			self::rule(),
			self::rule(
				array(
					'supabase_id' => 'r-scoped',
					'name'        => '20%',
					'priority'    => 10,
					'value'       => 20,
					'conditions'  => $conditions,
				)
			),
		);
	}

	/** Order 950 of 100 with one line for the product. */
	private static function product_order( WC_Product $product ): Credit_Test_Order {
		$order        = self::order( 950, 100.0, array() );
		$order->lines = array( new Credit_Test_Line( 100.0, 0.0, $product ) );
		return $order;
	}

	/** Variation 21 of product 20. */
	private static function variation(): WC_Product {
		$variation            = new WC_Product( 21 );
		$variation->parent_id = 20;
		return $variation;
	}

	public function test_ci8_rule_on_a_parent_category_matches_a_variation_filed_under_a_child(): void {
		// Product 20 is in "Shirts" (255), a child of "Clothing" (223). The rule targets Clothing.
		$GLOBALS['__test_hierarchical_taxonomies'] = array( 'product_cat' );
		$GLOBALS['__credit_test_ancestors']        = array( 'product_cat' => array( 255 => array( 223 ) ) );
		$eligibility                               = new Credit_Test_Eligibility();
		$eligibility->terms                        = array( 20 => array( 'product_cat' => array( 255 ) ) );
		$handler                                   = $this->handler_with( self::scoped_rules( array( 'category_ids' => array( 223 ) ) ), $eligibility );
		$order                                     = self::product_order( self::variation() );

		$this->assertSame( array( 255, 223 ), $handler->ctx( $order )['category_ids'], 'terms of the PARENT product + their ancestors' );

		$calc = $handler->calculate( $order, Settings::get() );

		$this->assertSame( 'r-scoped', $calc['rule']['supabase_id'] );
		$this->assertEquals( 20.0, $calc['amount'] );
	}

	public function test_ci8_rule_on_a_category_does_not_match_a_product_outside_it(): void {
		$GLOBALS['__test_hierarchical_taxonomies'] = array( 'product_cat' );
		$GLOBALS['__credit_test_ancestors']        = array(
			'product_cat' => array(
				255 => array( 223 ),
				300 => array( 299 ),
			),
		);
		$eligibility                               = new Credit_Test_Eligibility();
		$eligibility->terms                        = array(
			20 => array( 'product_cat' => array( 255 ) ),
			30 => array( 'product_cat' => array( 300 ) ),
		);
		$handler                                   = $this->handler_with( self::scoped_rules( array( 'category_ids' => array( 223 ) ) ), $eligibility );
		$order                                     = self::product_order( new WC_Product( 30 ) );

		$this->assertSame( array( 300, 299 ), $handler->ctx( $order )['category_ids'] );

		$calc = $handler->calculate( $order, Settings::get() );

		$this->assertSame( 'r1', $calc['rule']['supabase_id'], 'falls to the base rule' );
		$this->assertEquals( 10.0, $calc['amount'] );
	}

	public function test_ci8_terms_come_from_the_parent_product_not_the_variation(): void {
		// Terms filed under the variation id itself are never read (WooCommerce keeps them on the parent).
		$GLOBALS['__test_hierarchical_taxonomies'] = array( 'product_cat' );
		$eligibility                               = new Credit_Test_Eligibility();
		$eligibility->terms                        = array( 21 => array( 'product_cat' => array( 223 ) ) );
		$handler                                   = $this->handler_with( self::scoped_rules( array( 'category_ids' => array( 223 ) ) ), $eligibility );
		$order                                     = self::product_order( self::variation() );

		$this->assertSame( array(), $handler->ctx( $order )['category_ids'] );
		$this->assertSame( 'r1', $handler->calculate( $order, Settings::get() )['rule']['supabase_id'] );
	}

	public function test_ci8_brand_rule_matches_the_parent_products_brand_without_ancestors(): void {
		// product_brand is flat in this setup: ancestors are not looked up for it.
		$GLOBALS['__test_hierarchical_taxonomies'] = array( 'product_cat' );
		$GLOBALS['__credit_test_ancestors']        = array( 'product_brand' => array( 7 => array( 6 ) ) );
		$eligibility                               = new Credit_Test_Eligibility();
		$eligibility->terms                        = array( 20 => array( 'product_brand' => array( 7 ) ) );
		$order                                     = self::product_order( self::variation() );

		$on_brand = $this->handler_with( self::scoped_rules( array( 'brand_ids' => array( 7 ) ) ), $eligibility );
		$this->assertSame( array( 7 ), $on_brand->ctx( $order )['brand_ids'] );
		$this->assertSame( 'r-scoped', $on_brand->calculate( $order, Settings::get() )['rule']['supabase_id'] );

		$on_other = $this->handler_with( self::scoped_rules( array( 'brand_ids' => array( 6 ) ) ), $eligibility );
		$this->assertSame( 'r1', $on_other->calculate( $order, Settings::get() )['rule']['supabase_id'] );
	}

	public function test_ci8_terms_of_all_lines_are_merged_once(): void {
		$GLOBALS['__test_hierarchical_taxonomies'] = array( 'product_cat' );
		$GLOBALS['__credit_test_ancestors']        = array(
			'product_cat' => array(
				255 => array( 223 ),
				256 => array( 223 ),
			),
		);
		$eligibility                               = new Credit_Test_Eligibility();
		$eligibility->terms                        = array(
			20 => array( 'product_cat' => array( 255 ) ),
			30 => array( 'product_cat' => array( 256, 255 ) ),
		);
		$order                                     = self::order( 951, 200.0, array() );
		$order->lines                              = array(
			new Credit_Test_Line( 100.0, 0.0, self::variation() ),
			new Credit_Test_Line( 100.0, 0.0, new WC_Product( 30 ) ),
			new Credit_Test_Line( 0.0, 0.0, null ), // Deleted product: no terms.
		);

		$ctx = $this->handler_with( array( self::rule() ), $eligibility )->ctx( $order );

		$this->assertSame( array( 255, 256, 223 ), $ctx['category_ids'] );
		$this->assertSame( array(), $ctx['brand_ids'] );
	}

	// --- Credit split over what it could pay for (audit 2026-12-14 CI-3) -----

	/**
	 * Order 960: gift card (product 8, 12,400, no VAT) + T-shirt (product 7,
	 * 10,000 ex tax = 12,400 gross), `$credit` of it paid with rewards credit.
	 */
	private static function gift_card_order( float $credit ): Credit_Test_Order {
		$order        = self::order( 960, 24800.0 - $credit, array() );
		$order->lines = array(
			new Credit_Test_Line( 12400.0, 0.0, new WC_Product( 8 ) ),
			new Credit_Test_Line( 10000.0, 2400.0, new WC_Product( 7 ) ),
		);
		$order->update_meta_data( Spend_Handler::META_APPLIED, (string) $credit );
		return $order;
	}

	private static function gift_card_eligibility(): Credit_Test_Eligibility {
		$eligibility                = new Credit_Test_Eligibility();
		$eligibility->gift_card_ids = array( 8 );
		return $eligibility;
	}

	public function test_ci3_credit_that_paid_for_a_gift_card_does_not_come_off_the_product(): void {
		$handler = $this->handler_with( array( self::rule() ), self::gift_card_eligibility() );
		$order   = self::gift_card_order( 12400.0 );

		$ctx = $handler->ctx( $order );
		$this->assertSame( array( true, true ), array_column( $ctx['lines'], 'spendable' ) );
		$this->assertSame( array( true, false ), array_column( $ctx['lines'], 'excluded' ), 'the gift card never earns' );
		$this->assertSame( 0.0, $ctx['spend_extra'] );

		// Half of the credit is on the T-shirt: 6,200 gross = 5,000 ex tax → basis 5,000, 10% = 500.
		$calc = $handler->calculate( $order, Settings::get() );
		$this->assertNotNull( $calc, 'earned nothing: all 12,400 credit came off the T-shirt' );
		$this->assertEquals( 500.0, $calc['amount'] );
	}

	public function test_ci3_whole_order_paid_with_credit_earns_nothing(): void {
		$handler = $this->handler_with( array( self::rule() ), self::gift_card_eligibility() );

		$this->assertNull( $handler->calculate( self::gift_card_order( 24800.0 ), Settings::get() ) );
	}

	public function test_ci3_gift_card_credit_cannot_pay_for_takes_none_of_it(): void {
		$GLOBALS['__seo_options'][ Settings::OPTION ]['spend_on_gift_cards'] = false;
		$handler = $this->handler_with( array( self::rule() ), self::gift_card_eligibility() );
		$order   = self::gift_card_order( 6200.0 );

		$this->assertSame( array( false, true ), array_column( $handler->ctx( $order )['lines'], 'spendable' ) );
		// All 6,200 is on the T-shirt: 5,000 ex tax off → basis 5,000.
		$this->assertEquals( 500.0, $handler->calculate( $order, Settings::get() )['amount'] );
	}

	public function test_ci3_sale_line_follows_spend_on_sale_items(): void {
		$eligibility           = new Credit_Test_Eligibility();
		$eligibility->sale_ids = array( 8 );
		$handler               = $this->handler_with( array( self::rule() ), $eligibility );
		$order                 = self::gift_card_order( 6200.0 ); // Product 8 is a sale item here.

		$this->assertSame( array( false, true ), array_column( $handler->ctx( $order )['lines'], 'spendable' ) );
		$this->assertEquals( 500.0, $handler->calculate( $order, Settings::get() )['amount'], 'credit cannot pay for sale items: all of it is on the T-shirt' );

		$GLOBALS['__seo_options'][ Settings::OPTION ]['spend_on_sale_items'] = true;

		$this->assertSame( array( true, true ), array_column( $handler->ctx( $order )['lines'], 'spendable' ) );
		// Half of 6,200 is on the T-shirt: 3,100 gross = 2,500 ex tax → basis 7,500.
		$this->assertEquals( 750.0, $handler->calculate( $order, Settings::get() )['amount'] );
	}

	public function test_ci3_shipping_takes_its_share_only_when_credit_covers_shipping(): void {
		// T-shirt 12,400 gross + shipping 1,240 gross, 6,820 paid with credit.
		$order                 = self::order( 961, 6820.0, array() );
		$order->lines          = array( new Credit_Test_Line( 10000.0, 2400.0, new WC_Product( 7 ) ) );
		$order->shipping_total = 1000.0;
		$order->shipping_tax   = 240.0;
		$order->update_meta_data( Spend_Handler::META_APPLIED, '6820' );

		// Off (default): all 6,820 is on the T-shirt = 5,500 ex tax → basis 4,500.
		$this->assertSame( 0.0, $this->handler()->ctx( $order )['spend_extra'] );
		$this->assertEquals( 450.0, $this->handler()->calculate( $order, Settings::get() )['amount'] );

		$GLOBALS['__seo_options'][ Settings::OPTION ]['spend_covers_shipping'] = true;

		// On: 6,820 × 12,400 ÷ 13,640 = 6,200 on the T-shirt = 5,000 ex tax → basis 5,000.
		$this->assertSame( 1240.0, $this->handler()->ctx( $order )['spend_extra'] );
		$this->assertEquals( 500.0, $this->handler()->calculate( $order, Settings::get() )['amount'] );
	}

	public function test_ci3_single_product_order_earns_on_the_cash_half_as_before(): void {
		$order        = self::order( 962, 6200.0, array() );
		$order->lines = array( new Credit_Test_Line( 10000.0, 2400.0, new WC_Product( 7 ) ) );
		$order->update_meta_data( Spend_Handler::META_APPLIED, '6200' );

		$this->assertEquals( 500.0, $this->handler()->calculate( $order, Settings::get() )['amount'] );
	}

	public function test_ci3_lines_are_marked_only_when_credit_was_spent_and_must_not_earn(): void {
		$handler = $this->handler_with( array( self::rule() ), self::gift_card_eligibility() );

		$no_credit = self::gift_card_order( 0.0 );
		$ctx       = $handler->ctx( $no_credit );
		$this->assertArrayNotHasKey( 'spendable', $ctx['lines'][0] );
		$this->assertSame( 0.0, $ctx['spend_extra'] );
		$this->assertEquals( 1000.0, $handler->calculate( $no_credit, Settings::get() )['amount'] );

		$GLOBALS['__seo_options'][ Settings::OPTION ]['earn_on_credit_paid_part'] = true;
		$order = self::gift_card_order( 12400.0 );
		$this->assertArrayNotHasKey( 'spendable', $handler->ctx( $order )['lines'][0] );
		$this->assertEquals( 1000.0, $handler->calculate( $order, Settings::get() )['amount'], 'credit-paid part earns too' );
	}

	public function test_ci3_line_whose_product_is_gone_is_not_spendable(): void {
		$order        = self::gift_card_order( 6200.0 );
		$order->lines = array(
			new Credit_Test_Line( 12400.0, 0.0, null ),
			new Credit_Test_Line( 10000.0, 2400.0, new WC_Product( 7 ) ),
		);

		$this->assertSame( array( false, true ), array_column( $this->handler()->ctx( $order )['lines'], 'spendable' ) );
		$this->assertEquals( 500.0, $this->handler()->calculate( $order, Settings::get() )['amount'] );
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
