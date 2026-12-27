<?php
/**
 * Block checkout "use my rewards credit" checkbox label (audit 2026-12-07 CI-4).
 *
 * WooCommerce hands an Additional Checkout Field label to the Checkout block
 * as a plain string and the block renders it as text, so the HTML entities
 * wc_price() emits (`&nbsp;` for the left_space / right_space currency
 * positions, entity currency symbols such as `&#36;` and `&euro;`) used to
 * show up literally. The label must be plain text: entities decoded, never
 * any markup.
 *
 * Blocks_Checkout_Field calls wc_price(), function_exists() and
 * woocommerce_register_additional_checkout_field() unqualified from inside
 * the StoreDash\Credit\Checkout namespace, so the doubles below live in that
 * namespace (no global stub another suite could trip over) and only take over
 * while a test switches them on.
 *
 * @package StoreDash\Tests\Credit
 */

namespace StoreDash\Credit\Checkout {

	if ( ! function_exists( __NAMESPACE__ . '\wc_price' ) ) {
		function wc_price( $price, $args = array() ) {
			if ( isset( $GLOBALS['__credit_blocks_field_wc_price'] ) ) {
				return call_user_func( $GLOBALS['__credit_blocks_field_wc_price'], $price );
			}
			return \wc_price( $price );
		}
	}

	if ( ! function_exists( __NAMESPACE__ . '\function_exists' ) ) {
		function function_exists( $name ) {
			if ( 'woocommerce_register_additional_checkout_field' === $name && isset( $GLOBALS['__credit_blocks_field_registered'] ) ) {
				return true;
			}
			return \function_exists( $name );
		}
	}

	if ( ! function_exists( __NAMESPACE__ . '\woocommerce_register_additional_checkout_field' ) ) {
		function woocommerce_register_additional_checkout_field( $options ) {
			$GLOBALS['__credit_blocks_field_registered'][] = $options;
		}
	}
}

namespace {

	use PHPUnit\Framework\TestCase;
	use StoreDash\Credit\Checkout\Blocks_Checkout_Field;
	use StoreDash\Credit\Engine\Spend_Handler;
	use StoreDash\Credit\Settings;

	require_once __DIR__ . '/credit-engine-stubs.php';
	require_once __DIR__ . '/../../inc/Credit/Checkout/Blocks_Checkout_Field.php';

	/**
	 * @covers \StoreDash\Credit\Checkout\Blocks_Checkout_Field::register_field
	 */
	class Blocks_Checkout_Field_LabelTest extends TestCase {

		const USER_ID = 5;

		/** @var array Options before the test. */
		private $options_before = array();

		protected function setUp(): void {
			$this->options_before                         = $GLOBALS['__seo_options'];
			$GLOBALS['__seo_options'][ Settings::OPTION ] = array( 'enabled' => true );
			$GLOBALS['__credit_blocks_field_registered']  = array();
			$this->act_as( self::USER_ID );
		}

		protected function tearDown(): void {
			$GLOBALS['__seo_options'] = $this->options_before;
			unset( $GLOBALS['__credit_blocks_field_wc_price'], $GLOBALS['__credit_blocks_field_registered'], $GLOBALS['__credit_test_user_id'] );
			if ( class_exists( 'DK_Test_WP' ) ) {
				DK_Test_WP::$user_id = 0;
			}
		}

		/**
		 * Same seam as Accounts_Only_CreditTest::act_as(): declared at run time
		 * so another suite's stub keeps winning in a full run.
		 */
		private function act_as( int $id ): void {
			if ( ! function_exists( 'get_current_user_id' ) ) {
				function get_current_user_id() {
					return (int) ( $GLOBALS['__credit_test_user_id'] ?? 0 );
				}
			}
			if ( ! function_exists( 'is_user_logged_in' ) ) {
				function is_user_logged_in() {
					return get_current_user_id() > 0;
				}
			}
			$GLOBALS['__credit_test_user_id'] = $id;
			if ( class_exists( 'DK_Test_WP' ) ) {
				DK_Test_WP::$user_id = $id;
			}
		}

