<?php
/**
 * Order notes added to StoreDash-bound order webhooks: a note written by a staff
 * member must carry that person's name, not 'WooCommerce'.
 *
 * WooCommerce stores the writer's DISPLAY NAME as the note author
 * (WC_Order::add_order_note) and wc_get_order_notes() exposes it as `added_by`
 * ('system' for WooCommerce's own notes) — it is not a login.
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
if ( ! function_exists( 'wc_get_order_notes' ) ) {
	// Shared seam with tests/Orders/Bulk_Order_NotesTest.php, so whichever loads first works.
	function wc_get_order_notes( $args ) {
		$notes = $GLOBALS['sd_test_order_notes'] ?? null;
		return $notes ? call_user_func( $notes, $args ) : array();
	}
}
// WordPress user lookups, by LOGIN as WordPress does it. The notes code must not
// need them; they exist so a login-based author lookup fails on its result
// rather than on a missing function.
if ( ! function_exists( 'get_users' ) ) {
	function get_users( $args = array() ) {
		$GLOBALS['sd_test_get_users_calls'] = ( $GLOBALS['sd_test_get_users_calls'] ?? 0 ) + 1;
		$logins                             = $args['login__in'] ?? array();
		return array_values(
			array_filter(
				$GLOBALS['sd_test_users'] ?? array(),
				function ( $user ) use ( $logins ) {
					return in_array( $user->user_login, $logins, true );
				}
			)
		);
	}
}
if ( ! function_exists( 'cache_users' ) ) {
	function cache_users( $ids ) {}
}
if ( ! function_exists( 'get_userdata' ) ) {
	function get_userdata( $id ) {
		foreach ( $GLOBALS['sd_test_users'] ?? array() as $user ) {
			if ( $user->ID === $id ) {
				return $user;
			}
		}
		return false;
	}
}

require_once __DIR__ . '/../../inc/services/webhooks/webhook-payload-modifier.php';

/**
 * @covers StoreDash_Webhook_Payload_Modifier
 */
class Webhook_Order_Notes_AuthorTest extends TestCase {

	protected function setUp(): void {
		// A staff user whose display name differs from their login.
		$GLOBALS['sd_test_users']           = array(
			(object) array(
				'ID'           => 7,
				'user_login'   => 'jon',
				'display_name' => 'Jón Jónsson',
			),
		);
		$GLOBALS['sd_test_get_users_calls'] = 0;
		$GLOBALS['sd_test_order_notes']     = function () {
			return array(
				(object) array(
					'id'            => 1,
					'date_created'  => '2026-01-05T10:00:00',
					'content'       => 'Order status changed from Processing to Completed.',
					'customer_note' => false,
					'added_by'      => 'Jón Jónsson',
				),
				(object) array(
					'id'            => 2,
					'date_created'  => '2026-01-05T09:00:00',
					'content'       => 'Payment received.',
					'customer_note' => false,
					'added_by'      => 'system',
				),
				(object) array(
					'id'            => 3,
					'date_created'  => '2026-01-05T08:00:00',
					'content'       => 'Your parcel is on its way.',
					'customer_note' => true,
					'added_by'      => 'Jón Jónsson',
				),
				(object) array(
					'id'            => 4,
					'date_created'  => '2026-01-05T07:00:00',
					'content'       => 'Stock levels reduced.',
					'customer_note' => false,
					'added_by'      => '',
				),
			);
		};
	}

	protected function tearDown(): void {
		unset( $GLOBALS['sd_test_users'], $GLOBALS['sd_test_get_users_calls'], $GLOBALS['sd_test_order_notes'] );
	}

	private function order_notes( int $order_id ): array {
		$modifier = new StoreDash_Webhook_Payload_Modifier();
		$method   = new ReflectionMethod( $modifier, 'get_order_notes' );
		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}
		return $method->invoke( $modifier, $order_id );
	}

	public function test_staff_note_keeps_the_staff_display_name_as_author(): void {
		$notes = $this->order_notes( 123 );

		$this->assertFalse( $notes[0]['is_system_note'] );
		$this->assertSame( 'Jón Jónsson', $notes[0]['author'] );
	}

	public function test_staff_note_to_the_customer_keeps_the_staff_name_and_the_customer_flag(): void {
		$notes = $this->order_notes( 123 );

		$this->assertTrue( $notes[2]['customer_note'] );
		$this->assertFalse( $notes[2]['is_system_note'] );
		$this->assertSame( 'Jón Jónsson', $notes[2]['author'] );
	}

	public function test_system_notes_are_still_signed_woocommerce(): void {
		$notes = $this->order_notes( 123 );

		// WooCommerce's own note.
		$this->assertTrue( $notes[1]['is_system_note'] );
		$this->assertSame( 'WooCommerce', $notes[1]['author'] );
		// A note with no author at all.
		$this->assertTrue( $notes[3]['is_system_note'] );
		$this->assertSame( 'WooCommerce', $notes[3]['author'] );
	}

	public function test_note_shape_is_unchanged(): void {
		$notes = $this->order_notes( 123 );

		$this->assertCount( 4, $notes );
		$this->assertSame(
			array(
				'id'             => 1,
				'date_created'   => '2026-01-05T10:00:00',
				'note'           => 'Order status changed from Processing to Completed.',
				'customer_note'  => false,
				'author'         => 'Jón Jónsson',
				'is_system_note' => false,
			),
			$notes[0]
		);
		$this->assertSame(
			array(
				'id'             => 2,
				'date_created'   => '2026-01-05T09:00:00',
				'note'           => 'Payment received.',
				'customer_note'  => false,
				'author'         => 'WooCommerce',
				'is_system_note' => true,
			),
			$notes[1]
		);
	}

	public function test_author_does_not_depend_on_a_user_lookup(): void {
		// The writer's account may be renamed or deleted later; the note still
		// carries the name WooCommerce saved with it.
		$GLOBALS['sd_test_users'] = array();

		$notes = $this->order_notes( 123 );

		$this->assertSame( 'Jón Jónsson', $notes[0]['author'] );
		$this->assertSame( 0, $GLOBALS['sd_test_get_users_calls'] );
	}
}
