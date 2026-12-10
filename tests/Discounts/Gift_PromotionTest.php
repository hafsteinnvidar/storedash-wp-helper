<?php
/**
 * Gift_Promotion tests — config normalisation, qualifying maths, texts.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Discounts\Engine\Gift_Promotion;

require_once dirname( __DIR__, 2 ) . '/inc/Discounts/Engine/Gift_Promotion.php';

/**
 * @covers \StoreDash\Discounts\Engine\Gift_Promotion
 */
class Gift_PromotionTest extends TestCase {

	private function row( array $config ) {
		return (object) array( 'rule_config' => json_encode( $config ) );
	}

	public function test_defaults_when_config_is_empty_or_broken() {
		foreach ( array( '', 'not json', '[]' ) as $raw ) {
			$config = Gift_Promotion::config( (object) array( 'rule_config' => $raw ) );
			$this->assertSame( 'quantity', $config['trigger'] );
			$this->assertSame( 1.0, $config['threshold'] );
			$this->assertSame( 0, $config['gift_product_id'] );
			$this->assertSame( 1, $config['gift_quantity'] );
			$this->assertTrue( $config['show_progress'] );
			$this->assertFalse( $config['notice_enabled'] );
			$this->assertSame( 'before_add_to_cart', $config['notice_position'] );
			$this->assertSame( Gift_Promotion::DEFAULT_BACKGROUND, $config['notice_background'] );
		}
	}

	public function test_clamps_and_rejects_bad_values() {
		$config = Gift_Promotion::config(
			$this->row(
				array(
					'trigger'           => 'nonsense',
					'threshold'         => -5,
					'gift_quantity'     => 500,
					'notice_position'   => 'in_the_footer',
					'notice_background' => 'red;background:url(x)',
					'notice_text_color' => '#ABC',
					'show_progress'     => false,
				)
			)
		);

		$this->assertSame( 'quantity', $config['trigger'] );
		$this->assertSame( 0.0, $config['threshold'] );
		$this->assertSame( Gift_Promotion::MAX_GIFT_QUANTITY, $config['gift_quantity'] );
		$this->assertSame( 'before_add_to_cart', $config['notice_position'] );
		$this->assertSame( Gift_Promotion::DEFAULT_BACKGROUND, $config['notice_background'] );
		$this->assertSame( '#ABC', $config['notice_text_color'] );
		$this->assertFalse( $config['show_progress'] );
	}

	public function test_quantity_trigger() {
		$config = Gift_Promotion::config( $this->row( array( 'threshold' => 3 ) ) );

		$this->assertSame( array( 'qualifies' => false, 'remaining' => 1.0 ), Gift_Promotion::evaluate( $config, 2 ) );
		$this->assertSame( array( 'qualifies' => true, 'remaining' => 0.0 ), Gift_Promotion::evaluate( $config, 3 ) );
		$this->assertTrue( Gift_Promotion::evaluate( $config, 7 )['qualifies'] );
	}

	public function test_spend_trigger_tolerates_float_hair() {
		$config = Gift_Promotion::config(
			$this->row(
				array(
					'trigger'   => 'spend',
					'threshold' => 10000,
				)
			)
		);

		$this->assertTrue( Gift_Promotion::evaluate( $config, 9999.999 )['qualifies'] );
		$result = Gift_Promotion::evaluate( $config, 7500.5 );
		$this->assertFalse( $result['qualifies'] );
		$this->assertEqualsWithDelta( 2499.5, $result['remaining'], 0.0001 );
	}

	public function test_zero_threshold_needs_any_qualifying_item() {
		$config = Gift_Promotion::config( $this->row( array( 'threshold' => 0 ) ) );

		$this->assertFalse( Gift_Promotion::evaluate( $config, 0 )['qualifies'] );
		$this->assertTrue( Gift_Promotion::evaluate( $config, 1 )['qualifies'] );
	}

	public function test_fill_replaces_known_placeholders_only() {
		$text = Gift_Promotion::fill(
			'Add {remaining} more for {gift}! {unknown}',
			array(
				'remaining' => '2',
				'gift'      => 'Tote bag',
			)
		);
		$this->assertSame( 'Add 2 more for Tote bag! {unknown}', $text );
	}
}
