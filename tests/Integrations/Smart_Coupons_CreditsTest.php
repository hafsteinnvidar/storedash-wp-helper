<?php
/**
 * GET smart-coupons/credits: which coupons count as live credit (store-credit
 * ultra audit 2026-12-24).
 * - CI-15: Smart Coupons' own expiry time extends the expiry date;
 * - CI-44: a coupon at its usage limit cannot be spent, whatever is left on it.
 *
 * Every test runs in its own PHP process (global WordPress doubles).
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

/**
 * @covers StoreDash_API_Smart_Coupons::get_credits
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class Smart_Coupons_CreditsTest extends TestCase {

	protected function setUp(): void {
		require_once __DIR__ . '/fixtures/smart-coupons-stubs.php';
		require_once __DIR__ . '/../../inc/api/smart-coupons.php';
		$GLOBALS['sd_test_coupons'] = array();
	}

	private function credits( array ...$coupons ): array {
		foreach ( $coupons as $i => $coupon ) {
			$GLOBALS['sd_test_coupons'][ $i + 1 ] = $coupon;
		}
		return ( new StoreDash_API_Smart_Coupons() )->get_credits( array( 'email' => 'a@example.com' ) );
	}

	public static function coupons(): array {
		$hour = 3600;
		return array(
			'no expiry'                      => array( array( 'amount' => 50 ), true, false ),
			'nothing left'                   => array( array( 'amount' => 0 ), false, false ),
			'expires later'                  => array( array( 'amount' => 50, 'expires_in' => $hour ), true, false ),
			'expired, no time set'           => array( array( 'amount' => 50, 'expires_in' => -$hour ), false, false ),
			'last day, expiry time ahead'    => array( array( 'amount' => 50, 'expires_in' => -$hour, 'expiry_time' => (string) ( 2 * $hour ) ), true, false ),
			'last day, expiry time passed'   => array( array( 'amount' => 50, 'expires_in' => -2 * $hour, 'expiry_time' => (string) $hour ), false, false ),
			'expiry time without a date'     => array( array( 'amount' => 50, 'expiry_time' => (string) $hour ), true, false ),
			'usage limit reached'            => array( array( 'amount' => 50, 'limit' => 1, 'used' => 1 ), false, true ),
			'usage limit not reached'        => array( array( 'amount' => 50, 'limit' => 2, 'used' => 1 ), true, false ),
			'used often, no limit'           => array( array( 'amount' => 50, 'limit' => 0, 'used' => 9 ), true, false ),
			'expired and usage limit reached' => array( array( 'amount' => 50, 'expires_in' => -$hour, 'limit' => 1, 'used' => 1 ), false, true ),
		);
	}

	/** @dataProvider coupons */
	public function test_validity( array $coupon, bool $is_valid, bool $limit_reached ): void {
		$result = $this->credits( $coupon );

		$this->assertSame( $is_valid, $result['coupons'][0]['is_valid'] );
		$this->assertSame( $limit_reached, $result['coupons'][0]['usage_limit_reached'] );
		$this->assertSame( $is_valid ? '50' : '0', $result['balance'] );
	}

	public function test_balance_sums_only_live_coupons_but_lists_all(): void {
		$result = $this->credits(
			array( 'amount' => 50 ),
			array( 'amount' => 25.5, 'expires_in' => 3600 ),
			array( 'amount' => 100, 'expires_in' => -3600 ),
			array( 'amount' => 200, 'limit' => 1, 'used' => 1 )
		);

		$this->assertSame( '75.5', $result['balance'] );
		$this->assertCount( 4, $result['coupons'] );
	}

	public function test_expires_stays_the_plain_date(): void {
		$result = $this->credits( array( 'amount' => 50, 'expires_in' => -3600, 'expiry_time' => '7200' ) );

		$this->assertSame( $GLOBALS['sd_test_coupons'][1]['expires_at'], strtotime( $result['coupons'][0]['expires'] ) );
	}
}
