<?php
/**
 * POST storedash/v1/orders/notes/bulk must return the notes of the orders that
 * were ASKED FOR — including old ones — not only of the store's newest orders.
 *
 * WooCommerce order queries accept an id list only as `post__in` (HPOS remaps
 * it to `id`; legacy post storage hands it to WP_Query). `include` is not an
 * order query var on either storage, so a query filtered with it returns the
 * newest N orders whatever ids were requested.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'wc_get_orders' ) ) {
	// Same seam as tests/Credit/credit-engine-stubs.php, so whichever loads first works.
	function wc_get_orders( $args ) {
		$GLOBALS['__credit_test_orders_args'] = $args;
		$query                                = $GLOBALS['__credit_test_orders_query'] ?? null;
		return $query ? call_user_func( $query, $args ) : array();
	}
}
if ( ! function_exists( 'wc_get_order_notes' ) ) {
	// Shared seam with tests/Webhooks/Webhook_Order_Notes_AuthorTest.php, so whichever loads first works.
	function wc_get_order_notes( $args ) {
		$notes = $GLOBALS['sd_test_order_notes'] ?? null;
		return $notes ? call_user_func( $notes, $args ) : array();
	}
}
if ( ! function_exists( 'rest_ensure_response' ) ) {
	function rest_ensure_response( $data ) {
		return $data;
	}
}
if ( ! function_exists( 'wc_rest_prepare_date_response' ) ) {
	function wc_rest_prepare_date_response( $date, $utc = true ) {
		return $date->date( 'Y-m-d\TH:i:s' );
	}
}

require_once __DIR__ . '/../../inc/api/orders.php';

if ( ! class_exists( 'SD_Test_Bulk_Notes_Request' ) ) {
	/** Minimal WP_REST_Request double carrying the (already sanitized) order_ids. */
	class SD_Test_Bulk_Notes_Request {
		private $order_ids;

		public function __construct( array $order_ids ) {
			$this->order_ids = $order_ids;
		}

		public function get_param( $key ) {
			return 'order_ids' === $key ? $this->order_ids : null;
		}
	}
}

if ( ! class_exists( 'SD_Test_Note_Date' ) ) {
	/** Minimal WC_DateTime double. */
	class SD_Test_Note_Date {
		public function date( $format ) {
			return gmdate( $format, 1767607200 ); // 2026-01-05T10:00:00Z.
		}
	}
}

/**
 * @covers StoreDash_API_Orders
 */
class Bulk_Order_NotesTest extends TestCase {

	/** @var int[] Order ids wc_get_order_notes() was asked for. */
	private $notes_fetched_for = array();

	protected function setUp(): void {
		$this->notes_fetched_for = array();

		// A store with orders 10..1, newest first. Like both real order stores,
		// the query narrows by id ONLY through `post__in`, ignores an `include`
		// arg, sorts newest first and applies the limit.
		$GLOBALS['__credit_test_orders_args']  = null;
		$GLOBALS['__credit_test_orders_query'] = function ( $args ) {
			$ids = array( 10, 9, 8, 7, 6, 5, 4, 3, 2, 1 );
			if ( isset( $args['post__in'] ) ) {
				$ids = array_values( array_intersect( $ids, (array) $args['post__in'] ) );
			}
			return array_slice( $ids, 0, (int) ( $args['limit'] ?? 10 ) );
		};

		$GLOBALS['sd_test_order_notes'] = function ( $args ) {
			$this->notes_fetched_for[] = $args['order_id'];
			return array(
				(object) array(
					'id'            => 100 + $args['order_id'],
					'added_by'      => 'system',
					'date_created'  => new SD_Test_Note_Date(),
					'content'       => 'Order status changed from Processing to Completed.',
					'customer_note' => 0,
				),
			);
		};
	}

	protected function tearDown(): void {
		$GLOBALS['__credit_test_orders_args']  = null;
		$GLOBALS['__credit_test_orders_query'] = null;
		unset( $GLOBALS['sd_test_order_notes'] );
	}

	private function bulk_notes( array $order_ids ): array {
		return ( new StoreDash_API_Orders() )->get_bulk_notes( new SD_Test_Bulk_Notes_Request( $order_ids ) );
	}

	public function test_old_orders_get_their_notes(): void {
		// Two OLD orders: the store's two newest are 10 and 9.
		$response = $this->bulk_notes( array( 3, 5 ) );

		$this->assertNotEmpty( $response['notes'][3], 'order 3 has notes but the route returned none' );
		$this->assertNotEmpty( $response['notes'][5], 'order 5 has notes but the route returned none' );
		$this->assertSame( array( 3, 5 ), $this->notes_fetched_for );
	}

	public function test_requested_ids_are_sent_in_the_key_order_queries_honour(): void {
		$this->bulk_notes( array( 3, 5 ) );

		$args = $GLOBALS['__credit_test_orders_args'];
		$this->assertSame( array( 3, 5 ), $args['post__in'] ?? null );
		$this->assertArrayNotHasKey( 'include', $args );
		$this->assertSame( 2, $args['limit'] );
		$this->assertSame( 'ids', $args['return'] );
	}

	public function test_new_and_old_orders_in_one_request_all_get_notes(): void {
		$response = $this->bulk_notes( array( 10, 1, 6 ) );

		$this->assertSame( array( 10, 1, 6 ), array_keys( $response['notes'] ) );
		foreach ( array( 10, 1, 6 ) as $order_id ) {
			$this->assertCount( 1, $response['notes'][ $order_id ] );
			$this->assertSame( 100 + $order_id, $response['notes'][ $order_id ][0]['id'] );
		}
	}

	public function test_an_id_that_is_not_an_order_gets_an_empty_list_and_no_note_lookup(): void {
		$response = $this->bulk_notes( array( 999, 4 ) );

		$this->assertSame( array(), $response['notes'][999] );
		$this->assertNotEmpty( $response['notes'][4] );
		$this->assertSame( array( 4 ), $this->notes_fetched_for );
	}

	public function test_response_shape_is_unchanged(): void {
		$response = $this->bulk_notes( array( 3 ) );

		$this->assertSame(
			array(
				'notes' => array(
					3 => array(
						array(
							'id'               => 103,
							'author'           => 'system',
							'date_created'     => '2026-01-05T10:00:00',
							'date_created_gmt' => '2026-01-05T10:00:00',
							'note'             => 'Order status changed from Processing to Completed.',
							'customer_note'    => false,
						),
					),
				),
			),
			$response
		);
	}
}
