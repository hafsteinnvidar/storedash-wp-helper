<?php
/**
 * Nothing leaves the store before it is connected: the opt-in handler run
 * against the REAL StoreDash_Helpers connection gate.
 *
 * Opt_In_Handler::send_optin_webhook() relies on
 * StoreDash_Helpers::resolve_webhook_url() alone to hold back consent webhooks
 * until setup is complete (a store id AND a webhook secret). Inside the suite
 * StoreDash_Helpers is always the shared stub from tests/bootstrap.php, and
 * that stub resolves the default URL whatever the connection state — so no
 * in-suite opt-in test can see a send that happens too early. Many other
 * suites rely on the stub as it is, so it stays; this file loads the real
 * class in a child PHP process instead (see fixtures/optin-connection-gate-harness.php).
 *
 * What fails here:
 *  - the handler stops going through resolve_webhook_url() (e.g. reads the
 *    option itself and falls back to the default URL);
 *  - the real gate is weakened (store id without a secret counts as connected,
 *    or the gate is dropped).
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Core/fixtures/child-php-runner.php';

/**
 * @covers \StoreDash\Services\Optin\Opt_In_Handler
 * @covers StoreDash_Helpers::resolve_webhook_url
 * @covers StoreDash_Helpers::is_store_connected
 */
class Opt_In_Connection_GateTest extends TestCase {

	use SD_Runs_Child_Php;

	const HARNESS = __DIR__ . '/fixtures/optin-connection-gate-harness.php';

	const CONNECTED = array(
		'woodash_store_id'       => 77,
		'woodash_webhook_secret' => 'secret',
	);

	/**
	 * @param string $call    Harness call name.
	 * @param array  $options wp_options the child process sees.
	 * @param array  $post    $_POST in the child process.
	 * @return array Harness result.
	 */
	private function run_handler( string $call, array $options, array $post = array() ): array {
		return $this->run_child_php(
			self::HARNESS,
			array(
				'call'    => $call,
				'options' => $options,
				'post'    => $post,
			)
		);
	}

	public function not_connected_states(): array {
		return array(
			'fresh install: no store id, no secret'    => array( array() ),
			'store id but no secret (setup half done)' => array( array( 'woodash_store_id' => 77 ) ),
			'store id but empty secret'                => array(
				array(
					'woodash_store_id'       => 77,
					'woodash_webhook_secret' => '',
				),
			),
			'secret but no store id'                   => array( array( 'woodash_webhook_secret' => 'secret' ) ),
			'secret but store id 0'                    => array(
				array(
					'woodash_store_id'       => 0,
					'woodash_webhook_secret' => 'secret',
				),
			),
			'not connected, custom URL saved'          => array( array( 'woodash_optin_webhook_url' => 'https://hooks.example.test/in' ) ),
		);
	}

	// ── The control: the harness really sends when the store is connected ──

	public function test_connected_store_posts_to_the_default_url(): void {
		$result = $this->run_handler( 'send_optin_webhook', self::CONNECTED );

		$this->assertTrue( $result['returned'] );
		$this->assertCount( 1, $result['posts'] );
		$this->assertStringStartsWith( 'https://', $result['default_url'] );
		$this->assertSame( $result['default_url'], $result['posts'][0]['url'], 'the handler\'s own default endpoint' );
		$this->assertSame(
			hash_hmac( 'sha256', $result['posts'][0]['body'], 'secret' ),
			$result['posts'][0]['headers']['X-WooDash-Signature']
		);
		$this->assertSame( 'subscription.optin', json_decode( $result['posts'][0]['body'], true )['event'] );
	}

	public function test_connected_store_posts_to_a_custom_url(): void {
		$result = $this->run_handler(
			'send_optin_webhook',
			self::CONNECTED + array( 'woodash_optin_webhook_url' => ' https://hooks.example.test/in ' )
		);

		$this->assertTrue( $result['returned'] );
		$this->assertSame( 'https://hooks.example.test/in', $result['posts'][0]['url'] );
	}

	public function test_connected_store_with_the_url_cleared_sends_nothing(): void {
		$result = $this->run_handler( 'send_optin_webhook', self::CONNECTED + array( 'woodash_optin_webhook_url' => '' ) );

		$this->assertFalse( $result['returned'] );
		$this->assertSame( array(), $result['posts'] );
	}

	// ── The gate ──────────────────────────────────────────────────────────

	/**
	 * @dataProvider not_connected_states
	 *
	 * @param array $options wp_options of a store that is not connected.
	 */
	public function test_signup_webhook_is_a_no_op_until_the_store_is_connected( array $options ): void {
		$result = $this->run_handler( 'send_optin_webhook', $options );

		$this->assertFalse( $result['returned'], 'a send that never fired must report false' );
		$this->assertSame( array(), $result['posts'], 'nothing may leave the store before it is connected' );
	}

	/**
	 * @dataProvider not_connected_states
	 *
	 * @param array $options wp_options of a store that is not connected.
	 */
	public function test_checkout_email_consent_is_stored_but_not_sent_until_connected( array $options ): void {
		$result = $this->run_handler(
			'handle_order_optin',
			$options + array( 'woodash_checkout_optin_enabled' => '1' ),
			array( 'woodash_marketing_optin' => '1' )
		);

		$this->assertSame( array(), $result['posts'], 'nothing may leave the store before it is connected' );
		$this->assertSame( array( '_woodash_marketing_optin' => 1 ), $result['order_meta'], 'consent is kept, and NOT marked as sent' );
		$this->assertSame( 1, $result['saves'] );
	}

	/**
	 * @dataProvider not_connected_states
	 *
	 * @param array $options wp_options of a store that is not connected.
	 */
	public function test_checkout_sms_consent_is_stored_but_not_sent_until_connected( array $options ): void {
		$result = $this->run_handler(
			'handle_order_sms_optin',
			$options + array( 'woodash_checkout_sms_optin_enabled' => '1' ),
			array( 'woodash_sms_optin' => '1' )
		);

		$this->assertSame( array(), $result['posts'], 'nothing may leave the store before it is connected' );
		$this->assertArrayNotHasKey( '_woodash_sms_optin_webhook_sent', $result['order_meta'] );
		$this->assertSame( 1, $result['order_meta']['_woodash_sms_optin'] );
	}

	// ── Same handlers, connected: the consent is sent and marked sent ─────

	public function test_checkout_email_consent_is_sent_and_marked_once_connected(): void {
		$result = $this->run_handler(
			'handle_order_optin',
			self::CONNECTED + array( 'woodash_checkout_optin_enabled' => '1' ),
			array( 'woodash_marketing_optin' => '1' )
		);

		$this->assertCount( 1, $result['posts'] );
		$this->assertSame( $result['default_url'], $result['posts'][0]['url'] );
		$this->assertSame( 1, $result['order_meta']['_woodash_optin_webhook_sent'] );
	}

	public function test_checkout_sms_consent_is_sent_and_marked_once_connected(): void {
		$result = $this->run_handler(
			'handle_order_sms_optin',
			self::CONNECTED + array( 'woodash_checkout_sms_optin_enabled' => '1' ),
			array( 'woodash_sms_optin' => '1' )
		);

		$this->assertCount( 1, $result['posts'] );
		$this->assertSame( 'subscription.sms_optin', json_decode( $result['posts'][0]['body'], true )['event'] );
		$this->assertSame( 1, $result['order_meta']['_woodash_sms_optin_webhook_sent'] );
	}
}