		/** Register the field for a shopper holding `$balance`, priced by `$wc_price`. */
		private function registered_label( float $balance, callable $wc_price ): string {
			$GLOBALS['__credit_blocks_field_wc_price'] = $wc_price;

			$ledger = new Memory_Ledger();
			$ledger->add_credit(
				array(
					'customer_key' => 'shopper@example.com',
					'user_id'      => self::USER_ID,
					'idem_key'     => 'grant:1',
					'amount'       => $balance,
				)
			);
			$spend = ( new ReflectionClass( Spend_Handler::class ) )->newInstanceWithoutConstructor();

			( new Blocks_Checkout_Field( $spend, $ledger ) )->register_field();

			$this->assertCount( 1, $GLOBALS['__credit_blocks_field_registered'], 'the checkbox is registered once' );
			$field = $GLOBALS['__credit_blocks_field_registered'][0];
			$this->assertSame( Blocks_Checkout_Field::FIELD_ID, $field['id'] );
			$this->assertSame( 'order', $field['location'] );
			$this->assertSame( 'checkbox', $field['type'] );
			$this->assertFalse( $field['required'] );
			$this->assertFalse( $field['show_in_order_confirmation'], 'a checkout prompt, not order information (audit 2026-12-24 CI-6)' );

			return (string) $field['label'];
		}

		public function test_non_breaking_space_between_amount_and_symbol_is_decoded(): void {
			// right_space currency position, the way wc_price() really prints it.
			$label = $this->registered_label(
				1250.0,
				static function () {
					return '<span class="woocommerce-Price-amount amount"><bdi>1.250&nbsp;<span class="woocommerce-Price-currencySymbol" translate="no" dir="auto">kr.</span></bdi></span>';
				}
			);

			$this->assertSame( "Use my rewards credit (available: 1.250\u{00A0}kr.)", $label );
		}

		public function test_entity_currency_symbols_are_decoded(): void {
			$label = $this->registered_label(
				12.5,
				static function () {
					return '<span class="woocommerce-Price-amount amount"><bdi><span class="woocommerce-Price-currencySymbol" translate="no" dir="auto">&#36;</span>12.50</bdi></span>';
				}
			);
			$this->assertSame( 'Use my rewards credit (available: $12.50)', $label );

			$GLOBALS['__credit_blocks_field_registered'] = array();
			$label                                       = $this->registered_label(
				12.5,
				static function () {
					return '<span class="woocommerce-Price-amount amount"><bdi>12,50&nbsp;<span class="woocommerce-Price-currencySymbol" translate="no" dir="auto">&euro;</span></bdi></span>';
				}
			);
			$this->assertSame( "Use my rewards credit (available: 12,50\u{00A0}\u{20AC})", $label );
		}

		public function test_label_never_carries_markup_even_when_entities_encode_a_tag(): void {
			// A filtered currency symbol that hides markup behind entities.
			$label = $this->registered_label(
				12.5,
				static function () {
					return '<span class="woocommerce-Price-amount amount"><bdi><span class="woocommerce-Price-currencySymbol">&lt;img src=x onerror=alert(1)&gt;</span>12.50</bdi></span>';
				}
			);

			$this->assertStringNotContainsString( '<', $label );
			$this->assertStringNotContainsString( '>', $label );
			$this->assertSame( 'Use my rewards credit (available: 12.50)', $label );
		}

		public function test_plain_price_is_unchanged(): void {
			$label = $this->registered_label(
				1250.0,
				static function () {
					return '<span class="woocommerce-Price-amount amount"><bdi>1.250<span class="woocommerce-Price-currencySymbol">kr.</span></bdi></span>';
				}
			);

			$this->assertSame( 'Use my rewards credit (available: 1.250kr.)', $label );
		}
	}
}
