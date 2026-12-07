<?php
/**
 * A stored sale price is only a merchant sale while it is LIVE.
 *
 * WooCommerce keeps `_sale_price` on a product whose scheduled sale has not
 * started yet, and (since the scheduled-sale rework) also after it has ended —
 * only `_price` goes back to regular, and `is_on_sale()` is false. The engine
 * used to treat any non-empty sale price as the live no-discount price, so a
 * rule was silently dropped (capped at the dead sale), stacked on the dead
 * sale, skipped by `disable_on_sale`, or a line was restored to the dead price.
 *
 * Every site that asks "what does this product cost without our discount?" must
 * go through the one shared predicate (Trait_Sale_Check::active_sale_price).
 *
 * @package StoreDash\Tests\Discounts
 */

namespace {
	// Output-escaping stubs for the tier-table render (guarded: other suites
	// define their own).
	if ( ! function_exists( 'esc_html' ) ) {
		function esc_html( $text ) {
			return (string) $text;
		}
	}
	if ( ! function_exists( 'esc_html_e' ) ) {
		function esc_html_e( $text, $domain = 'default' ) {
			echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
	}
	if ( ! function_exists( 'wp_kses_post' ) ) {
		function wp_kses_post( $html ) {
			return (string) $html;
		}
	}
}

namespace StoreDash\Tests\Discounts {

	use PHPUnit\Framework\TestCase;
	use ReflectionClass;
	use StoreDash\Discounts\Engine\Bogo_Discount_Rule;
	use StoreDash\Discounts\Engine\Cart_Discount_Orchestrator;
	use StoreDash\Discounts\Engine\Discount_Matcher;
	use StoreDash\Discounts\Engine\Discount_Priority_Resolver;
	use StoreDash\Discounts\Engine\Discount_Resolver;
	use StoreDash\Discounts\Engine\Quantity_Discount_Rule;
	use WC_Product;

	require_once __DIR__ . '/../../inc/Discounts/Engine/Bogo_Discount_Rule.php';
	require_once __DIR__ . '/../../inc/Discounts/Engine/Quantity_Discount_Rule.php';
	require_once __DIR__ . '/wc-number-format-doubles.php';

	/**
	 * Product carrying a sale schedule, shaped like WC_Product: the date getters
	 * return a DateTime (WC_DateTime extends it) or null.
	 */
	final class Scheduled_Sale_Product extends WC_Product {

		/** @var \DateTime|null */
		public $sale_from = null;
		/** @var \DateTime|null */
		public $sale_to = null;

		public function get_date_on_sale_from( $context = 'view' ) {
			return $this->sale_from;
		}

		public function get_date_on_sale_to( $context = 'view' ) {
			return $this->sale_to;
		}
	}

	/** Matcher double: every rule structurally matches. */
	final class Inactive_Sale_Fake_Matcher {
		public function discount_applies_to_product( $discount, $product ) {
			return true;
		}
	}

	/** DB-handler double returning a fixed active-discount list. */
	final class Inactive_Sale_Fake_DB {
		/** @var array */
		public $discounts = array();

		public function get_active_discounts( $rule_type = null ) {
			return $this->discounts;
		}
	}

	/** Real matcher without its $wpdb-backed constructor. */
	final class Inactive_Sale_Real_Matcher extends Discount_Matcher {
		public function __construct() {} // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedFunction
	}

	/** Resolver double: no winner for any line. */
	final class Inactive_Sale_No_Winner_Resolver {
		public function resolve( $product, $quantity = 1, $context = 'display', $cart_item_key = null ) {
			return null;
		}

		public function clear_cache() {}
	}

	/** BOGO engine double (never reached when nothing wins). */
	final class Inactive_Sale_Noop_Bogo {
		public function apply_bogo_line( $cart, $cart_item_key, $cart_item, $result ) {}
	}

	/**
	 * @covers \StoreDash\Discounts\Engine\Trait_Sale_Check
	 * @covers \StoreDash\Discounts\Engine\Discount_Resolver
	 * @covers \StoreDash\Discounts\Engine\Discount_Priority_Resolver
	 * @covers \StoreDash\Discounts\Engine\Cart_Discount_Orchestrator
	 * @covers \StoreDash\Discounts\Engine\Bogo_Discount_Rule
	 * @covers \StoreDash\Discounts\Engine\Quantity_Discount_Rule
	 */
	class Inactive_Merchant_SaleTest extends TestCase {

