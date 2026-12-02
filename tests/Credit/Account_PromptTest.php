<?php
/**
 * CI-1 (store-credit ultra audit 2026-12-02): the "generate password" override
 * applies on checkout only, so wc/v3 customer create, stock-alert signups and
 * the My Account form keep the merchant's setting.
 *
 * @package StoreDash\Tests\Credit
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Credit\Checkout\Account_Prompt;
use StoreDash\Credit\Settings;

if ( ! function_exists( 'is_checkout' ) ) {
	/** Test stub: `$GLOBALS['__test_is_checkout']` (default false). */
	function is_checkout() {
		return ! empty( $GLOBALS['__test_is_checkout'] );
	}
}

/**
 * @covers \StoreDash\Credit\Checkout\Account_Prompt
 */
class Account_PromptTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['__seo_options'][ Settings::OPTION ] = array( 'enabled' => true );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['__test_is_checkout'], $GLOBALS['__seo_options'][ Settings::OPTION ] );
	}

	public function test_password_override_applies_on_checkout(): void {
		$GLOBALS['__test_is_checkout'] = true;
		$this->assertSame( 'no', ( new Account_Prompt() )->force_manual_password( false ) );
	}

	public function test_password_override_leaves_other_requests_alone(): void {
		$GLOBALS['__test_is_checkout'] = false;
		$this->assertFalse( ( new Account_Prompt() )->force_manual_password( false ) );
	}

	public function test_password_override_off_when_credit_off(): void {
		$GLOBALS['__test_is_checkout']                = true;
		$GLOBALS['__seo_options'][ Settings::OPTION ] = array( 'enabled' => false );
		$this->assertFalse( ( new Account_Prompt() )->force_manual_password( false ) );
	}
}
