<?php
/**
 * The inbound `woodash_webhook` receiver (?wc-api=woodash_webhook, URL ending
 * in /webhooks/woo/<store id>): which requests it accepts, which it refuses,
 * and what its per-IP/store rate limit counts.
 *
 * Pins today's accept / refuse outcomes so any change to the rate-limit
 * bookkeeping can be checked against them. The receiver only verifies and
 * acknowledges: an accepted request has no other effect.
 *
 * The test request has an empty body (php://input is empty under PHPUnit), so
 * a valid signature is the HMAC of the empty string.
 *
 * Every test runs in its own PHP process: the fixture defines global
 * WordPress doubles that must not leak into other suites.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

/**
 * @covers StoreDash_Webhooks
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class Inbound_Webhook_ReceiverTest extends TestCase {

	const SECRET   = 'test-webhook-secret';
	const STORE_ID = 42;
	const IP       = '203.0.113.7';

	protected function setUp(): void {
		require_once __DIR__ . '/fixtures/inbound-receiver-stubs.php';
		require_once __DIR__ . '/../../inc/services/webhooks/webhooks.php';

		$GLOBALS['sd_test_transients'] = array();
		$GLOBALS['sd_test_json']       = array();
		$GLOBALS['__seo_options']      = array(
			'woodash_webhook_secret' => self::SECRET,
			'woodash_store_id'       => self::STORE_ID,
		);
		StoreDash_Helpers::$logs       = array();

		$_SERVER['REQUEST_URI'] = '/?wc-api=woodash_webhook&x=/webhooks/woo/' . self::STORE_ID;
		$_SERVER['REMOTE_ADDR'] = self::IP;
		unset( $_SERVER['HTTP_X_WC_WEBHOOK_SIGNATURE'], $_SERVER['HTTP_X_WC_WEBHOOK_EVENT'] );
	}

	private static function valid_signature(): string {
		return base64_encode( hash_hmac( 'sha256', '', self::SECRET, true ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	private static function rate_key( string $ip, int $store_id ): string {
		return 'webhook_rate_limit_' . md5( $ip . $store_id );
	}

	/**
	 * Send one request; returns "<http status> <message>" (200 for success).
	 */
	private function request( ?string $signature, string $event = 'order.updated' ): string {
		$GLOBALS['sd_test_json'] = array();
		if ( null === $signature ) {
			unset( $_SERVER['HTTP_X_WC_WEBHOOK_SIGNATURE'] );
		} else {
			$_SERVER['HTTP_X_WC_WEBHOOK_SIGNATURE'] = $signature;
		}
		$_SERVER['HTTP_X_WC_WEBHOOK_EVENT'] = $event;

		( new StoreDash_Webhooks() )->handle_webhook();

		$this->assertCount( 1, $GLOBALS['sd_test_json'], 'exactly one answer per request' );
		$answer = $GLOBALS['sd_test_json'][0];

		return $answer['success'] ? '200' : $answer['status'] . ' ' . $answer['data'];
	}

	public function known_events(): array {
		return array(
			array( 'order.created' ),
			array( 'order.updated' ),
			array( 'order.deleted' ),
			array( 'product.created' ),
			array( 'product.updated' ),
			array( 'product.deleted' ),
		);
	}

	/**
	 * @dataProvider known_events
	 */
	public function test_correctly_signed_known_event_is_acknowledged( string $event ): void {
		$this->assertSame( '200', $this->request( self::valid_signature(), $event ) );
	}

	public function test_correctly_signed_unknown_event_is_refused(): void {
		$this->assertSame( '400 Unknown webhook event', $this->request( self::valid_signature(), 'coupon.created' ) );
	}

	public function test_wrong_signature_is_refused(): void {
		$this->assertSame( '401 Invalid signature', $this->request( 'bm90LXRoZS1zaWduYXR1cmU=' ) );
	}

	public function test_missing_signature_is_refused(): void {
		$this->assertSame( '401 Missing signature or secret', $this->request( null ) );
	}

	public function test_store_without_a_secret_refuses_everything(): void {
		unset( $GLOBALS['__seo_options']['woodash_webhook_secret'] );

		$this->assertSame( '401 Missing signature or secret', $this->request( self::valid_signature() ) );
	}

	public function malformed_urls(): array {
		return array(
			'no store id'          => array( '/?wc-api=woodash_webhook' ),
			'store id not numeric' => array( '/?wc-api=woodash_webhook&x=/webhooks/woo/abc' ),
			'trailing characters'  => array( '/?wc-api=woodash_webhook&x=/webhooks/woo/42/extra' ),
		);
	}

	/**
	 * @dataProvider malformed_urls
	 */
	public function test_malformed_url_is_refused_without_counting( string $uri ): void {
		$_SERVER['REQUEST_URI'] = $uri;

		$this->assertSame( '400 Invalid webhook URL', $this->request( self::valid_signature() ) );
		$this->assertSame( array(), $GLOBALS['sd_test_transients'] );
	}

	public function test_store_id_zero_is_refused_without_counting(): void {
		$_SERVER['REQUEST_URI'] = '/?wc-api=woodash_webhook&x=/webhooks/woo/0';

		$this->assertSame( '400 Invalid store ID', $this->request( self::valid_signature() ) );
		$this->assertSame( array(), $GLOBALS['sd_test_transients'] );
	}

	public function test_unknown_client_ip_is_refused_without_counting(): void {
		$_SERVER['REMOTE_ADDR'] = '';

		$this->assertSame( '400 Unable to process request', $this->request( self::valid_signature() ) );
		$this->assertSame( array(), $GLOBALS['sd_test_transients'] );
	}

	public function test_every_request_that_reaches_the_limit_check_is_counted_for_an_hour(): void {
		$key = self::rate_key( self::IP, self::STORE_ID );

		$this->request( self::valid_signature() );
		$this->assertSame(
			array(
				'value' => 1,
				'ttl'   => 3600,
			),
			$GLOBALS['sd_test_transients'][ $key ]
		);

		// Refused requests count too — signature is checked after the limit.
		$this->request( 'bm90LXRoZS1zaWduYXR1cmU=' );
		$this->request( null );
		$this->assertSame( 3, $GLOBALS['sd_test_transients'][ $key ]['value'] );
		$this->assertCount( 1, $GLOBALS['sd_test_transients'] );
	}

	public function test_limit_allows_10001_requests_an_hour_then_refuses(): void {
		$key = self::rate_key( self::IP, self::STORE_ID );

		// 10,000 already counted: the next one is still let through…
		$GLOBALS['sd_test_transients'][ $key ] = array(
			'value' => 10000,
			'ttl'   => 3600,
		);
		$this->assertSame( '200', $this->request( self::valid_signature() ) );
		$this->assertSame( 10001, $GLOBALS['sd_test_transients'][ $key ]['value'] );

		// …and everything after it is refused, signed or not, without counting on.
		$this->assertSame( '429 Rate limit exceeded', $this->request( self::valid_signature() ) );
		$this->assertSame( '429 Rate limit exceeded', $this->request( 'bm90LXRoZS1zaWduYXR1cmU=' ) );
		$this->assertSame( 10001, $GLOBALS['sd_test_transients'][ $key ]['value'] );
	}

	public function test_limit_is_per_client_ip(): void {
		$GLOBALS['sd_test_transients'][ self::rate_key( self::IP, self::STORE_ID ) ] = array(
			'value' => 10001,
			'ttl'   => 3600,
		);
		$this->assertSame( '429 Rate limit exceeded', $this->request( self::valid_signature() ) );

		$_SERVER['REMOTE_ADDR'] = '198.51.100.9';
		$this->assertSame( '200', $this->request( self::valid_signature() ) );
	}

	public function test_store_id_in_the_url_is_not_compared_with_the_sites_own(): void {
		// A correctly signed request is acknowledged whatever store id its URL
		// carries, and each store id has its own counter.
		$_SERVER['REQUEST_URI'] = '/?wc-api=woodash_webhook&x=/webhooks/woo/777';

		$this->assertSame( '200', $this->request( self::valid_signature() ) );
		$this->assertSame( 1, $GLOBALS['sd_test_transients'][ self::rate_key( self::IP, 777 ) ]['value'] );
		$this->assertArrayNotHasKey( self::rate_key( self::IP, self::STORE_ID ), $GLOBALS['sd_test_transients'] );
	}
}
