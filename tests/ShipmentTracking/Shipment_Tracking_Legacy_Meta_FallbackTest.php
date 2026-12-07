<?php
/**
 * StoreDash_API_Shipment_Tracking::add_tracking() on a store WITHOUT the
 * WooCommerce Shipment Tracking extension: the legacy `_tracking_*` meta
 * fallback.
 *
 * Shipment_Tracking_ControllerTest declares wc_st_add_tracking_number() at file
 * scope, so inside the suite `function_exists( 'wc_st_add_tracking_number' )`
 * is always true and the fallback branch can never run there. Every test here
 * runs in its own PHP process, where that function does not exist — the same
 * `function_exists()` check a real store without the extension goes through.
 *
 * Pinned: the three meta writes (+ the link only when one was given), the
 * lower-cased provider, the single save_meta_data(), and the `method: meta`
 * / 201 answer.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

/**
 * @covers StoreDash_API_Shipment_Tracking::add_tracking
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class Shipment_Tracking_Legacy_Meta_FallbackTest extends TestCase {

	/** @var StoreDash_API_Shipment_Tracking */
	private $controller;

	/** @var Legacy_Tracking_Order */
	private $order;

	protected function setUp(): void {
		require_once __DIR__ . '/fixtures/legacy-fallback-stubs.php';
		require_once __DIR__ . '/../../inc/api/shipment-tracking.php';

		// The whole point of this file: no extension on this store. If a shared
		// stub ever defines the function, fail here instead of testing the
		// wrong branch.
		$this->assertFalse(
			function_exists( 'wc_st_add_tracking_number' ),
			'wc_st_add_tracking_number() must not exist in this process'
		);

		$this->order                = new Legacy_Tracking_Order();
		$GLOBALS['__test_wc_order'] = $this->order; // shared wc_get_order() (bootstrap).
		$this->controller           = new StoreDash_API_Shipment_Tracking();
	}

	private function request( array $params ): Legacy_Tracking_Request {
		return new Legacy_Tracking_Request( array_merge( array( 'id' => 42 ), $params ) );
	}

	public function test_tracking_with_a_link_is_written_to_the_legacy_meta_and_saved_once(): void {
		$response = $this->controller->add_tracking(
			$this->request(
				array(
					'tracking_number'      => 'X1',
					'tracking_provider'    => 'Dropp',
					'date_shipped'         => 1700000000,
					'custom_tracking_link' => 'https://dropp.is/t/X1',
				)
			)
		);

		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( 201, $response->get_status() );
		$this->assertSame(
			array(
				'success' => true,
				'method'  => 'meta',
			),
			$response->get_data()
		);
		$this->assertSame(
			array(
				'_tracking_provider' => 'dropp',
				'_tracking_number'   => 'X1',
				'_date_shipped'      => 1700000000,
				'_tracking_link'     => 'https://dropp.is/t/X1',
			),
			$this->order->meta,
			'exactly the legacy keys — provider lower-cased, nothing in _wc_shipment_tracking_items'
		);
		$this->assertSame( 1, $this->order->saves, 'meta that is never saved is lost' );
	}

	public function test_tracking_without_a_link_writes_no_link_meta(): void {
		$response = $this->controller->add_tracking(
			$this->request(
				array(
					'tracking_number'   => 'ABC123',
					'tracking_provider' => 'Fedex',
					'date_shipped'      => '1700000000',
				)
			)
		);

		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( 'meta', $response->get_data()['method'] );
		$this->assertSame(
			array(
				'_tracking_provider' => 'fedex',
				'_tracking_number'   => 'ABC123',
				'_date_shipped'      => 1700000000,
			),
			$this->order->meta
		);
		$this->assertSame( 1, $this->order->saves );
	}

	public function test_non_http_link_is_not_written(): void {
		$this->controller->add_tracking(
			$this->request(
				array(
					'tracking_number'      => 'X1',
					'tracking_provider'    => 'Dropp',
					'date_shipped'         => 1700000000,
					'custom_tracking_link' => 'javascript:alert(1)',
				)
			)
		);

		$this->assertArrayNotHasKey( '_tracking_link', $this->order->meta );
		$this->assertSame( 'X1', $this->order->meta['_tracking_number'] );
		$this->assertSame( 1, $this->order->saves );
	}

	public function test_missing_ship_date_falls_back_to_now(): void {
		$before = time();
		$this->controller->add_tracking(
			$this->request(
				array(
					'tracking_number'   => 'X1',
					'tracking_provider' => 'dropp',
				)
			)
		);
		$after = time();

		$this->assertIsInt( $this->order->meta['_date_shipped'] );
		$this->assertGreaterThanOrEqual( $before, $this->order->meta['_date_shipped'] );
		$this->assertLessThanOrEqual( $after, $this->order->meta['_date_shipped'] );
	}

	public function test_a_repeat_call_overwrites_and_is_not_treated_as_a_duplicate(): void {
		// The duplicate guard belongs to the extension branch. Here a second call
		// simply overwrites the three keys — even when the order carries tracking
		// items from an extension that was later removed.
		$this->order->meta['_wc_shipment_tracking_items'] = array(
			array(
				'tracking_number'   => 'X2',
				'tracking_provider' => 'dropp',
			),
		);

		$first  = $this->controller->add_tracking(
			$this->request(
				array(
					'tracking_number'   => 'X1',
					'tracking_provider' => 'dropp',
					'date_shipped'      => 1700000000,
				)
			)
		);
		$second = $this->controller->add_tracking(
			$this->request(
				array(
					'tracking_number'   => 'X2',
					'tracking_provider' => 'dropp',
					'date_shipped'      => 1700000500,
				)
			)
		);

		$this->assertSame( 201, $first->get_status() );
		$this->assertSame( 201, $second->get_status() );
		$this->assertSame(
			array(
				'success' => true,
				'method'  => 'meta',
			),
			$second->get_data()
		);
		$this->assertSame( 'X2', $this->order->meta['_tracking_number'] );
		$this->assertSame( 1700000500, $this->order->meta['_date_shipped'] );
		$this->assertSame( 2, $this->order->saves );
		$this->assertCount( 1, $this->order->meta['_wc_shipment_tracking_items'], 'the old extension items are left alone' );
	}

	public function test_missing_tracking_number_writes_nothing(): void {
		$response = $this->controller->add_tracking( $this->request( array( 'tracking_provider' => 'dropp' ) ) );

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 'missing_tracking_number', $response->get_error_code() );
		$this->assertSame( 400, $response->get_error_data()['status'] );
		$this->assertSame( array(), $this->order->meta );
		$this->assertSame( 0, $this->order->saves );
	}

	public function test_unknown_order_is_a_404(): void {
		$GLOBALS['__test_wc_order'] = false;

		$response = $this->controller->add_tracking( $this->request( array( 'tracking_number' => 'X1' ) ) );

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 'order_not_found', $response->get_error_code() );
		$this->assertSame( 404, $response->get_error_data()['status'] );
		$this->assertSame( 0, $this->order->saves );
	}
}