		protected function tearDown(): void {
			$GLOBALS['__test_wc_cart']        = null;
			$GLOBALS['__test_price_decimals'] = 2;
			parent::tearDown();
		}

		private function rule( array $overrides = array() ) {
			return (object) array_merge(
				array(
					'id'                     => 1,
					'rule_type'              => 'store_wide',
					'discount_type'          => 'percentage',
					'amount'                 => '10.00',
					'priority'               => 10,
					'rule_config'            => null,
					'target_ids'             => '',
					'exclude_ids'            => '',
					'conditions'             => '{}',
					'disable_on_sale'        => '0',
					'disable_lower_priority' => '0',
					'disable_with_coupons'   => '0',
					'apply_to_sale_price'    => '0',
				),
				$overrides
			);
		}

		private function resolver( array $rules ) {
			$db            = new Inactive_Sale_Fake_DB();
			$db->discounts = $rules;
			return new Discount_Resolver( new Inactive_Sale_Fake_Matcher(), $db );
		}

		/**
		 * Regular 1000 with a stored sale price of 800 and the given window.
		 *
		 * @param string|null $from     strtotime()-style start, or null for none.
		 * @param string|null $to       strtotime()-style end, or null for none.
		 * @param bool        $price_is_sale Whether WooCommerce is charging the sale price.
		 */
		private function product( $from, $to, $price_is_sale, $id = 101 ) {
			$product                = new Scheduled_Sale_Product( $id );
			$product->regular_price = '1000';
			$product->sale_price    = '800';
			$product->price         = $price_is_sale ? '800' : '1000';
			$product->sale_from     = null !== $from ? new \DateTime( $from ) : null;
			$product->sale_to       = null !== $to ? new \DateTime( $to ) : null;
			return $product;
		}

		/** Sale ended yesterday: WooCommerce charges 1000, the 800 is stale. */
		private function expired() {
			return $this->product( '-30 days', '-1 day', false );
		}

		/** Sale starts next week: WooCommerce charges 1000 until then. */
		private function upcoming() {
			return $this->product( '+7 days', '+14 days', false );
		}

		/** Sale running right now. */
		private function running() {
			return $this->product( '-1 day', '+1 day', true );
		}

		/** Inactive-sale products, keyed for data providers. */
		public function inactive_products() {
			return array(
				'sale ended'           => array( 'expired' ),
				'sale not started yet' => array( 'upcoming' ),
			);
		}

		/**
		 * @dataProvider inactive_products
		 */
		public function test_default_rule_is_not_swallowed_by_a_dead_sale_price( $which ) {
			$win = $this->resolver( array( $this->rule() ) )->resolve( $this->$which() );

			$this->assertNotNull( $win, '10% rule silently dropped: engine capped it at the inactive sale price' );
			$this->assertSame( 900.0, $win->unit_price );
			$this->assertSame( 1000.0, $win->base_price );
		}

		/**
		 * @dataProvider inactive_products
		 */
		public function test_apply_to_sale_price_does_not_stack_on_a_dead_sale_price( $which ) {
			$win = $this->resolver( array( $this->rule( array( 'apply_to_sale_price' => '1' ) ) ) )->resolve( $this->$which() );

			$this->assertNotNull( $win );
			$this->assertSame( 900.0, $win->unit_price );
		}

		/**
		 * @dataProvider inactive_products
		 */
		public function test_disable_on_sale_does_not_skip_a_product_that_is_not_on_sale( $which ) {
			$rule = $this->rule( array( 'disable_on_sale' => '1' ) );

			$this->assertNotNull( $this->resolver( array( $rule ) )->resolve( $this->$which() ) );
			// Same answer from the structural matcher (Trait_Sale_Check).
			$this->assertTrue( ( new Inactive_Sale_Real_Matcher() )->discount_applies_to_product( $rule, $this->$which() ) );
		}

		public function test_a_running_scheduled_sale_is_still_the_live_price() {
			// Regular-basis 10% (900) does not beat the live 800 sale → no winner.
			$this->assertNull( $this->resolver( array( $this->rule() ) )->resolve( $this->running() ) );

			// Sale-basis 10%: 800 → 720.
			$win = $this->resolver( array( $this->rule( array( 'apply_to_sale_price' => '1' ) ) ) )->resolve( $this->running() );
			$this->assertSame( 720.0, $win->unit_price );
			$this->assertSame( 800.0, $win->base_price );

			// disable_on_sale still skips it, in the resolver and in the matcher.
			$rule = $this->rule( array( 'disable_on_sale' => '1', 'apply_to_sale_price' => '1' ) );
			$this->assertNull( $this->resolver( array( $rule ) )->resolve( $this->running() ) );
			$this->assertFalse( ( new Inactive_Sale_Real_Matcher() )->discount_applies_to_product( $rule, $this->running() ) );
		}

