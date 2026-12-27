<?php
/**
 * Earn rewards credit when an order reaches the configured status.
 *
 * Hooks `woocommerce_order_status_completed`, `woocommerce_order_status_processing`
 * and `woocommerce_payment_complete`; which one actually earns is decided at
 * runtime from `earn_on_status` so a settings change never needs a re-hook.
 *
 * Idempotent three ways: the `_storedash_credit_earned` order meta, the
 * `earn:{order_id}` idempotency key (`earn:{order_id}:{n}` when re-earning after
 * a cancel reversed the earn), and the enabled-at cut-off for old orders.
 *
 * Only accounts earn: a guest order (customer id 0) gets an order note and no
 * credit. A guest order can still earn later through Claim_Service once the
 * shopper proves the email (that path skips the enabled-at cut-off and uses
 * the claim window instead).
 *
 * @package StoreDash\Credit\Engine
 * @since   1.17.0
 */

namespace StoreDash\Credit\Engine;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use StoreDash\Credit\Credit_Webhook;
use StoreDash\Credit\Ledger;
use StoreDash\Credit\Rules_Repository;
use StoreDash\Credit\Settings;

/**
 * Earn flow.
 *
 * @since 1.17.0
 */
class Earn_Handler {

	/**
	 * Order meta keys.
	 */
	const META_EARNED    = '_storedash_credit_earned';
	const META_EARNED_ID = '_storedash_credit_earned_ledger_id';

	/**
	 * Amount already refunded when the credit was earned (excluded from the
	 * earn basis; Refund_Handler pro-rates later refunds against the rest).
	 */
	const META_EARNED_REFUNDED_BASE = '_storedash_credit_earned_refunded_base';

	/**
	 * Order with total 0: share of the goods (0..1) already returned when the
	 * credit was earned (left out of the earn; Refund_Handler measures later
	 * returns against the rest). Absent = nothing.
	 */
	const META_EARNED_RETURNED_SHARE = '_storedash_credit_earned_returned_share';

	/**
	 * Number of times earned credit was reversed by a cancel or fail. A reopened order
	 * re-earns with idem `earn:{order_id}:{n+1}`.
	 */
	const META_EARN_CANCELS = '_storedash_credit_earn_cancels';

	/**
	 * Set once the "guest order earns nothing" note was written (the earn
	 * hooks fire more than once per order).
	 */
	const META_GUEST_NOTED = '_storedash_credit_guest_noted';

	/**
	 * Ledger.
	 *
	 * @var Ledger
	 */
	protected $ledger;

	/**
	 * Rules.
	 *
	 * @var Rules_Repository
	 */
	protected $rules;

	/**
	 * Eligibility.
	 *
	 * @var Eligibility
	 */
	protected $eligibility;

	/**
	 * Constructor.
	 *
	 * @param Ledger|null           $ledger      Ledger.
	 * @param Rules_Repository|null $rules       Rules.
	 * @param Eligibility|null      $eligibility Eligibility.
	 */
	public function __construct( $ledger = null, $rules = null, $eligibility = null ) {
		$this->ledger      = $ledger ? $ledger : new Ledger();
		$this->rules       = $rules ? $rules : new Rules_Repository();
		$this->eligibility = $eligibility ? $eligibility : new Eligibility();
	}

	/**
	 * Register hooks.
	 */
	public function register_hooks(): void {
		add_action( 'woocommerce_order_status_completed', array( $this, 'on_status' ), 20, 1 );
		add_action( 'woocommerce_order_status_processing', array( $this, 'on_status' ), 20, 1 );
		add_action( 'woocommerce_payment_complete', array( $this, 'on_payment_complete' ), 20, 1 );
	}

	/**
	 * Status transition handler.
	 *
	 * @param int $order_id Order id.
	 */
	public function on_status( $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$settings = Settings::get();
		if ( $order->get_status() !== $settings['earn_on_status'] && ! ( 'completed' === $order->get_status() && 'processing' === $settings['earn_on_status'] ) ) {
			return;
		}
		$this->maybe_earn( $order, $settings );
	}

