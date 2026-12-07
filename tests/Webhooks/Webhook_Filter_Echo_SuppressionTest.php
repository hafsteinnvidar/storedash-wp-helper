<?php
/**
 * Echo suppression in StoreDash_Webhook_Filter: a change that came FROM
 * StoreDash must not bounce back to StoreDash as a webhook (sync loop), but the
 * merchant's other webhooks (ERP, automation, fulfilment…) must still hear
 * about it.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'add_action' ) ) {
	function add_action() {}
}
if ( ! function_exists( 'add_filter' ) ) {
	function add_filter() {}
}
if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( $cap = '' ) {
		return 'manage_woocommerce' === $cap;
	}
}
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
	}
}
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value ) {
		return $value;
	}
}

require_once __DIR__ . '/../../inc/services/webhooks/webhook-filter.php';

if ( ! class_exists( 'SD_Test_Echo_Webhook' ) ) {
	/** Minimal WC_Webhook double: only what the filter reads. */
	class SD_Test_Echo_Webhook {
		private $url;
		private $name;

		public function __construct( $url, $name = '' ) {
			$this->url  = $url;
			$this->name = $name;
		}

		public function get_delivery_url() {
			return $this->url;
		}

		public function get_name() {
			return $this->name;
		}

		public function get_topic() {
			return 'order.updated';
		}

		public function get_id() {
			return 7;
		}
	}
}

/**
 * @covers StoreDash_Webhook_Filter
 */
class Webhook_Filter_Echo_SuppressionTest extends TestCase {

	protected function setUp(): void {
		// A StoreDash-marked request (X-StoreDash-Source present), authenticated
		// with a consumer key that carries manage_woocommerce.
		$GLOBALS['storedash_request_active'] = true;
	}

	protected function tearDown(): void {
		unset( $GLOBALS['storedash_request_active'] );
	}

	/**
	 * Every shape a StoreDash-owned WooCommerce webhook has had: the current
	 * gateway host, older app-hosted receivers, dev/tunnel hosts (recognised by
	 * the name StoreDash gives its webhooks), and anything undeterminable.
	 */
	public function storedash_owned_webhooks(): array {
		return array(
			'current gateway host'               => array( 'https://webhooks.storedash.io/abc123/woo/42', 'StoreDash - Order Updated' ),
			'gateway host, renamed by merchant'  => array( 'https://webhooks.storedash.io/abc123/woo/42', 'Orders' ),
			'apex app receiver'                  => array( 'https://storedash.io/api/webhooks/woo/42', 'StoreDash - Order Updated' ),
			'app subdomain receiver'             => array( 'https://app.storedash.io/api/webhooks/woo/42', 'WooDash order.updated Webhook' ),
			'other StoreDash domain'             => array( 'https://app.storedash.com/api/webhooks/woo/42', '' ),
			'storedash.app'                      => array( 'https://storedash.app/api/webhooks/woo/42', '' ),
			'platform-hosted StoreDash service'  => array( 'https://storedash-sync-example.ondigitalocean.app/webhooks/woo/42', '' ),
			'upper-case host'                    => array( 'HTTPS://WEBHOOKS.STOREDASH.IO/abc123/woo/42', '' ),
			'local dev receiver, StoreDash name' => array( 'http://localhost:3000/api/webhooks/woo/42', 'StoreDash - Order Updated' ),
			'tunnel host, legacy WooDash name'   => array( 'https://example.ngrok.app/api/webhooks/woo/42', 'WooDash order.updated Webhook' ),
			'tunnel host, lower-case name'       => array( 'https://example.ngrok.app/api/webhooks/woo/42', ' storedash - order updated' ),
			'empty delivery URL'                 => array( '', 'Orders' ),
			'delivery URL without a host'        => array( 'not a url', 'Orders' ),
		);
	}

	/**
	 * @dataProvider storedash_owned_webhooks
	 */
	public function test_storedash_own_webhook_is_still_suppressed( string $url, string $name ): void {
		$filter = new StoreDash_Webhook_Filter();

		$this->assertFalse( $filter->filter_webhook_delivery( true, new SD_Test_Echo_Webhook( $url, $name ), 101 ) );
	}

	public function test_webhook_whose_destination_cannot_be_read_is_still_suppressed(): void {
		$filter = new StoreDash_Webhook_Filter();

		// Not a WC_Webhook-shaped object: nothing proves it is third-party.
		$webhook = new class() {
			public function get_topic() {
				return 'order.updated';
			}
			public function get_id() {
				return 7;
			}
		};

		$this->assertFalse( $filter->filter_webhook_delivery( true, $webhook, 101 ) );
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
	public function test_third_party_webhook_still_delivers_on_a_storedash_request( string $url, string $name ): void {
		$filter = new StoreDash_Webhook_Filter();

		$this->assertTrue(
			$filter->filter_webhook_delivery( true, new SD_Test_Echo_Webhook( $url, $name ), 101 ),
			'A third-party webhook was suppressed by the StoreDash echo filter'
		);
	}

	public function test_storedash_webhook_delivers_when_the_change_did_not_come_from_storedash(): void {
		unset( $GLOBALS['storedash_request_active'] );
		$filter = new StoreDash_Webhook_Filter();

		$this->assertTrue(
			$filter->filter_webhook_delivery( true, new SD_Test_Echo_Webhook( 'https://webhooks.storedash.io/abc123/woo/42', 'StoreDash - Order Updated' ), 101 )
		);
	}

	public function test_a_webhook_already_blocked_by_another_filter_stays_blocked(): void {
		$filter = new StoreDash_Webhook_Filter();

		$this->assertFalse(
			$filter->filter_webhook_delivery( false, new SD_Test_Echo_Webhook( 'https://hooks.zapier.com/hooks/catch/123/abc/', 'Zapier' ), 101 )
		);
	}
}
