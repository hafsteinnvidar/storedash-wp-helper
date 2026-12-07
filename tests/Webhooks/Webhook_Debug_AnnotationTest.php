<?php
/**
 * The WP_DEBUG-only payload annotation (`_source` / `_blocked`) of
 * StoreDash_Webhook_Filter is a StoreDash debugging aid. It may only be added
 * to StoreDash's own webhooks: a merchant's other webhooks (ERP, automation,
 * fulfilment…) must receive exactly the payload WooCommerce built, debug mode
 * or not. With WP_DEBUG off the annotation is not even registered.
 *
 * Every test runs in its own PHP process: WP_DEBUG is a constant, and the
 * fixture defines global doubles that must not leak into other suites.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

/**
 * @covers StoreDash_Webhook_Filter
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class Webhook_Debug_AnnotationTest extends TestCase {

	const WEBHOOK_ID = 31;

	const PAYLOAD = array(
		'id'     => 501,
		'status' => 'processing',
	);

	protected function setUp(): void {
		require_once __DIR__ . '/fixtures/webhook-destination-stubs.php';
		require_once __DIR__ . '/../../inc/services/webhooks/webhook-filter.php';

		// The file creates its own instance on load; start each test clean.
		$GLOBALS['sd_test_added_filters'] = array();
		$GLOBALS['sd_test_filters']       = array();
		$GLOBALS['sd_test_webhooks']      = array();
		unset( $GLOBALS['storedash_request_active'] );
	}

	private function annotated( string $url, string $name = '' ) {
		$GLOBALS['sd_test_webhooks'][ self::WEBHOOK_ID ] = array(
			'url'  => $url,
			'name' => $name,
		);

		$filter = new StoreDash_Webhook_Filter();

		return $filter->add_debug_to_payload( self::PAYLOAD, 'order', 501, self::WEBHOOK_ID );
	}

	/**
	 * Hooks registered on woocommerce_webhook_payload by a new filter instance.
	 */
	private function payload_hooks(): array {
		$GLOBALS['sd_test_added_filters'] = array();
		new StoreDash_Webhook_Filter();

		return array_values(
			array_filter(
				$GLOBALS['sd_test_added_filters'],
				function ( $call ) {
					return 'woocommerce_webhook_payload' === $call[0];
				}
			)
		);
	}

	public function third_party_webhooks(): array {
		return array(
			'automation platform' => array( 'https://hooks.zapier.com/hooks/catch/123/abc/', 'Zapier' ),
			'erp receiver'        => array( 'https://erp.example.com/woocommerce/orders', 'ERP order export' ),
			'unnamed webhook'     => array( 'https://fulfilment.example.net/hook', '' ),
			'ip address receiver' => array( 'http://203.0.113.10:8080/hook', 'Warehouse' ),
		);
	}

	/**
	 * @dataProvider third_party_webhooks
	 */
	public function test_third_party_payload_is_never_annotated( string $url, string $name ): void {
		$this->assertSame( self::PAYLOAD, $this->annotated( $url, $name ) );
	}

	/**
	 * @dataProvider third_party_webhooks
	 */
	public function test_third_party_payload_is_not_annotated_during_a_storedash_request( string $url, string $name ): void {
		// Third-party webhooks are no longer suppressed for StoreDash-made
		// changes, so they are built and delivered in this very request.
		$GLOBALS['storedash_request_active'] = true;

		$this->assertSame( self::PAYLOAD, $this->annotated( $url, $name ) );
	}

	public function test_payload_of_a_webhook_that_cannot_be_loaded_is_left_alone(): void {
		$filter = new StoreDash_Webhook_Filter();

		$this->assertSame( self::PAYLOAD, $filter->add_debug_to_payload( self::PAYLOAD, 'order', 501, 999 ) );
	}

	public function storedash_webhooks(): array {
		return array(
			'webhook gateway'               => array( 'https://webhooks.storedash.io/abc123/woo/42', 'StoreDash - Order Updated' ),
			'app receiver'                  => array( 'https://app.storedash.io/api/webhooks/woo/42', '' ),
			'tunnel host, StoreDash name'   => array( 'https://example.ngrok.app/api/webhooks/woo/42', 'StoreDash - Order Updated' ),
			'tunnel host, legacy name'      => array( 'https://example.ngrok.app/api/webhooks/woo/42', 'WooDash order.updated Webhook' ),
			'delivery URL without a host'   => array( 'not a url', 'Orders' ),
		);
	}

	/**
	 * @dataProvider storedash_webhooks
	 */
	public function test_storedash_webhook_keeps_the_external_annotation( string $url, string $name ): void {
		$this->assertSame(
			array(
				'id'      => 501,
				'status'  => 'processing',
				'_source' => 'external',
			),
			$this->annotated( $url, $name )
		);
	}

	/**
	 * @dataProvider storedash_webhooks
	 */
	public function test_storedash_webhook_keeps_the_should_have_been_blocked_annotation( string $url, string $name ): void {
		$GLOBALS['storedash_request_active'] = true;

		$this->assertSame(
			array(
				'id'       => 501,
				'status'   => 'processing',
				'_source'  => 'storedash',
				'_blocked' => 'should_have_been_blocked',
			),
			$this->annotated( $url, $name )
		);
	}

	public function test_annotation_is_not_registered_when_wp_debug_is_off(): void {
		// WP_DEBUG is not defined in this process: production.
		$this->assertFalse( defined( 'WP_DEBUG' ) );
		$this->assertSame( array(), $this->payload_hooks() );
	}

	public function test_annotation_is_registered_late_when_wp_debug_is_on(): void {
		define( 'WP_DEBUG', true );

		$hooks = $this->payload_hooks();

		$this->assertCount( 1, $hooks );
		$this->assertSame( 'add_debug_to_payload', $hooks[0][1][1] );
		$this->assertSame( 999, $hooks[0][2] );
		$this->assertSame( 4, $hooks[0][3] );
	}
}
