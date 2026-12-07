<?php
/**
 * Variation product webhooks: the image / gallery enrichment runs for
 * StoreDash-bound deliveries, end to end, and for nothing else.
 *
 * Webhook_Payload_ModifierTest pins merge_variation_fields() on its own, but in
 * that runtime there is no wc_get_webhook(), so modify_webhook_payload() stops
 * at the destination check and nothing past it runs. Here the whole path runs
 * with doubles: destination check → payload-type guard → wc_get_product() →
 * WooCommerce's variations REST controller → merge.
 *
 * Two different gates, on purpose (see is_storedash_destination()):
 *  - PRIVATE order notes use the anchored match: storedash.io / storedash.app
 *    and their subdomains only (Webhook_Order_Notes_DestinationTest).
 *  - These PUBLIC catalog fields use the looser "host contains storedash"
 *    match, because missing a StoreDash receiver here loses gallery data.
 * The last test sends one order and one variation to the same look-alike host
 * and pins both answers side by side.
 *
 * Every test runs in its own PHP process: the fixtures define a working
 * apply_filters(), wc_get_webhook() and WooCommerce REST doubles that must not
 * leak into other suites.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

/**
 * @covers StoreDash_Webhook_Payload_Modifier
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class Webhook_Variation_Enrichment_DestinationTest extends TestCase {

	const WEBHOOK_ID   = 31;
	const VARIATION_ID = 11;
	const STOREDASH    = 'https://webhooks.storedash.io/abc123/woo/42';

	/** @var array What WooCommerce's variations controller returns for the variation. */
	private $rest_shape = array();

	protected function setUp(): void {
		require_once __DIR__ . '/fixtures/webhook-destination-stubs.php';
		require_once __DIR__ . '/fixtures/variation-enrichment-stubs.php';
		require_once __DIR__ . '/../../inc/services/webhooks/webhook-payload-modifier.php';

		$this->rest_shape = array(
			'id'                => self::VARIATION_ID,
			'sku'               => 'NOT-COPIED',
			'image'             => array(
				'id'  => 1,
				'src' => 'https://shop.test/1.jpg',
			),
			'gallery_image_ids' => array( 5, 6 ),
			'gallery_images'    => array(
				array(
					'id'  => 5,
					'src' => 'https://shop.test/5.jpg',
				),
			),
		);

		$GLOBALS['sd_test_filters']            = array();
		$GLOBALS['sd_test_webhooks']           = array();
		$GLOBALS['sd_test_order_notes']        = null;
		$GLOBALS['sd_test_variation_calls']    = array();
		$GLOBALS['sd_test_variation_response'] = new WP_REST_Response( $this->rest_shape );
		$GLOBALS['__test_products']            = array(
			self::VARIATION_ID => new WC_Product_Variation( self::VARIATION_ID ),
		);
	}

	/**
	 * The payload WooCommerce's products controller builds for a variation.
	 */
	private function variation_payload(): array {
		return array(
			'id'     => self::VARIATION_ID,
			'type'   => 'variation',
			'sku'    => 'VAR-11',
			'images' => array( array( 'id' => 1 ) ),
		);
	}

	/**
	 * A product webhook payload as delivered to $url.
	 *
	 * @param mixed  $payload     Payload WooCommerce built.
	 * @param string $url         Delivery URL of the webhook.
	 * @param int    $resource_id Product / variation id.
	 * @return mixed
	 */
	private function product_payload_for( $payload, string $url, int $resource_id = self::VARIATION_ID ) {
		$GLOBALS['sd_test_webhooks'][ self::WEBHOOK_ID ] = array( 'url' => $url );

		return ( new StoreDash_Webhook_Payload_Modifier() )->modify_webhook_payload( $payload, 'product', $resource_id, self::WEBHOOK_ID );
	}

	// ── StoreDash-bound: the enrichment runs ──────────────────────────────

	public function storedash_receivers(): array {
		return array(
			'webhook gateway'                 => array( self::STOREDASH ),
			'app receiver on the apex domain' => array( 'https://storedash.io/api/webhooks/woo/42' ),
			'app receiver on the app host'    => array( 'https://app.storedash.app/api/webhooks/woo/42' ),
			'upper-case host'                 => array( 'HTTPS://WEBHOOKS.STOREDASH.IO/abc123/woo/42' ),
			'platform host with the word'     => array( 'https://storedash-anything.ondigitalocean.app/hook' ),
		);
	}

	/**
	 * @dataProvider storedash_receivers
	 *
	 * @param string $url Delivery URL.
	 */
	public function test_variation_webhook_to_storedash_gains_the_variation_fields( string $url ): void {
		$out = $this->product_payload_for( $this->variation_payload(), $url );

		$this->assertSame(
			$this->variation_payload() + array(
				'image'             => $this->rest_shape['image'],
				'gallery_image_ids' => array( 5, 6 ),
				'gallery_images'    => $this->rest_shape['gallery_images'],
			),
			$out,
			'additive: the three variation fields are added, the sku WooCommerce sent is kept'
		);
		$this->assertSame(
			array(
				array(
					'id'      => self::VARIATION_ID,
					'method'  => 'GET',
					'context' => 'view',
				),
			),
			$GLOBALS['sd_test_variation_calls'],
			'read once, as GET /variations/<id> in view context'
		);
	}

	public function test_a_controller_that_returns_a_plain_array_is_merged_too(): void {
		$GLOBALS['sd_test_variation_response'] = $this->rest_shape;

		$out = $this->product_payload_for( $this->variation_payload(), self::STOREDASH );

		$this->assertSame( array( 5, 6 ), $out['gallery_image_ids'] );
	}

	public function test_older_woocommerce_without_galleries_leaves_the_gallery_absent(): void {
		$GLOBALS['sd_test_variation_response'] = new WP_REST_Response(
			array(
				'id'    => self::VARIATION_ID,
				'image' => null,
			)
		);

		$out = $this->product_payload_for( $this->variation_payload(), self::STOREDASH );

		$this->assertSame( $this->variation_payload() + array( 'image' => null ), $out, '"absent" must stay absent: it means unknown, not an empty gallery' );
	}

	// ── Not StoreDash-bound: fails closed ─────────────────────────────────

	public function other_receivers(): array {
		return array(
			'automation platform'         => array( 'https://hooks.zapier.com/hooks/catch/123/abc/' ),
			'merchant ERP'                => array( 'https://erp.example.com/hook' ),
			'word only in the path'       => array( 'https://erp.example.com/storedash/hook' ),
			'word only in the query'      => array( 'https://erp.example.com/hook?to=webhooks.storedash.io' ),
			'storedash host as user part' => array( 'https://webhooks.storedash.io@evil.example/hook' ),
			'ip address receiver'         => array( 'http://203.0.113.10:8080/hook' ),
			'empty delivery URL'          => array( '' ),
			'delivery URL without a host' => array( 'not a url' ),
		);
	}

	/**
	 * @dataProvider other_receivers
	 *
	 * @param string $url Delivery URL.
	 */
	public function test_variation_webhook_to_another_receiver_is_untouched( string $url ): void {
		$out = $this->product_payload_for( $this->variation_payload(), $url );

		$this->assertSame( $this->variation_payload(), $out );
		$this->assertSame( array(), $GLOBALS['sd_test_variation_calls'], 'the variation is not even read for a third-party receiver' );
	}

	public function test_variation_webhook_with_an_unknown_webhook_id_is_untouched(): void {
		$out = ( new StoreDash_Webhook_Payload_Modifier() )->modify_webhook_payload( $this->variation_payload(), 'product', self::VARIATION_ID, 999 );

		$this->assertSame( $this->variation_payload(), $out );
		$this->assertSame( array(), $GLOBALS['sd_test_variation_calls'] );
	}

	// ── StoreDash-bound, but not a variation payload: untouched ───────────

	public function non_variation_payloads(): array {
		return array(
			'variable parent' => array(
				array(
					'id'     => self::VARIATION_ID,
					'type'   => 'variable',
					'images' => array(),
				),
			),
			'simple product'  => array(
				array(
					'id'   => self::VARIATION_ID,
					'type' => 'simple',
				),
			),
			'no type at all'  => array( array( 'id' => self::VARIATION_ID ) ),
			'not an array'    => array( 'deleted' ),
			'null payload'    => array( null ),
		);
	}

	/**
	 * The id resolves to a variation object and the receiver is StoreDash, so
	 * only the payload-type guard can keep these out of the variations controller.
	 *
	 * @dataProvider non_variation_payloads
	 *
	 * @param mixed $payload Payload WooCommerce built.
	 */
	public function test_non_variation_payload_to_storedash_is_untouched( $payload ): void {
		$out = $this->product_payload_for( $payload, self::STOREDASH );

		$this->assertSame( $payload, $out );
		$this->assertSame( array(), $GLOBALS['sd_test_variation_calls'], 'non-variation product webhooks never build the variations response' );
	}

	// ── Any failure leaves the payload exactly as WooCommerce built it ────

	public function test_payload_typed_variation_whose_id_is_not_a_variation_is_untouched(): void {
		$GLOBALS['__test_products'][ self::VARIATION_ID ] = new WC_Product( self::VARIATION_ID );

		$out = $this->product_payload_for( $this->variation_payload(), self::STOREDASH );

		$this->assertSame( $this->variation_payload(), $out );
		$this->assertSame( array(), $GLOBALS['sd_test_variation_calls'] );
	}

	public function test_variation_that_no_longer_exists_is_untouched(): void {
		$out = $this->product_payload_for( $this->variation_payload(), self::STOREDASH, 404 );

		$this->assertSame( $this->variation_payload(), $out );
		$this->assertSame( array(), $GLOBALS['sd_test_variation_calls'] );
	}

	public function controller_failures(): array {
		// Names only: the objects are built inside the child process (an
		// exception cannot be passed across the process boundary).
		return array(
			'exception'             => array( 'exception' ),
			'php error'             => array( 'error' ),
			'null'                  => array( 'null' ),
			'WP_Error'              => array( 'wp_error' ),
			'response with no data' => array( 'empty_response' ),
		);
	}

	/**
	 * @dataProvider controller_failures
	 *
	 * @param string $kind What the variations controller does.
	 */
	public function test_failing_variations_controller_leaves_the_payload_untouched( string $kind ): void {
		$responses = array(
			'exception'      => new RuntimeException( 'boom' ),
			'error'          => new TypeError( 'boom' ),
			'null'           => null,
			'wp_error'       => new WP_Error( 'woocommerce_rest_invalid', 'nope' ),
			'empty_response' => new WP_REST_Response( null ),
		);
		$GLOBALS['sd_test_variation_response'] = $responses[ $kind ];

		$out = $this->product_payload_for( $this->variation_payload(), self::STOREDASH );

		$this->assertSame( $this->variation_payload(), $out );
		$this->assertCount( 1, $GLOBALS['sd_test_variation_calls'], 'the controller was reached — this is the failure path, not the destination gate' );
	}

	// ── The site filter ───────────────────────────────────────────────────

	public function test_site_can_opt_its_own_receiver_in_through_the_filter(): void {
		$seen                       = array();
		$GLOBALS['sd_test_filters'] = array(
			'storedash_webhook_is_storedash_destination' => function ( $is_storedash, $host, $webhook ) use ( &$seen ) {
				$seen = array( $is_storedash, $host, $webhook->get_delivery_url() );
				return 'example.ngrok.app' === $host ? true : $is_storedash;
			},
		);

		$out = $this->product_payload_for( $this->variation_payload(), 'https://Example.ngrok.app/api/webhooks/woo/42' );

		$this->assertSame( array( 5, 6 ), $out['gallery_image_ids'] );
		$this->assertSame( array( false, 'example.ngrok.app', 'https://Example.ngrok.app/api/webhooks/woo/42' ), $seen );
	}

	public function test_site_can_switch_the_enrichment_off_for_a_storedash_host(): void {
		$GLOBALS['sd_test_filters'] = array(
			'storedash_webhook_is_storedash_destination' => function () {
				return false;
			},
		);

		$out = $this->product_payload_for( $this->variation_payload(), self::STOREDASH );

		$this->assertSame( $this->variation_payload(), $out );
		$this->assertSame( array(), $GLOBALS['sd_test_variation_calls'] );
	}

	// ── The two gates side by side ────────────────────────────────────────

	public function test_look_alike_host_gets_catalog_fields_but_never_private_order_notes(): void {
		$look_alike                     = 'https://storedash.evil.example/hook';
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

		// Public catalog data: the looser "contains" match lets it through.
		$product = $this->product_payload_for( $this->variation_payload(), $look_alike );
		$this->assertSame( array( 5, 6 ), $product['gallery_image_ids'] );

		// Private notes, same webhook, same host: the anchored match says no.
		$order = array(
			'id'     => 501,
			'status' => 'processing',
		);
		$this->assertSame(
			$order,
			( new StoreDash_Webhook_Payload_Modifier() )->modify_webhook_payload( $order, 'order', 501, self::WEBHOOK_ID )
		);

		// And the notes do flow once the host is really StoreDash's — the
		// order half of this test is not passing for lack of notes.
		$GLOBALS['sd_test_webhooks'][ self::WEBHOOK_ID ] = array( 'url' => self::STOREDASH );
		$sent                                            = ( new StoreDash_Webhook_Payload_Modifier() )->modify_webhook_payload( $order, 'order', 501, self::WEBHOOK_ID );
		$this->assertSame( 'Internal: customer called about a refund.', $sent['notes'][0]['note'] );
	}
}