	/**
	 * Payment-complete handler (only relevant when earning on `processing`).
	 *
	 * @param int $order_id Order id.
	 */
	public function on_payment_complete( $order_id ): void {
		$settings = Settings::get();
		if ( 'processing' !== $settings['earn_on_status'] ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( $order instanceof \WC_Order ) {
			$this->maybe_earn( $order, $settings );
		}
	}

	/**
	 * Earn credit for an order if everything lines up.
	 *
	 * @param \WC_Order $order    Order.
	 * @param array     $settings Normalized settings.
	 * @param bool      $claim    Called by Claim_Service for a just-linked past
	 *                            guest order: the enabled-at cut-off does not
	 *                            apply (the claim window bounds it instead) and
	 *                            the webhook is `credit.claimed`, not `credit.earned`.
	 * @return array|null Ledger result or null when nothing was earned.
	 */
	public function maybe_earn( \WC_Order $order, array $settings, bool $claim = false ) {
		if ( empty( $settings['enabled'] ) ) {
			return null;
		}
		if ( $order instanceof \WC_Order_Refund ) {
			return null;
		}
		if ( '' !== (string) $order->get_meta( self::META_EARNED, true ) ) {
			return null;
		}

		if ( ! $claim ) {
			$enabled_at = Settings::enabled_at();
			$created    = $order->get_date_created();
			if ( '' === $enabled_at || ! $created || $created->getTimestamp() < strtotime( $enabled_at . ' UTC' ) ) {
				return null;
			}
		}

		// Accounts only (audit 2026-12-02 MF-5): credit belongs to a user id.
		if ( (int) $order->get_customer_id() <= 0 ) {
			if ( '' === (string) $order->get_meta( self::META_GUEST_NOTED, true ) ) {
				$order->update_meta_data( self::META_GUEST_NOTED, '1' );
				$order->add_order_note( __( 'No rewards credit: guest order.', 'storedash' ) );
				$order->save();
			}
			return null;
		}

		$customer_key = Customer_Resolver::key_for_order( $order );
		if ( '' === $customer_key ) {
			return null;
		}

		$calc = $this->calculate( $order, $settings );
		if ( null === $calc ) {
			return null;
		}
		$rule            = $calc['rule'];
		$amount          = $calc['amount'];
		$refunded_before = $calc['refunded_before'];
		$decimals        = wc_get_price_decimals();

		$expires_at = Earn_Calculator::expires_at( $rule, $settings, time() );

		$result = $this->ledger->add_credit(
			array(
				'customer_key' => $customer_key,
				'user_id'      => (int) $order->get_customer_id(),
				'order_id'     => $order->get_id(),
				'rule_id'      => $rule['supabase_id'],
				'amount'       => $amount,
				'expires_at'   => $expires_at,
				'idem_key'     => self::earn_idem_key( $order ),
				'type'         => Ledger::TYPE_EARN,
			)
		);

		if ( is_wp_error( $result ) ) {
			\StoreDash_Helpers::log_message( 'Rewards credit earn failed: ' . $result->get_error_message(), 'error', array( 'order_id' => $order->get_id() ) );
			return null;
		}

		$row = $result['row'];
		$order->update_meta_data( self::META_EARNED, wc_format_decimal( $row->amount, $decimals ) );
		$order->update_meta_data( self::META_EARNED_ID, (int) $row->id );
		$order->update_meta_data( self::META_EARNED_REFUNDED_BASE, wc_format_decimal( $refunded_before, $decimals ) );
		if ( $calc['returned_share'] > 0 ) {
			// A fraction, not money: price decimals (0 for ISK) would round it away.
			$order->update_meta_data( self::META_EARNED_RETURNED_SHARE, wc_format_decimal( $calc['returned_share'], 8 ) );
		}
		$order->add_order_note(
			sprintf(
				/* translators: 1: credit amount, 2: rule name, 3: expiry text */
				__( 'Earned %1$s rewards credit (%2$s)%3$s.', 'storedash' ),
				wp_strip_all_tags( wc_price( (float) $row->amount, array( 'currency' => $order->get_currency() ) ) ),
				$rule['name'],
				$expires_at ? sprintf(
					/* translators: %s: expiry date */
					__( ', expires %s', 'storedash' ),
					wp_date( get_option( 'date_format' ), strtotime( $expires_at . ' UTC' ) )
				) : ''
			)
		);
		$order->save();

		if ( ! empty( $result['created'] ) ) {
			// A claim earns many past orders at once: `credit.claimed` is mirrored
			// like any ledger row but sends no per-order "you earned" email (the
			// shopper already got the claim email).
			$this->send_webhook( $claim ? 'claimed' : 'earned', $row );
		}

		return $result;
	}

	/**
	 * Send the ledger webhook for a new earn row.
	 *
	 * @param string $event earned|claimed.
	 * @param object $row   Ledger row.
	 */
	protected function send_webhook( string $event, $row ): void {
		Credit_Webhook::send( $event, $row );
	}

	/**
	 * What an order would earn right now: matching rule + amount. No writes.
	 *
	 * Shared by maybe_earn() and the claim estimate. Ignores the customer
	 * (guest or account) and the enabled-at cut-off; callers gate those.
	 *
	 * @param \WC_Order $order      Order.
	 * @param array     $settings   Normalized settings.
	 * @param int       $as_user_id Score the order as this account's (claim estimate of a
	 *                              guest order the claim will link to it); 0 = the order's own customer.
	 * @return array|null { rule: array, amount: float, refunded_before: float, returned_share: float } or null when nothing.
	 */
	public function calculate( \WC_Order $order, array $settings, int $as_user_id = 0 ) {
		$rules = $this->rules->get_enabled();
		if ( empty( $rules ) ) {
			return null;
		}

		$context = $this->build_context( $order, $as_user_id );
		$rule    = Rule_Matcher::pick( $rules, $context );
		if ( ! $rule ) {
			return null;
		}

		$basis = Earn_Calculator::basis(
			$context['lines'],
			$settings,
			(float) $order->get_meta( Spend_Handler::META_APPLIED, true ),
			(float) $context['spend_extra']
		);
		// Refunds made before the earn never earn (later ones are reversed pro-rata).
		$refunded_before = (float) $order->get_total_refunded();
		$returned_share  = 0.0;
		$kept            = 1.0;
		if ( $refunded_before > 0 ) {
			$kept = 1 - Refund_Handler::share( $refunded_before, (float) $order->get_total() );
		} elseif ( (float) $order->get_total() <= 0 ) {
			// Paid in full with a gift card / credit: its refunds are 0-amount, so
			// go by the goods returned (CI-11).
			$returned_share = $this->returned_share( $order );
			$kept           = 1 - $returned_share;
		}
		$basis *= $kept;
		$scaled = $rule;
		if ( 'fixed' === ( $rule['kind'] ?? 'percent' ) ) {
			// A fixed amount ignores the size of the basis, so scale it itself (CI-8).
			$scaled['value'] = (float) ( $rule['value'] ?? 0 ) * $kept;
		}
		$amount = Earn_Calculator::amount( $scaled, $basis, $settings, wc_get_price_decimals() );
		if ( $amount <= 0 ) {
			return null;
		}

		return array(
			'rule'            => $rule,
			'amount'          => $amount,
			'refunded_before' => $refunded_before,
			'returned_share'  => $returned_share,
		);
	}

	/**
	 * Share of the order's goods its refunds returned so far (0..1).
	 *
	 * @param \WC_Order $order Order.
	 * @return float
	 */
	protected function returned_share( \WC_Order $order ): float {
		$share = 0.0;
		foreach ( (array) $order->get_refunds() as $refund ) {
			if ( is_object( $refund ) ) {
				$share += Refund_Handler::item_share( $order, $refund );
			}
		}
		// Float residue must not leave a sliver of goods that still earns.
		return $share > 1 - 1e-6 ? 1.0 : $share;
	}

	/**
	 * Idempotency key for the order's earn row: `earn:{order_id}`, or
	 * `earn:{order_id}:{n+1}` once a cancel reversed the n-th earn.
	 *
	 * @param \WC_Order $order Order.
	 * @return string
	 */
	public static function earn_idem_key( \WC_Order $order ): string {
		$cancels = (int) $order->get_meta( self::META_EARN_CANCELS, true );
		return 'earn:' . $order->get_id() . ( $cancels > 0 ? ':' . ( $cancels + 1 ) : '' );
	}

	/**
	 * Build the rule-matcher context + calculator lines for an order.
	 *
	 * @param \WC_Order $order      Order.
	 * @param int       $as_user_id Account to use as the order's customer (roles, first-order
	 *                              check) instead of its own; 0 = the order's own customer.
	 * @return array
	 */
	protected function build_context( \WC_Order $order, int $as_user_id = 0 ): array {
		$settings   = Settings::get();
		$lines      = array();
		$categories = array();
		$brands     = array();

		// Credit paid part of this order and that part must not earn: mark what
		// the credit could pay for, so only its share of the earning lines is
		// taken off the basis (Earn_Calculator::basis).
		$split_credit = empty( $settings['earn_on_credit_paid_part'] ) && (float) $order->get_meta( Spend_Handler::META_APPLIED, true ) > 0;

		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$product = $item->get_product();
			$line    = array(
				'total'    => (float) $item->get_total(),
				'tax'      => (float) $item->get_total_tax(),
				'excluded' => ! $product || $this->eligibility->excluded_from_earn( $product, $settings ),
				'on_sale'  => $product ? $this->eligibility->is_on_sale( $product ) : false,
			);
			if ( $split_credit ) {
				$line['spendable'] = $product && $this->credit_could_pay_for( $product, $settings, $line['on_sale'] );
			}
			$lines[] = $line;
			if ( $product ) {
				$pid        = $product->get_parent_id() ? (int) $product->get_parent_id() : (int) $product->get_id();
				$categories = array_merge( $categories, $this->eligibility->get_product_terms( $pid, 'product_cat' ) );
				$brands     = array_merge( $brands, $this->eligibility->get_product_terms( $pid, 'product_brand' ) );
			}
		}

		// Ancestors too, so a rule targeting a parent category matches products
		// filed under a child (same semantics as exclusions).
		$categories = $this->with_ancestors( array_unique( $categories ), 'product_cat' );
		$brands     = $this->with_ancestors( array_unique( $brands ), 'product_brand' );

		$customer_id = $as_user_id > 0 ? $as_user_id : (int) $order->get_customer_id();

		$roles = array();
		if ( $customer_id ) {
			$user = get_user_by( 'id', $customer_id );
			if ( $user ) {
				$roles = (array) $user->roles;
			}
		}

		// Rule start/end dates are checked against the moment the order was
		// placed, not the moment it earns (status hook or claim, often days later).
		$placed_at = $order->get_date_created();

		return array(
			'lines'          => $lines,
			'spend_extra'    => ( $split_credit && ! empty( $settings['spend_covers_shipping'] ) ) ? max( 0.0, (float) $order->get_shipping_total() + (float) $order->get_shipping_tax() ) : 0.0,
			'order_total'    => (float) $order->get_total(),
			'roles'          => $roles,
			'category_ids'   => $categories,
			'brand_ids'      => $brands,
			'now'            => $placed_at ? $placed_at->getTimestamp() : time(),
			'is_first_order' => static function () use ( $order, $customer_id ) {
				// Match on customer id, account email OR the billing email typed now:
				// the billing email is shopper-editable, so it alone would make any
				// repeat order by a registered customer look like a first order.
				$customer_values = array_values(
					array_unique(
						array_filter(
							array(
								$customer_id > 0 ? $customer_id : null,
								Customer_Resolver::key_for_order( $order ),
								Ledger::customer_key( (string) $order->get_billing_email() ),
							)
						)
					)
				);
				if ( empty( $customer_values ) ) {
					return false;
				}
				$statuses = array_unique( array_merge( wc_get_is_paid_statuses(), array( 'completed', 'on-hold' ) ) );
				$args     = array(
					'customer' => $customer_values,
					'status'   => $statuses,
					'exclude'  => array( $order->get_id() ),
					'limit'    => 1,
					'return'   => 'ids',
				);
				// Only orders placed before this one disqualify it.
				$created_at = $order->get_date_created();
				if ( $created_at ) {
					$args['date_created'] = '<' . $created_at->getTimestamp();
				}
				$others = wc_get_orders( $args );
				return empty( $others );
			},
		);
	}

