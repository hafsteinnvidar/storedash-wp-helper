<?php
/**
 * Admin Components Helper
 *
 * Static helper class for rendering admin UI components
 *
 * @package StoreDash
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class StoreDash_Admin_Components {

	/**
	 * Render a button
	 *
	 * @param array $args Button arguments
	 * @param bool  $echo Whether to echo or return
	 * @return string|void
	 */
	public static function button( $args = array(), $echo = true ) {
		$defaults = array(
			'text'     => '',
			'variant'  => 'secondary', // primary, secondary, tertiary, danger
			'icon'     => '',
			'id'       => '',
			'class'    => '',
			'disabled' => false,
			'href'     => '',
			'onclick'  => '',
		);

		$args = wp_parse_args( $args, $defaults );

		$classes = array( 'storedash-wp-btn' );
		if ( $args['variant'] !== 'secondary' ) {
			$classes[] = 'storedash-wp-btn-' . $args['variant'];
		}
		if ( $args['class'] ) {
			$classes[] = $args['class'];
		}

		$tag     = $args['href'] ? 'a' : 'button';
		$attrs   = array();
		$attrs[] = 'class="' . esc_attr( implode( ' ', $classes ) ) . '"';
		if ( $args['id'] ) {
			$attrs[] = 'id="' . esc_attr( $args['id'] ) . '"';
		}
		if ( $args['disabled'] ) {
			$attrs[] = 'disabled';
		}
		if ( $args['href'] ) {
			$attrs[] = 'href="' . esc_url( $args['href'] ) . '"';
		}
		if ( $args['onclick'] ) {
			$attrs[] = 'onclick="' . esc_js( $args['onclick'] ) . '"';
		}

		ob_start();
		?>
		<?php // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $tag is a safe internal value ('a' or 'button'). ?>
		<<?php echo $tag; ?> <?php echo implode( ' ', $attrs ); ?>>
			<?php if ( $args['icon'] ) : ?>
				<?php echo wp_kses( $args['icon'], self::icon_kses() ); ?>
			<?php endif; ?>
			<?php echo esc_html( $args['text'] ); ?>
		<?php // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $tag is a safe internal value ('a' or 'button'). ?>
		</<?php echo $tag; ?>>
		<?php
		$output = ob_get_clean();

		if ( $echo ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Output is built from escaped components above.
			echo $output;
		} else {
			return $output;
		}
	}

	/**
	 * Allowed markup for a button icon: the inline SVG drawing elements and
	 * attributes the admin page's icons use.
	 *
	 * wp_kses_post() cannot be used for icons — WordPress's 'post' allow-list
	 * has no SVG elements, so it strips the whole icon. Attribute names are
	 * lowercase because kses matches them case-insensitively against
	 * lowercase keys (`viewBox` is checked as `viewbox`).
	 *
	 * @return array
	 */
	private static function icon_kses() {
		return array(
			'svg'      => array(
				'width'        => true,
				'height'       => true,
				'viewbox'      => true,
				'fill'         => true,
				'stroke'       => true,
				'stroke-width' => true,
			),
			'path'     => array(
				'd' => true,
			),
			'polyline' => array(
				'points' => true,
			),
			'rect'     => array(
				'x'      => true,
				'y'      => true,
				'width'  => true,
				'height' => true,
				'rx'     => true,
				'ry'     => true,
			),
			'line'     => array(
				'x1' => true,
				'y1' => true,
				'x2' => true,
				'y2' => true,
			),
		);
	}

	/**
	 * Render a toggle switch
	 *
	 * @param array $args Toggle arguments
	 * @param bool  $echo Whether to echo or return
	 * @return string|void
	 */
	public static function toggle( $args = array(), $echo = true ) {
		$defaults = array(
			'name'           => '',
			'id'             => '',
			'checked'        => false,
			'input-class'    => '',
			'data-source-id' => '',
			'data-widget'    => '',
		);

		$args = wp_parse_args( $args, $defaults );

		$input_attrs = array();
		if ( $args['id'] ) {
			$input_attrs[] = 'id="' . esc_attr( $args['id'] ) . '"';
		}
		if ( $args['name'] ) {
			$input_attrs[] = 'name="' . esc_attr( $args['name'] ) . '"';
		}
		if ( $args['checked'] ) {
			$input_attrs[] = 'checked';
		}
		if ( $args['input-class'] ) {
			$input_attrs[] = 'class="' . esc_attr( $args['input-class'] ) . '"';
		}
		if ( $args['data-source-id'] ) {
			$input_attrs[] = 'data-source-id="' . esc_attr( $args['data-source-id'] ) . '"';
		}
		if ( $args['data-widget'] ) {
			$input_attrs[] = 'data-widget="' . esc_attr( $args['data-widget'] ) . '"';
		}

		ob_start();
		?>
		<label class="storedash-wp-toggle">
			<?php // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attributes are individually escaped above. ?>
			<input type="checkbox" <?php echo implode( ' ', $input_attrs ); ?>>
			<span class="storedash-wp-toggle-slider"></span>
		</label>
		<?php
		$output = ob_get_clean();

		if ( $echo ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $output is an ob_get_clean() HTML string whose dynamic parts are each esc_*()-escaped as they are built above.
			echo $output;
		} else {
			return $output;
		}
	}
}