		public function test_an_unscheduled_sale_price_is_still_the_live_price() {
			$product = $this->product( null, null, true );

			$win = $this->resolver( array( $this->rule( array( 'apply_to_sale_price' => '1' ) ) ) )->resolve( $product );
			$this->assertSame( 720.0, $win->unit_price );
			$this->assertNull( $this->resolver( array( $this->rule( array( 'disable_on_sale' => '1' ) ) ) )->resolve( $product ) );
		}

		public function test_open_ended_windows_follow_the_one_date_that_is_set() {
			// Started, no end date → live.
			$this->assertNull( $this->resolver( array( $this->rule() ) )->resolve( $this->product( '-1 day', null, true ) ) );
			// No start date, not ended → live.
			$this->assertNull( $this->resolver( array( $this->rule() ) )->resolve( $this->product( null, '+1 day', true ) ) );
			// No start date, ended → dead.
			$this->assertSame( 900.0, $this->resolver( array( $this->rule() ) )->resolve( $this->product( null, '-1 day', false ) )->unit_price );
			// Not started, no end date → dead.
			$this->assertSame( 900.0, $this->resolver( array( $this->rule() ) )->resolve( $this->product( '+1 day', null, false ) )->unit_price );
		}

		public function test_variation_with_a_dead_sale_price_resolves_from_regular() {
			$variation            = $this->expired();
			$variation->type      = 'variation';
			$variation->parent_id = 55;

			$this->assertSame( 900.0, $this->resolver( array( $this->rule() ) )->resolve( $variation )->unit_price );
		}

		/**
		 * @dataProvider inactive_products
		 */
		public function test_cart_total_gate_counts_a_dead_sale_line_at_regular_price( $which ) {
			// One line of regular 1000 (dead sale 800). A 900 minimum is met.
			$cart                        = new \Fake_WC_Cart();
			$cart->cart_contents['line'] = array(
				'data'     => $this->$which(),
				'quantity' => 1,
			);
			$GLOBALS['__test_wc_cart']   = $cart;

			$rule = $this->rule( array( 'conditions' => '{"min_cart_total":900}' ) );
			$win  = $this->resolver( array( $rule ) )->resolve( $this->$which(), 1, 'cart', 'line' );

			$this->assertNotNull( $win, 'min_cart_total gate summed the line at its inactive sale price' );
			$this->assertSame( 900.0, $win->unit_price );
		}

		/**
		 * @dataProvider inactive_products
		 */
		public function test_priority_ceiling_cart_total_gate_counts_a_dead_sale_line_at_regular_price( $which ) {
			$cart                        = new \Fake_WC_Cart();
			$cart->cart_contents['line'] = array(
				'data'     => $this->$which(),
				'quantity' => 1,
			);
			$GLOBALS['__test_wc_cart']   = $cart;

			$db            = new Inactive_Sale_Fake_DB();
			$db->discounts = array(
				$this->rule(
					array(
						'priority'               => 2,
						'disable_lower_priority' => '1',
						'conditions'             => '{"min_cart_total":900}',
					)
				),
			);
			$priority      = new Discount_Priority_Resolver( new Inactive_Sale_Fake_Matcher(), $db );

			$this->assertSame( 2, $priority->get_priority_ceiling( $this->$which(), 'cart' ) );
		}

		/**
		 * @dataProvider inactive_products
		 */
		public function test_cheapest_bogo_prices_a_dead_sale_line_from_regular( $which ) {
			// Buy 1 get 1 free across the cart, two units of the same line.
			$cart                        = new \Fake_WC_Cart();
			$cart->cart_contents['line'] = array(
				'data'     => $this->$which(),
				'quantity' => 2,
			);
			$GLOBALS['__test_wc_cart']   = $cart;

			$rule = $this->rule(
				array(
					'rule_type'   => 'bogo',
					'rule_config' => '{"mode":"cheapest","buy_quantity":1,"get_quantity":1,"discount":100}',
				)
			);
			$win  = $this->resolver( array( $rule ) )->resolve( $this->$which(), 2, 'cart', 'line' );

			$this->assertNotNull( $win );
			// One of two 1000 units free → 1000 saved, 500 average (not 800 / 400).
			$this->assertSame( 1000.0, $win->savings );
			$this->assertSame( 500.0, $win->unit_price );
		}

