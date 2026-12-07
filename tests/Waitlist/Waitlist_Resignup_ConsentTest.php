<?php
/**
 * Unit tests for the marketing consent box on the waitlist form: which
 * opt-in webhooks a signup sends, on a first signup and when a shopper who
 * is already waiting comes back and changes how they want to hear.
 *
 * The box means "market to me on the channel(s) I picked": Email → the
 * e-mail opt-in, SMS → the SMS consent, Both → both.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Services\Waitlist\Waitlist_Handler;

require_once __DIR__ . '/waitlist-stubs.php';
require_once __DIR__ . '/../../inc/services/waitlist/class-waitlist-config.php';
require_once __DIR__ . '/../../inc/services/waitlist/class-waitlist-handler.php';

/**
 * @covers \StoreDash\Services\Waitlist\Waitlist_Handler
 */
class Waitlist_Resignup_ConsentTest extends TestCase {

	/** @var Waitlist_Test_WPDB */
	private $db;

	/** @var mixed */
	private $previous_wpdb;

	protected function setUp(): void {
		Optin_Test_WP::reset();
		$GLOBALS['__seo_options']['woodash_store_id']       = 77;
		$GLOBALS['__seo_options']['woodash_webhook_secret'] = 'secret';
		$GLOBALS['__test_products'][10]                    = new Waitlist_Test_Product( 10 );

		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
		$this->db            = new Waitlist_Test_WPDB();
		$GLOBALS['wpdb']     = $this->db;
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->previous_wpdb;
		unset( $GLOBALS['__test_products'][10] );
	}

	private function entry( array $overrides = array() ): array {
		return array_merge(
			array(
				'product_id'     => 10,
				'customer_email' => 'shopper@example.com',
				'customer_name'  => 'Shopper',
			),
			$overrides
		);
	}

	/** The shopper is already waiting, by e-mail, with no phone on file. */
	private function seed_pending_email_row(): void {
		$this->db->pending_row = array(
			'id'             => 5,
			'store_id'       => 77,
			'customer_name'  => 'Stored Name',
			'customer_phone' => null,
			'notify_channel' => 'email',
			'language'       => 'is',
		);
	}

	/** Decoded bodies of every webhook POST so far, keyed by nothing, in send order. */
	private function sent(): array {
		$bodies = array();
		foreach ( Optin_Test_WP::$posts as $post ) {
			$bodies[] = json_decode( (string) $post['args']['body'], true );
		}
		return $bodies;
	}

	/** Event names of every webhook POST so far, in send order. */
	private function sent_events(): array {
		return array_column( $this->sent(), 'event' );
	}

	/** `data` of the first POST with the given event. */
	private function data_of( string $event ): array {
		foreach ( $this->sent() as $body ) {
			if ( $event === $body['event'] ) {
				return $body['data'];
			}
		}
		$this->fail( 'no ' . $event . ' webhook was sent' );
	}

	// ---- First signup (unchanged behaviour) ---------------------------------------------------

	public function test_first_signup_by_email_with_the_box_ticked_sends_the_email_optin(): void {
		Waitlist_Handler::create_entry( $this->entry( array( 'marketing_optin' => true ) ) );

		$this->assertSame( array( 'waitlist.created', 'subscription.optin' ), $this->sent_events() );
		$this->assertSame(
			array(
				'email'       => 'shopper@example.com',
				'customer_id' => null,
				'source'      => 'waitlist_optin',
				'initiator'   => 'customer',
			),
			$this->data_of( 'subscription.optin' )
		);
	}

	public function test_first_signup_by_sms_with_the_box_ticked_sends_the_sms_consent(): void {
		Waitlist_Handler::create_entry(
			$this->entry(
				array(
					'notify_channel'  => 'sms',
					'customer_phone'  => '5551234',
					'marketing_optin' => true,
					'consent_text'    => 'Text me about offers',
					'customer_id'     => 12,
				)
			)
		);

		$this->assertSame( array( 'waitlist.created', 'subscription.sms_optin' ), $this->sent_events() );
		$this->assertSame(
			array(
				'email'        => 'shopper@example.com',
				'customer_id'  => 12,
				'source'       => 'waitlist_optin',
				'initiator'    => 'customer',
				'phone'        => '5551234',
				'consent_text' => 'Text me about offers',
			),
			$this->data_of( 'subscription.sms_optin' )
		);
	}

	public function test_first_signup_by_both_with_the_box_ticked_sends_both(): void {
		Waitlist_Handler::create_entry(
			$this->entry(
				array(
					'notify_channel'  => 'both',
					'customer_phone'  => '5551234',
					'marketing_optin' => true,
					'consent_text'    => 'Email and text me',
				)
			)
		);

		$this->assertSame(
			array( 'waitlist.created', 'subscription.optin', 'subscription.sms_optin' ),
			$this->sent_events()
		);
	}

	public function test_first_signup_without_the_box_sends_no_optin(): void {
		Waitlist_Handler::create_entry(
			$this->entry(
				array(
					'notify_channel' => 'both',
					'customer_phone' => '5551234',
				)
			)
		);

		$this->assertSame( array( 'waitlist.created' ), $this->sent_events() );
	}

	// ---- Re-signup that changes the channel -----------------------------------------------------

