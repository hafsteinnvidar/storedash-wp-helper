<?php
/**
 * Private order notes on order webhooks go ONLY to StoreDash's own receivers.
 *
 * Order notes include internal staff notes. They are added to an order
 * webhook's payload only when the delivery host is one StoreDash runs — an
 * exact StoreDash domain or a real subdomain of one — or a site opted its own
 * receiver in through the `storedash_webhook_is_storedash_destination` filter.
 * A host that merely CONTAINS the word (storedash.evil.example) gets none.
 *
 * This is the narrow side on purpose, the opposite of echo suppression
 * (Webhook_Filter_Echo_SuppressionTest), where over-matching is the safe side.
 *
 * Every test runs in its own PHP process: the fixture defines a working
 * apply_filters() and wc_get_webhook() that must not leak into other suites.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

/**
 * @covers StoreDash_Webhook_Payload_Modifier
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class Webhook_Order_Notes_DestinationTest extends TestCase {

	const WEBHOOK_ID = 31;
	const ORDER_ID   = 501;

	protected function setUp(): void {
		require_once __DIR__ . '/fixtures/webhook-destination-stubs.php';
		require_once __DIR__ . '/../../inc/services/webhooks/webhook-payload-modifier.php';

		$GLOBALS['sd_test_filters']     = array();
		$GLOBALS['sd_test_webhooks']    = array();
		$GLOBALS['sd_test_order_notes'] = function () {
			return array(
				(object) array(
					'id'            => 1,
					'date_created'  => '2026-01-05T10:00:00',
					'content'       => 'Internal: customer called about a refund.',
					'customer_note' => false,
					'added_by'      => 'Staff Member',
				),
			);
		};
	}

	/**
	 * The order webhook payload as delivered to $url.
	 */
	private function order_payload_for( string $url, string $name = 'Orders' ): array {
		$GLOBALS['sd_test_webhooks'][ self::WEBHOOK_ID ] = array(
			'url'  => $url,
			'name' => $name,
		);

		$modifier = new StoreDash_Webhook_Payload_Modifier();

		return $modifier->modify_webhook_payload(
			array(
				'id'     => self::ORDER_ID,
				'status' => 'processing',
			),
			'order',
			self::ORDER_ID,
			self::WEBHOOK_ID
		);
	}

	/**
	 * Every delivery URL StoreDash has registered its order webhooks with on a
	 * StoreDash domain: the webhook gateway (current), and the app-hosted
	 * receiver `<app URL>/api/webhooks/woo/<store>` older connections used.
	 */
	public function storedash_receivers(): array {
		return array(
			'webhook gateway (current)'       => array( 'https://webhooks.storedash.io/abc123/woo/42' ),
			'webhook gateway, other source'   => array( 'https://webhooks.storedash.io/def456' ),
			'app receiver on the apex domain' => array( 'https://storedash.io/api/webhooks/woo/42' ),
			'app receiver on the app host'    => array( 'https://app.storedash.io/api/webhooks/woo/42' ),
			'storedash.app apex'              => array( 'https://storedash.app/api/webhooks/woo/42' ),
			'storedash.app subdomain'         => array( 'https://app.storedash.app/api/webhooks/woo/42' ),
			'upper-case host'                 => array( 'HTTPS://WEBHOOKS.STOREDASH.IO/abc123/woo/42' ),
			'explicit port'                   => array( 'https://webhooks.storedash.io:443/abc123/woo/42' ),
			'fully-qualified (trailing dot)'  => array( 'https://webhooks.storedash.io./abc123/woo/42' ),
			'plain http'                      => array( 'http://webhooks.storedash.io/abc123/woo/42' ),
		);
	}

	/**
	 * @dataProvider storedash_receivers
	 */
	public function test_storedash_receiver_still_gets_the_order_notes( string $url ): void {
		$payload = $this->order_payload_for( $url, 'StoreDash - Order Updated' );

		$this->assertArrayHasKey( 'notes', $payload );
		$this->assertCount( 1, $payload['notes'] );
		$this->assertSame( 'Internal: customer called about a refund.', $payload['notes'][0]['note'] );
		// Additive: the rest of the payload is untouched.
		$this->assertSame( self::ORDER_ID, $payload['id'] );
		$this->assertSame( 'processing', $payload['status'] );
	}

	/**
	 * Hosts that are not StoreDash's, including every way of smuggling the
	 * word "storedash" into one.
	 */
	public function other_receivers(): array {
		return array(
			'word as a subdomain of another domain' => array( 'https://storedash.evil.example/hook' ),
			'storedash domain as a prefix'          => array( 'https://webhooks.storedash.io.evil.example/hook' ),
			'word glued to the front of a domain'   => array( 'https://notstoredash.io/hook' ),
			'word glued inside a label'             => array( 'https://my-storedash.io/hook' ),
			'look-alike top-level domain'           => array( 'https://webhooks.storedash.io.example/hook' ),
			'other top-level domain'                => array( 'https://storedash.example/hook' ),
			'platform host with the word'           => array( 'https://storedash-anything.ondigitalocean.app/hook' ),
			'word only in the path'                 => array( 'https://erp.example.com/storedash.io/hook' ),
			'word only in the query'                => array( 'https://erp.example.com/hook?to=webhooks.storedash.io' ),
			'storedash host as the user part'       => array( 'https://webhooks.storedash.io@evil.example/hook' ),
			'automation platform'                   => array( 'https://hooks.zapier.com/hooks/catch/123/abc/' ),
			'ip address receiver'                   => array( 'http://203.0.113.10:8080/hook' ),
			'local dev receiver'                    => array( 'http://localhost:3000/api/webhooks/woo/42' ),
			'empty delivery URL'                    => array( '' ),
			'delivery URL without a host'           => array( 'not a url' ),
		);
	}

	/**
	 * @dataProvider other_receivers
	 */
	public function test_other_receiver_gets_no_order_notes( string $url ): void {
		// Even when the webhook carries a StoreDash-looking name: a name is
		// free text, it proves nothing about who receives the payload.
		$payload = $this->order_payload_for( $url, 'StoreDash - Order Updated' );

		$this->assertSame(
			array(
				'id'     => self::ORDER_ID,
				'status' => 'processing',
			),
			$payload
		);
	}

	public function test_unknown_webhook_gets_no_order_notes(): void {
		$modifier = new StoreDash_Webhook_Payload_Modifier();
		$payload  = array( 'id' => self::ORDER_ID );

		$this->assertSame( $payload, $modifier->modify_webhook_payload( $payload, 'order', self::ORDER_ID, 999 ) );
	}

	public function test_site_can_opt_its_own_receiver_in_through_the_filter(): void {
		$seen                       = array();
		$GLOBALS['sd_test_filters'] = array(
			'storedash_webhook_is_storedash_destination' => function ( $is_storedash, $host, $webhook ) use ( &$seen ) {
				$seen = array( $is_storedash, $host, $webhook->get_delivery_url() );
				return 'example.ngrok.app' === $host ? true : $is_storedash;
			},
		);

		$payload = $this->order_payload_for( 'https://example.ngrok.app/api/webhooks/woo/42' );

		$this->assertArrayHasKey( 'notes', $payload );
		// The filter starts from "not StoreDash" for a foreign host and is
		// handed the lower-cased host and the webhook.
		$this->assertSame( array( false, 'example.ngrok.app', 'https://example.ngrok.app/api/webhooks/woo/42' ), $seen );
	}

	public function test_filter_default_is_closed_for_a_host_that_only_contains_the_word(): void {
		$default                    = null;
		$GLOBALS['sd_test_filters'] = array(
			'storedash_webhook_is_storedash_destination' => function ( $is_storedash ) use ( &$default ) {
				$default = $is_storedash;
				return $is_storedash;
			},
		);

		$payload = $this->order_payload_for( 'https://storedash.evil.example/hook' );

		$this->assertFalse( $default );
		$this->assertArrayNotHasKey( 'notes', $payload );
	}

	public function test_site_can_still_switch_notes_off_for_a_storedash_host(): void {
		$GLOBALS['sd_test_filters'] = array(
			'storedash_webhook_is_storedash_destination' => '__return_false_sd_test',
		);

		$payload = $this->order_payload_for( 'https://webhooks.storedash.io/abc123/woo/42' );

		$this->assertArrayNotHasKey( 'notes', $payload );
	}
}

if ( ! function_exists( '__return_false_sd_test' ) ) {
	function __return_false_sd_test() {
		return false;
	}
}