	/**
	 * Whether rewards credit may pay for a product line. Same rules as the
	 * eligible base in Spend_Handler::cart_state().
	 *
	 * @param \WC_Product $product  Product (or variation).
	 * @param array       $settings Normalized settings.
	 * @param bool        $on_sale  Eligibility::is_on_sale() of the product.
	 * @return bool
	 */
	protected function credit_could_pay_for( $product, array $settings, bool $on_sale ): bool {
		if ( $this->eligibility->product_excluded( $product, $settings ) ) {
			return false;
		}
		if ( empty( $settings['spend_on_sale_items'] ) && $on_sale ) {
			return false;
		}
		if ( empty( $settings['spend_on_gift_cards'] ) && $this->eligibility->is_gift_card( $product ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Add ancestor term ids for hierarchical taxonomies.
	 *
	 * @param int[]  $term_ids Term ids.
	 * @param string $taxonomy Taxonomy.
	 * @return int[]
	 */
	protected function with_ancestors( array $term_ids, string $taxonomy ): array {
		$out = array_map( 'intval', $term_ids );
		if ( ! taxonomy_exists( $taxonomy ) || ! is_taxonomy_hierarchical( $taxonomy ) ) {
			return array_values( array_unique( $out ) );
		}
		foreach ( $term_ids as $term_id ) {
			$ancestors = get_ancestors( (int) $term_id, $taxonomy, 'taxonomy' );
			if ( is_array( $ancestors ) ) {
				$out = array_merge( $out, array_map( 'intval', $ancestors ) );
			}
		}
		return array_values( array_unique( $out ) );
	}
}
