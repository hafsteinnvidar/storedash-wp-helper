<?php
/**
 * Block checkout: how the "use my rewards credit" checkbox becomes a fee on the
 * draft order (audit 2026-12-24 CI-17). In block checkout the fee is applied
 * when the order is submitted, so a regression here is silent: the box is
 * ticked and the full price is charged, or unticked and the credit is taken.
 *
 * Blocks_Checkout_Field calls WC() unqualified from its own namespace, so the
 * double below lives there and only takes over while a test switches it on.
 *
 * @package StoreDash\Tests\Credit
 */

namespace StoreDash\Credit\Checkout {

	if ( ! \function_exists( __NAMESPACE__ . '\WC' ) ) {
		function WC() {
			return $GLOBALS['__credit_blocks_bridge_wc'] ?? \WC();
		}
	}
}

namespace {

	use PHPUnit\Framework\TestCase;
	use StoreDash\Credit\Checkout\Blocks_Checkout_Field;
	use StoreDash\Credit\Engine\Credit_Request;
	use StoreDash\Credit\Engine\Spend_Handler;
	use StoreDash\Credit\Settings;

	require_once __DIR__ . '/Credit_Request_LifetimeTest.php'; // Credit_Test_Session, Memory_Ledger, GC doubles.
	require_once __DIR__ . '/Credit_ControllersTest.php';       // WP_REST_Request double.
	require_once __DIR__ . '/../../inc/Credit/Checkout/Blocks_Checkout_Field.php';

	/** Request that carries (or lacks) the additional checkout fields. */
	class Credit_Bridge_Request extends WP_REST_Request {
		private $bridge_params;
		public function __construct( array $params ) {
			$this->bridge_params = $params;
		}
		public function get_param( $key ) {
			return $this->bridge_params[ $key ] ?? null;
		}
	}

	/** Draft order whose fee lines can be replaced. */
	class Credit_Bridge_Order extends GC_Test_Order {
		public function remove_order_items( $type = null ) {
			if ( 'fee' === $type ) {
				$this->fees = array();
			}
		}
	}

	/** WC() with a cart that turns the session choice into a fee, and a checkout that copies cart fees. */
	class Credit_Bridge_WC {
		public $cart;
		public function __construct() {
			$this->cart = new class() {
				public $recalcs = 0;
				public $fees    = array();
				public function calculate_totals() {
					++$this->recalcs;
					$request    = Credit_Request::get();
					$this->fees = $request['apply'] ? array( -1.0 * (float) ( $request['amount'] ?? 1000 ) ) : array();
				}
			};
		}
		public function checkout() {
			return new class() {
				public function create_order_fee_lines( $order, $cart ) {
					foreach ( $cart->fees as $total ) {
						$order->fees[] = new GC_Test_Item( $total );
					}
				}
			};
		}
	}

	/**
	 * @covers \StoreDash\Credit\Checkout\Blocks_Checkout_Field
	 */
	class Blocks_Checkout_Field_BridgeTest extends TestCase {

		/** @var array Options before the test. */
		private $options_before = array();
		/** @var Blocks_Checkout_Field */
		private $field;
		/** @var Credit_Bridge_WC */
		private $wc;

		protected function setUp(): void {
			$this->options_before                         = $GLOBALS['__seo_options'];
			$GLOBALS['__seo_options'][ Settings::OPTION ] = array( 'enabled' => true );
			$GLOBALS['__test_wc_session']                 = new Credit_Test_Session();
			StoreDash_Helpers::$logs                      = array();

			$this->wc                             = new Credit_Bridge_WC();
			$GLOBALS['__credit_blocks_bridge_wc'] = $this->wc;

			$spend       = ( new ReflectionClass( Spend_Handler::class ) )->newInstanceWithoutConstructor();
			$this->field = new Blocks_Checkout_Field( $spend, new Memory_Ledger() );
		}

		protected function tearDown(): void {
			// resync_fees_from_cart() catches everything, so a broken double would only show here.
			$logs                     = StoreDash_Helpers::$logs;
			StoreDash_Helpers::$logs  = array();
			$GLOBALS['__seo_options'] = $this->options_before;
			unset( $GLOBALS['__credit_blocks_bridge_wc'], $GLOBALS['__test_wc_session'] );
			$this->assertSame( array(), $logs, 'nothing failed silently' );
		}