		/**
		 * @dataProvider inactive_products
		 */
		public function test_line_that_loses_its_winner_is_restored_to_regular_not_the_dead_sale( $which ) {
			$product = $this->$which();
			$product->set_price( 900 ); // Discounted on an earlier request.

			$cart                = new \Fake_WC_Cart();
			$cart->cart_contents = array(
				'key1' => array(
					'product_id'                 => 101,
					'quantity'                   => 1,
					'data'                       => $product,
					'storedash_discount_applied' => array( 'discount_id' => 1 ),
				),
			);

			$orchestrator = new Cart_Discount_Orchestrator( new Inactive_Sale_No_Winner_Resolver(), new Inactive_Sale_Noop_Bogo() );
			$orchestrator->apply_discounts_to_cart( $cart );

			$this->assertSame( 1000.0, (float) $cart->cart_contents['key1']['data']->get_price() );
			$this->assertArrayNotHasKey( 'storedash_discount_applied', $cart->cart_contents['key1'] );
		}

		public function test_line_that_loses_its_winner_is_restored_to_a_live_sale_price() {
			foreach ( array( $this->running(), $this->product( null, null, true ) ) as $product ) {
				$product->set_price( 700 );

				$cart                = new \Fake_WC_Cart();
				$cart->cart_contents = array(
					'key1' => array(
						'product_id'                 => 101,
						'quantity'                   => 1,
						'data'                       => $product,
						'storedash_discount_applied' => array( 'discount_id' => 1 ),
					),
				);

				$orchestrator = new Cart_Discount_Orchestrator( new Inactive_Sale_No_Winner_Resolver(), new Inactive_Sale_Noop_Bogo() );
				$orchestrator->apply_discounts_to_cart( $cart );

				$this->assertSame( 800.0, (float) $cart->cart_contents['key1']['data']->get_price() );
			}
		}

		/**
		 * @dataProvider inactive_products
		 */
		public function test_partial_bogo_free_line_is_priced_from_regular_not_the_dead_sale( $which ) {
			$rule                = ( new ReflectionClass( Bogo_Discount_Rule::class ) )->newInstanceWithoutConstructor();
			$cart                = new \Fake_WC_Cart();
			$cart->cart_contents = array(
				'free1' => array(
					'product_id'                 => 101,
					'quantity'                   => 1,
					'data'                       => $this->$which(),
					'storedash_is_free_item'     => true,
					'storedash_discount_percent' => 50,
				),
			);

			$rule->set_free_item_price( $cart );

			// 50% off the live 1000, not off the dead 800.
			$this->assertSame( 500.0, (float) $cart->cart_contents['free1']['data']->get_price() );
		}

		/**
		 * @dataProvider inactive_products
		 */
		public function test_tier_table_prices_from_regular_when_the_sale_is_not_live( $which ) {
			$this->assertStringContainsString( '$900.00', $this->render_tier_table( $this->$which() ) );
		}

		public function test_tier_table_prices_from_a_live_sale_price() {
			$this->assertStringContainsString( '$720.00', $this->render_tier_table( $this->running() ) );
			$this->assertStringContainsString( '$720.00', $this->render_tier_table( $this->product( null, null, true ) ) );
		}

		/**
		 * Render the PDP bulk-pricing table for a sale-basis 10% tier.
		 *
		 * @param WC_Product $product Product.
		 * @return string HTML.
		 */
		private function render_tier_table( $product ) {
			$reflection = new ReflectionClass( Quantity_Discount_Rule::class );
			$engine     = $reflection->newInstanceWithoutConstructor();
			$method     = $reflection->getMethod( 'render_tier_table' );
			if ( PHP_VERSION_ID < 80100 ) {
				$method->setAccessible( true );
			}

			$discount = $this->rule(
				array(
					'rule_type'           => 'quantity',
					'apply_to_sale_price' => '1',
					'rule_config'         => '{"tiers":[{"min_quantity":2,"discount":10}]}',
				)
			);

			ob_start();
			try {
				$method->invoke( $engine, array( array( 'min_quantity' => 2, 'discount' => 10 ) ), $product, $discount );
			} finally {
				$html = (string) ob_get_clean();
			}

			return $html;
		}
	}
}
