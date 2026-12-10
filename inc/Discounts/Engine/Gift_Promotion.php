<?php
/**
 * Free gift promotion — pure rule logic (no WordPress calls).
 *
 * A `gift` discount puts a free product in the cart once the shopper buys
 * enough: a number of qualifying items (`trigger = quantity`) or an amount
 * spent on qualifying items (`trigger = spend`). This class reads the rule's
 * settings out of `rule_config`, decides whether a cart qualifies and how far
 * it is from qualifying, and fills the merchant's texts. Everything that
 * touches the cart, stock or the page lives in Gift_Discount_Rule.
 *
 * @package StoreDash\Discounts\Engine
 * @since   1.39.0
 */

namespace StoreDash\Discounts\Engine;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings + maths for one free gift rule.
 *
 * @since 1.39.0
 */
class Gift_Promotion {

	/**
	 * Where the product-page promo box can go.
	 *
	 * @var string[]
	 */
	const POSITIONS = array( 'before_add_to_cart', 'after_price', 'after_short_description', 'after_description' );

	/**
	 * Most gifts one rule may add.
	 */
	const MAX_GIFT_QUANTITY = 10;

	/**
	 * Default colours for the promo box and cart banner.
	 */
	const DEFAULT_BACKGROUND = '#f4f1ea';
	const DEFAULT_TEXT_COLOR = '#1f1f1f';

	/**
	 * The rule's settings with every key present and sane.
	 *
	 * @param object $discount Discount row (rule_config is a JSON string).
	 * @return array
	 */
	public static function config( $discount ) {
		$raw    = isset( $discount->rule_config ) ? $discount->rule_config : '';
		$config = is_array( $raw ) ? $raw : json_decode( (string) $raw, true );
		if ( ! is_array( $config ) ) {
			$config = array();
		}

		$trigger  = ( isset( $config['trigger'] ) && 'spend' === $config['trigger'] ) ? 'spend' : 'quantity';
		$position = ( isset( $config['notice_position'] ) && in_array( $config['notice_position'], self::POSITIONS, true ) )
			? $config['notice_position']
			: 'before_add_to_cart';

		return array(
			'trigger'           => $trigger,
			'threshold'         => isset( $config['threshold'] ) ? max( 0.0, (float) $config['threshold'] ) : 1.0,
			'gift_product_id'   => isset( $config['gift_product_id'] ) ? (int) $config['gift_product_id'] : 0,
			'gift_quantity'     => isset( $config['gift_quantity'] )
				? min( self::MAX_GIFT_QUANTITY, max( 1, (int) $config['gift_quantity'] ) )
				: 1,
			'cart_label'        => self::text( $config, 'cart_label' ),
			'unlocked_message'  => self::text( $config, 'unlocked_message' ),
			'progress_message'  => self::text( $config, 'progress_message' ),
			'show_progress'     => ! isset( $config['show_progress'] ) || ! empty( $config['show_progress'] ),
			'notice_enabled'    => ! empty( $config['notice_enabled'] ),
			'notice_text'       => self::text( $config, 'notice_text' ),
			'notice_position'   => $position,
			'notice_background' => self::color( $config['notice_background'] ?? '', self::DEFAULT_BACKGROUND ),
			'notice_text_color' => self::color( $config['notice_text_color'] ?? '', self::DEFAULT_TEXT_COLOR ),
		);
	}

	/**
	 * Whether a cart amount reaches the rule, and what is still missing.
	 *
	 * @param array $config Normalized config (see config()).
	 * @param float $metric Qualifying item count (quantity) or spend (spend).
	 * @return array{qualifies:bool,remaining:float}
	 */
	public static function evaluate( array $config, $metric ) {
		$metric    = max( 0.0, (float) $metric );
		$threshold = (float) $config['threshold'];

		// A threshold of 0 means "any qualifying item": something must be there.
		if ( $threshold <= 0 ) {
			return array(
				'qualifies' => $metric > 0,
				'remaining' => 0.0,
			);
		}

		// Money compares with a small tolerance so 9999.999 vs 10000 (float
		// line totals) does not miss by a rounding hair.
		$qualifies = ( 'spend' === $config['trigger'] )
			? $metric + 0.005 >= $threshold
			: $metric >= $threshold;

		$remaining = $qualifies ? 0.0 : $threshold - $metric;
		if ( 'quantity' === $config['trigger'] ) {
			$remaining = (float) ceil( $remaining );
		}

		return array(
			'qualifies' => $qualifies,
			'remaining' => $remaining,
		);
	}

	/**
	 * Replace {placeholders} in a merchant text. Unknown ones stay as typed.
	 *
	 * @param string $template Text with {gift}, {remaining}, {threshold}.
	 * @param array  $vars     Placeholder => plain-text value.
	 * @return string
	 */
	public static function fill( $template, array $vars ) {
		$pairs = array();
		foreach ( $vars as $key => $value ) {
			$pairs[ '{' . $key . '}' ] = (string) $value;
		}
		return strtr( (string) $template, $pairs );
	}

	/**
	 * A trimmed string setting, or '' when absent.
	 *
	 * @param array  $config Raw config.
	 * @param string $key    Key.
	 * @return string
	 */
	protected static function text( array $config, $key ) {
		return isset( $config[ $key ] ) && is_scalar( $config[ $key ] ) ? trim( (string) $config[ $key ] ) : '';
	}

	/**
	 * A #rgb / #rrggbb colour, or the fallback. Keeps anything else (CSS
	 * expressions, url(), quotes) out of the inline style attribute.
	 *
	 * @param mixed  $value    Candidate.
	 * @param string $fallback Fallback colour.
	 * @return string
	 */
	public static function color( $value, $fallback ) {
		$value = is_string( $value ) ? trim( $value ) : '';
		return preg_match( '/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $value ) ? $value : $fallback;
	}
}