		/** Draft order of 5000 goods, with the credit fee it was built with (if any). */
		private function order( ?float $fee = null ): Credit_Bridge_Order {
			$order        = new Credit_Bridge_Order();
			$order->id    = 70;
			$order->lines = array( new GC_Test_Item( 5000 ) );
			if ( null !== $fee ) {
				$order->fees = array( new GC_Test_Item( $fee ) );
			}
			$order->calculate_totals( false );
			return $order;
		}

		/** Request with the checkbox value; null = the field is not in the request. */
		private function request( $value ): Credit_Bridge_Request {
			return new Credit_Bridge_Request(
				null === $value ? array() : array( 'additional_fields' => array( Blocks_Checkout_Field::FIELD_ID => $value ) )
			);
		}

		private function assert_outcome( Credit_Bridge_Order $order, bool $apply, ?string $amount, int $recalcs, array $fees, float $total, int $saves ): void {
			$this->assertSame(
				array(
					'apply'  => $apply,
					'amount' => $amount,
				),
				Credit_Request::get(),
				'session choice'
			);
			$this->assertSame( $recalcs, $this->wc->cart->recalcs, 'cart recalculations' );
			$this->assertSame(
				$fees,
				array_map(
					static function ( $fee ) {
						return $fee->get_total();
					},
					array_values( $order->fees )
				),
				'fee lines on the order'
			);
			$this->assertSame( $total, (float) $order->total );
			$this->assertSame( $saves, $order->saves );
		}

		public function test_a_request_without_the_field_changes_nothing(): void {
			Credit_Request::set( true, 300 );
			$order = $this->order( -300.0 );

			$this->field->on_checkout_update_order( $order, $this->request( null ) );

			$this->assert_outcome( $order, true, '300', 0, array( -300.0 ), 4700.0, 0 );
		}

		public function test_ticking_the_box_puts_the_credit_on_the_order(): void {
			$order = $this->order();

			$this->field->on_checkout_update_order( $order, $this->request( true ) );

			$this->assert_outcome( $order, true, null, 1, array( -1000.0 ), 4000.0, 1 );
		}

		public function test_ticked_and_already_applied_in_full_is_left_alone(): void {
			Credit_Request::set( true, null );
			$order = $this->order( -1000.0 );

			$this->field->on_checkout_update_order( $order, $this->request( true ) );

			$this->assert_outcome( $order, true, null, 0, array( -1000.0 ), 4000.0, 0 );
		}

		public function test_ticked_over_a_stored_partial_amount_uses_the_full_credit(): void {
			Credit_Request::set( true, 300 );
			$order = $this->order( -300.0 );

			$this->field->on_checkout_update_order( $order, $this->request( true ) );

			$this->assert_outcome( $order, true, null, 1, array( -1000.0 ), 4000.0, 1 );
		}

		public function test_unticking_takes_the_credit_off_the_order(): void {
			Credit_Request::set( true, null );
			$order = $this->order( -1000.0 );

			$this->field->on_checkout_update_order( $order, $this->request( false ) );

			$this->assert_outcome( $order, false, null, 1, array(), 5000.0, 1 );
		}

		public function test_nothing_happens_while_rewards_credit_is_off(): void {
			$GLOBALS['__seo_options'][ Settings::OPTION ] = array( 'enabled' => false );
			$order                                        = $this->order();

			$this->field->on_checkout_update_order( $order, $this->request( true ) );
			$this->field->on_cart_update_customer( null, $this->request( true ) );

			$this->assert_outcome( $order, false, null, 0, array(), 5000.0, 0 );
		}

		public function test_a_store_that_sends_the_field_early_sets_the_choice(): void {
			$this->field->on_cart_update_customer( null, $this->request( null ) );
			$this->assertFalse( Credit_Request::get()['apply'], 'field absent' );

			$this->field->on_cart_update_customer( null, $this->request( true ) );
			$this->assertTrue( Credit_Request::get()['apply'] );

			$this->field->on_cart_update_customer( null, $this->request( null ) );
			$this->assertTrue( Credit_Request::get()['apply'], 'field absent: the choice stays' );

			$this->field->on_cart_update_customer( null, $this->request( false ) );
			$this->assertFalse( Credit_Request::get()['apply'] );
		}
	}
}
