<?php
/**
 * FBT_Renderer::discount_badge() — the "10% discount on bundle" line.
 *
 * The badge text can be merchant-typed. It is filled in by plain replacement,
 * never `sprintf`: a stray `%` ("Save 10%!") makes PHP 8 `sprintf` throw,
 * which would be a fatal error on the product page.
 *
 * @package StoreDash\Tests\FBT
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Services\FBT\FBT_Renderer;

require_once __DIR__ . '/fbt-stubs.php';

class FBT_Renderer_Discount_BadgeTest extends TestCase {

	/**
	 * Config carrying a merchant badge text.
	 *
	 * @param string $badge Badge copy.
	 * @return array
	 */
	private function config( string $badge ): array {
		return array( 'copy' => array( 'discount_badge' => $badge ) );
	}

	/**
	 * @dataProvider badges
	 *
	 * @param string $copy     Merchant badge text.
	 * @param float  $discount Discount percent.
	 * @param string $expected Rendered badge.
	 */
	public function test_badge_text( string $copy, float $discount, string $expected ): void {
		$this->assertSame( $expected, FBT_Renderer::discount_badge( $this->config( $copy ), $discount ) );
	}

	public function badges(): array {
		return array(
			'sprintf style, escaped percent'   => array( '%s%% discount', 10.0, '10% discount' ),
			'dashboard placeholder style'      => array( '%s% discount', 10.0, '10% discount' ),
			'bare placeholder and percent'     => array( '%s%', 10.0, '10%' ),
			'literal text with a percent sign' => array( 'Save 10%!', 10.0, 'Save 10%!' ),
			'no placeholder at all'            => array( 'Bundle deal', 10.0, 'Bundle deal' ),
			'fractional discount'              => array( '%s%% off', 12.5, '12.5% off' ),
			'placeholder used twice'           => array( '%s%% now, %s%% later', 5.0, '5% now, 5% later' ),
			'other sprintf tokens stay text'   => array( '%d%% and %1$s', 10.0, '%d% and %1$s' ),
		);
	}

	public function test_empty_merchant_text_uses_the_default_badge(): void {
		$this->assertSame( '10% discount on bundle', FBT_Renderer::discount_badge( $this->config( '' ), 10.0 ) );
		$this->assertSame( '10% discount on bundle', FBT_Renderer::discount_badge( array(), 10.0 ) );
	}

	public function test_copy_returns_the_override_or_the_default(): void {
		$this->assertSame( 'Buy together', FBT_Renderer::copy( array( 'copy' => array( 'title' => 'Buy together' ) ), 'title' ) );
		$this->assertSame( 'Frequently bought together', FBT_Renderer::copy( array( 'copy' => array( 'title' => '' ) ), 'title' ) );
		$this->assertSame( 'Frequently bought together', FBT_Renderer::copy( array(), 'title' ) );
		$this->assertSame( '', FBT_Renderer::copy( array(), 'no_such_key' ) );
	}
}
