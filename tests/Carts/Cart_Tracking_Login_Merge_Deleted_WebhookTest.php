<?php
/**
 * On login, a shopper who already owns a cart token drops the guest session
 * cart: the local row is deleted and the session switches to the account's
 * token. The guest cart may already be synced to Storedash, where it stayed
 * 'active' until the abandon sweep turned it into a stray abandoned cart.
 *
 * The merge now also sends cart.deleted — but only for a plain tracked cart.
 * A cart tied to a recovery link, or one that already moved past 'none', must
 * never be removed on the Storedash side (its recovery history cascades away).
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/cart-stubs.php';

/** Cart_Test_Wpdb plus the delete() the login merge issues. */
class G1_Login_Merge_Wpdb extends Cart_Test_Wpdb {
	public function delete( $table, $where ) {
		$token = $where['cart_token'] ?? null;
		if ( null === $token || ! isset( $this->rows[ $token ] ) ) {
			return 0;
		}
		unset( $this->rows[ $token ] );
		$this->writes[] = array(
			'op'    => 'delete',
			'token' => $token,
			'data'  => $where,
		);
		return 1;
	}
}

/**
 * @covers \StoreDash\Carts\Services\Cart_Tracking::link_customer_existing_cart
 */
class Cart_Tracking_Login_Merge_Deleted_WebhookTest extends TestCase {

	const GUEST_TOKEN   = 'tok_guest_session';
	const ACCOUNT_TOKEN = 'tok_account';
	const USER_ID       = 9;

	/** @var Cart_Test_Tracking */
	private $tracking;

	protected function setUp(): void {
		Cart_Test_State::reset();
		$GLOBALS['wpdb'] = new G1_Login_Merge_Wpdb();
		$this->tracking  = new Cart_Test_Tracking();

		Cart_Test_State::$wc->session->set( 'woodash_cart_token', self::GUEST_TOKEN );
		Cart_Test_State::$user_meta[ self::USER_ID ] = array( '_woodash_cart_token' => self::ACCOUNT_TOKEN );
	}

	private function log_in(): void {
		$this->tracking->link_customer_existing_cart( 'member', (object) array( 'ID' => self::USER_ID ) );
	}

	public function test_plain_guest_cart_is_deleted_locally_and_in_storedash(): void {
		global $wpdb;
		$wpdb->seed( self::GUEST_TOKEN, array( 'recovery_status' => 'none' ) );

		$this->log_in();

		$this->assertArrayNotHasKey( self::GUEST_TOKEN, $wpdb->rows );
		$this->assertSame( self::ACCOUNT_TOKEN, Cart_Test_State::$wc->session->get( 'woodash_cart_token' ) );
		$this->assertSame(
			array(
				array(
					'action' => 'deleted',
					'cart'   => array( 'cart_token' => self::GUEST_TOKEN ),
				),
			),
			$this->tracking->webhooks
		);
	}

	/** @return array<string, array{string}> */
	public function non_plain_statuses(): array {
		return array(
			'abandoned'             => array( 'abandoned' ),
			'recovery link clicked' => array( 'pending' ),
			'converted'             => array( 'converted' ),
			'recovered'             => array( 'recovered' ),
		);
	}

	/**
	 * @dataProvider non_plain_statuses
	 */
	public function test_cart_past_none_is_only_dropped_locally( string $recovery_status ): void {
		global $wpdb;
		$wpdb->seed( self::GUEST_TOKEN, array( 'recovery_status' => $recovery_status ) );

		$this->log_in();

		$this->assertArrayNotHasKey( self::GUEST_TOKEN, $wpdb->rows );
		$this->assertSame( array(), $this->tracking->webhooks );
	}

	public function test_session_pending_recovery_is_never_deleted_in_storedash(): void {
		global $wpdb;
		$wpdb->seed( self::GUEST_TOKEN, array( 'recovery_status' => 'none' ) );
		Cart_Test_State::$wc->session->set( 'woodash_pending_recovery', true );

		$this->log_in();

		$this->assertSame( array(), $this->tracking->webhooks );
	}

	public function test_user_meta_pending_recovery_is_never_deleted_in_storedash(): void {
		global $wpdb;
		$wpdb->seed( self::GUEST_TOKEN, array( 'recovery_status' => 'none' ) );
		Cart_Test_State::$user_meta[ self::USER_ID ]['_woodash_pending_recovery'] = true;

		$this->log_in();

		$this->assertSame( array(), $this->tracking->webhooks );
	}

	public function test_no_local_row_sends_nothing(): void {
		$this->log_in();

		$this->assertSame( array(), $this->tracking->webhooks );
	}

	public function test_same_token_is_left_alone(): void {
		global $wpdb;
		Cart_Test_State::$user_meta[ self::USER_ID ]['_woodash_cart_token'] = self::GUEST_TOKEN;
		$wpdb->seed( self::GUEST_TOKEN, array( 'recovery_status' => 'none' ) );

		$this->log_in();

		$this->assertArrayHasKey( self::GUEST_TOKEN, $wpdb->rows );
		$this->assertSame( array(), $this->tracking->webhooks );
	}
}