	/**
	 * Joined by e-mail without the box; comes back, picks SMS, enters a phone
	 * and ticks "Text me about new products and offers".
	 */
	public function test_switching_to_sms_with_the_box_ticked_sends_the_sms_consent(): void {
		$this->seed_pending_email_row();

		$result = Waitlist_Handler::create_entry(
			$this->entry(
				array(
					'notify_channel'  => 'sms',
					'customer_phone'  => '5551234',
					'marketing_optin' => true,
					'consent_text'    => 'Text me about offers',
					'customer_id'     => 12,
				)
			)
		);

		$this->assertSame(
			array(
				'id'      => 5,
				'updated' => true,
			),
			$result
		);
		$this->assertSame(
			array( 'waitlist.created', 'subscription.sms_optin' ),
			$this->sent_events(),
			'the SMS consent the shopper just gave must be sent'
		);
		$this->assertSame(
			array(
				'email'        => 'shopper@example.com',
				'customer_id'  => 12,
				'source'       => 'waitlist_optin',
				'initiator'    => 'customer',
				'phone'        => '5551234',
				'consent_text' => 'Text me about offers',
			),
			$this->data_of( 'subscription.sms_optin' )
		);
	}

	public function test_switching_to_both_with_the_box_ticked_sends_both(): void {
		$this->seed_pending_email_row();

		Waitlist_Handler::create_entry(
			$this->entry(
				array(
					'notify_channel'  => 'both',
					'customer_phone'  => '5551234',
					'marketing_optin' => true,
					'consent_text'    => 'Email and text me',
				)
			)
		);

		$this->assertSame(
			array( 'waitlist.created', 'subscription.optin', 'subscription.sms_optin' ),
			$this->sent_events()
		);
		$this->assertSame( 'shopper@example.com', $this->data_of( 'subscription.optin' )['email'] );
		$this->assertSame( '5551234', $this->data_of( 'subscription.sms_optin' )['phone'] );
	}

	/** Was SMS, switches back to e-mail and ticks the (e-mail) box: e-mail opt-in only. */
	public function test_switching_to_email_with_the_box_ticked_sends_only_the_email_optin(): void {
		$this->db->pending_row = array(
			'id'             => 5,
			'store_id'       => 77,
			'customer_name'  => 'Stored Name',
			'customer_phone' => '5551234',
			'notify_channel' => 'sms',
			'language'       => 'is',
		);

		Waitlist_Handler::create_entry(
			$this->entry(
				array(
					'notify_channel'  => 'email',
					'marketing_optin' => true,
				)
			)
		);

		$this->assertSame( array( 'waitlist.created', 'subscription.optin' ), $this->sent_events() );
	}

	/** No tick, no consent: a channel change alone never signs anyone up for marketing. */
	public function test_switching_channel_without_the_box_sends_no_optin(): void {
		$this->seed_pending_email_row();

		Waitlist_Handler::create_entry(
			$this->entry(
				array(
					'notify_channel' => 'both',
					'customer_phone' => '5551234',
				)
			)
		);

		$this->assertSame( array( 'waitlist.created' ), $this->sent_events() );
	}

	/** The box changes nothing about the row or the entry webhook. */
	public function test_the_box_does_not_change_the_stored_row_or_the_entry_webhook(): void {
		$change = array(
			'notify_channel' => 'sms',
			'customer_phone' => '5551234',
		);

		$this->seed_pending_email_row();
		Waitlist_Handler::create_entry( $this->entry( $change ) );
		$updates_without = $this->db->updates;
		$entry_without   = $this->data_of( 'waitlist.created' );

		Optin_Test_WP::reset();
		$GLOBALS['__seo_options']['woodash_store_id']       = 77;
		$GLOBALS['__seo_options']['woodash_webhook_secret'] = 'secret';
		$this->db->updates                                  = array();

		Waitlist_Handler::create_entry(
			$this->entry(
				$change + array(
					'marketing_optin' => true,
					'consent_text'    => 'Text me about offers',
				)
			)
		);

		$this->assertSame( $updates_without, $this->db->updates );
		$this->assertSame( $entry_without, $this->data_of( 'waitlist.created' ) );
		$this->assertSame(
			array(
				array(
					'data'  => array(
						'notify_channel' => 'sms',
						'customer_phone' => '5551234',
						'updated_at'     => '2026-10-19 12:00:00',
					),
					'where' => array(
						'id'     => 5,
						'status' => 'pending',
					),
				),
			),
			$this->db->updates,
			'only the channel, the phone and updated_at are written'
		);
		$this->assertEmpty( $this->db->inserts );
	}

	/**
	 * Same channel, same phone → "already on the waitlist". Nothing is sent
	 * here today, ticked box or not (whether a repeat submit should record
	 * the consent is an open product decision, audit 2026-12-07 CI-78).
	 */
	public function test_repeat_signup_with_nothing_changed_sends_nothing(): void {
		$this->seed_pending_email_row();

		$result = Waitlist_Handler::create_entry( $this->entry( array( 'marketing_optin' => true ) ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'storedash_waitlist_duplicate', $result->get_error_code() );
		$this->assertSame( array(), $this->sent_events() );
		$this->assertEmpty( $this->db->updates );
	}
}
