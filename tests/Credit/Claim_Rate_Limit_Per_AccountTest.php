<?php
/**
 * The claim rate limit's real counter (transients), keyed per account.
 *
 * A headless storefront calls `POST credit/claim` server-to-server, so the IP
 * the plugin sees is the storefront server's for every shopper. Keyed by IP,
 * 20 attempts by anyone locked every shopper of the store out
 * (audit 2026-12-14 CI-1).
 *
 * @package StoreDash\Tests\Credit
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Credit\Engine\Claim_Service;
use StoreDash\Credit\Settings;

require_once __DIR__ . '/Claim_ServiceTest.php'; // Real Claim_Service + doubles.

if ( ! function_exists( 'get_transient' ) ) {
	// Same semantics as tests/Seo/seo-stubs.php (whichever loads first wins).
	function get_transient( $key ) {
		return array_key_exists( $key, $GLOBALS['__seo_transients'] ) ? $GLOBALS['__seo_transients'][ $key ] : false;
	}
}
if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( $key, $value, $expiration = 0 ) {
		$GLOBALS['__seo_transients'][ $key ] = $value;
		return true;
	}
}

/** Claim service double that keeps the real transient counter. */
class Claim_Real_Limiter_Service extends Claim_Test_Service {
	protected function rate_limit_ok( string $bucket ): bool {
		return Claim_Service::rate_limit_ok( $bucket );
	}
}

/**
 * @covers \StoreDash\Credit\Engine\Claim_Service::redeem
 * @covers \StoreDash\Credit\Engine\Claim_Service::rate_limit_ok
 */
class Claim_Rate_Limit_Per_AccountTest extends TestCase {

	const STOREFRONT_IP = '203.0.113.7';

	/** @var array|null */
	private $transients_before;

	protected function setUp(): void {
		$this->transients_before                      = $GLOBALS['__seo_transients'] ?? null;
		$GLOBALS['__seo_transients']                  = array();
		$GLOBALS['__seo_options'][ Settings::OPTION ] = array(
			'enabled'           => true,
			'claim_past_orders' => true,
		);
	}

	protected function tearDown(): void {
		unset( $GLOBALS['__seo_options'][ Settings::OPTION ] );
		if ( null === $this->transients_before ) {
			unset( $GLOBALS['__seo_transients'] );
		} else {
			$GLOBALS['__seo_transients'] = $this->transients_before;
		}
	}

	public function test_one_account_using_up_its_attempts_does_not_lock_out_the_other_shoppers(): void {
		$service = new Claim_Real_Limiter_Service();

		for ( $i = 0; $i < Claim_Service::RATE_MAX; $i++ ) {
			$this->assertNotNull( $service->redeem( 42, 'junk', self::STOREFRONT_IP ) );
		}

		$this->assertNull( $service->redeem( 42, 'junk', self::STOREFRONT_IP ), 'that account is limited' );
		$this->assertNotNull( $service->redeem( 43, 'junk', self::STOREFRONT_IP ), 'another shopper behind the same storefront IP is not' );
		$this->assertSame(
			array(
				'storedash_credit_claim_rl_' . md5( 'u42' ) => Claim_Service::RATE_MAX,
				'storedash_credit_claim_rl_' . md5( 'u43' ) => 1,
			),
			$GLOBALS['__seo_transients'],
			'one counter per account, none for the IP'
		);
	}
}
