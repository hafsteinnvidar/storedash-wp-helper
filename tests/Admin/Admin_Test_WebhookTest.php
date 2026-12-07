<?php
/**
 * Diagnostics → "Send Test Webhook" (StoreDash_Admin::ajax_test_webhook()).
 *
 * The button posts one signed `cart.test` event to the cart webhook URL.
 * Pins:
 * - The payload names the event under `action`, the key the Storedash cart
 *   receiver reads (and every real cart webhook uses). Under `event` the
 *   receiver saw an empty action and rejected the test as unknown.
 * - A 2xx answer is reported as "delivered", never as "signature verified".
 *   The default URL is a webhook gateway that accepts the request before
 *   anything checks the signature, so a 2xx cannot prove the secret matches.
 * - Guards (nonce, capability, missing secret) stop before any HTTP call.
 *
 * @package StoreDash\Tests\Admin
 */

require_once __DIR__ . '/Admin_Test_Case.php';

/**
 * @covers StoreDash_Admin::ajax_test_webhook
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class Admin_Test_WebhookTest extends Admin_Test_Case {

	const SECRET = 'test-signing-secret';

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['__seo_options'] = array(
			'woodash_webhook_secret' => self::SECRET,
			'woodash_store_id'       => '42',
		);
	}

	/**
	 * Click the button with the endpoint answering $status_code.
	 *
	 * @return array{success: bool, data: mixed}
	 */
	private function send_test_webhook( int $status_code = 200 ): array {
		$GLOBALS['__admin']['http_response'] = array( 'response' => array( 'code' => $status_code ) );
		return $this->run_ajax( $this->admin(), 'ajax_test_webhook' );
	}

	/**
	 * The single outbound request the click made.
	 *
	 * @return array{url: string, args: array}
	 */
	private function sent_request(): array {
		$this->assertCount( 1, $GLOBALS['__admin']['http_posts'], 'exactly one test webhook should be sent' );
		return $GLOBALS['__admin']['http_posts'][0];
	}

	public function test_payload_names_the_event_under_action(): void {
		$this->send_test_webhook();

		$payload = json_decode( $this->sent_request()['args']['body'], true );

		$this->assertSame( 'cart.test', $payload['action'] ?? null, 'the cart receiver reads the event name from `action`' );
		$this->assertSame( 42, $payload['store_id'] );
		$this->assertTrue( $payload['test'] );
		$this->assertSame( 'storedash-wp-diagnostics', $payload['source'] );
	}

	public function test_request_is_signed_and_goes_to_the_cart_webhook_url(): void {
		$this->send_test_webhook();
		$request = $this->sent_request();

		$this->assertSame( 'https://webhooks.storedash.io/yvrrywi5uld4jq', $request['url'], 'default cart webhook URL' );
		$this->assertSame(
			hash_hmac( 'sha256', $request['args']['body'], self::SECRET ),
			$request['args']['headers']['X-WooDash-Signature']
		);
		$this->assertSame( 'application/json', $request['args']['headers']['Content-Type'] );
	}

	public function test_request_goes_to_a_configured_cart_webhook_url(): void {
		$GLOBALS['__seo_options']['woodash_cart_webhook_url'] = 'https://hooks.example.test/cart';

		$this->send_test_webhook();

		$this->assertSame( 'https://hooks.example.test/cart', $this->sent_request()['url'] );
	}

	/**
	 * @dataProvider accepted_status_codes
	 */
	public function test_accepted_delivery_is_not_reported_as_a_verified_signature( int $status_code ): void {
		$result = $this->send_test_webhook( $status_code );

		$this->assertTrue( $result['success'] );
		$this->assertSame( $status_code, $result['data']['status_code'] );

		$message = $result['data']['message'];
		$this->assertDoesNotMatchRegularExpression( '/verified/i', $message, 'a 2xx from a webhook gateway does not prove the signature matched' );
		$this->assertMatchesRegularExpression( '/does not prove/i', $message, 'the message must say the secret is not proven by this result' );
		// admin-unified.js prints the message as HTML and appends "(HTTP n)" itself.
		$this->assertSame( $message, strip_tags( $message ) );
		$this->assertStringNotContainsString( 'HTTP', $message );
	}

	public function accepted_status_codes(): array {
		return array(
			'200 OK'       => array( 200 ),
			'202 Accepted' => array( 202 ),
			'204 No body'  => array( 204 ),
		);
	}

	/**
	 * @dataProvider rejected_signature_status_codes
	 */
	public function test_401_and_403_are_reported_as_a_signature_mismatch( int $status_code ): void {
		$result = $this->send_test_webhook( $status_code );

		$this->assertFalse( $result['success'] );
		$this->assertSame( $status_code, $result['data']['status_code'] );
		$this->assertStringContainsString( 'Signature mismatch', $result['data']['message'] );
	}

	public function rejected_signature_status_codes(): array {
		return array(
			'401' => array( 401 ),
			'403' => array( 403 ),
		);
	}

	public function test_other_status_codes_are_reported_with_the_code(): void {
		$result = $this->send_test_webhook( 500 );

		$this->assertFalse( $result['success'] );
		$this->assertSame( 'Webhook returned HTTP 500', $result['data']['message'] );
		$this->assertSame( 500, $result['data']['status_code'] );
	}

	public function test_connection_failure_is_reported(): void {
		$GLOBALS['__admin']['http_response'] = new WP_Error( 'http_request_failed', 'cURL error 28: timed out' );

		$result = $this->run_ajax( $this->admin(), 'ajax_test_webhook' );

		$this->assertFalse( $result['success'] );
		$this->assertSame( 'Connection failed: cURL error 28: timed out', $result['data']['message'] );
		$this->assertSame( 0, $result['data']['status_code'] );
	}

	public function test_nothing_is_sent_without_a_webhook_secret(): void {
		unset( $GLOBALS['__seo_options']['woodash_webhook_secret'] );

		$result = $this->run_ajax( $this->admin(), 'ajax_test_webhook' );

		$this->assertFalse( $result['success'] );
		$this->assertStringContainsString( 'Webhook secret not configured', $result['data']['message'] );
		$this->assertSame( array(), $GLOBALS['__admin']['http_posts'] );
	}

	public function test_nothing_is_sent_without_the_capability(): void {
		$GLOBALS['__admin']['caps'] = array();

		$result = $this->run_ajax( $this->admin(), 'ajax_test_webhook' );

		$this->assertFalse( $result['success'] );
		$this->assertSame( 'Insufficient permissions', $result['data']['message'] );
		$this->assertSame( array(), $GLOBALS['__admin']['http_posts'] );
	}

	public function test_nothing_is_sent_with_a_bad_nonce(): void {
		$GLOBALS['__admin']['nonce_ok'] = false;

		$result = $this->run_ajax( $this->admin(), 'ajax_test_webhook' );

		$this->assertFalse( $result['success'] );
		$this->assertSame( 'Security check failed', $result['data']['message'] );
		$this->assertSame( array(), $GLOBALS['__admin']['http_posts'] );
	}
}
