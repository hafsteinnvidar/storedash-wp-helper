<?php
/**
 * Shopper account emails through Storedash: a shopper must always end up with
 * exactly one email, whatever Storedash does.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

/**
 * @covers StoreDash_Account_Emails
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class Account_EmailsTest extends TestCase {

	const EMAIL = 'jona@example.com';
	const LOGIN = 'jóna+1';
	const KEY   = 'SECRETKEY';

	/** @var array[] Calls that reached the original mailer. */
	private $wp_mail = array();

	protected function setUp(): void {
		require_once __DIR__ . '/fixtures/account-emails-stubs.php';
		require_once __DIR__ . '/../../inc/modules/account-emails.php';

		$GLOBALS['__seo_options']  = array(
			'woodash_store_id'       => '42',
			'woodash_webhook_secret' => 'shh',
		);
		SD_Mail_World::$response = $this->answer( 200, '{"sent":true}' );
		$this->add_user();
	}

	private function answer( int $code, string $body ): array {
		return array(
			'code' => $code,
			'body' => $body,
		);
	}

	private function add_user( array $roles = array( 'customer' ) ): WP_User {
		$user                              = new WP_User();
		$user->ID                          = 7;
		$user->user_login                  = self::LOGIN;
		$user->user_email                  = self::EMAIL;
		$user->first_name                  = 'Jóna';
		$user->roles                       = $roles;
		SD_Mail_World::$users[ self::LOGIN ] = $user;
		return $user;
	}

	/** Send like WC_Email::send() does. */
	private function woo_send( string $id, array $props = array(), string $to = self::EMAIL ) {
		$email    = (object) array_merge(
			array(
				'id'         => $id,
				'user_login' => self::LOGIN,
				'reset_key'  => self::KEY,
			),
			$props
		);
		$original = function ( ...$args ) {
			$this->wp_mail[] = $args;
			return true;
		};
		$callback = ( SD_Mail_World::$filters['woocommerce_mail_callback'][0] )( $original, $email );
		return $callback( $to, 'Subject', 'Body', 'Headers', array() );
	}

	private function wp_reset( $user = null, string $message = 'original' ) {
		return ( SD_Mail_World::$filters['retrieve_password_message'][0] )( $message, self::KEY, self::LOGIN, $user ?? SD_Mail_World::$users[ self::LOGIN ] );
	}

	private function payload(): array {
		return json_decode( SD_Mail_World::$posts[0][1]['body'], true );
	}

	public function test_reset_goes_out_once_through_storedash(): void {
		$this->assertTrue( $this->woo_send( 'customer_reset_password' ) );
		$this->assertSame( array(), $this->wp_mail );
		$this->assertCount( 1, SD_Mail_World::$posts );

		list( $url, $args ) = SD_Mail_World::$posts[0];
		$this->assertSame( 'https://app.storedash.io/api/email/account', $url );
		$this->assertSame( hash_hmac( 'sha256', $args['body'], 'shh' ), $args['headers']['X-WooDash-Signature'] );
		$this->assertSame( 0, $args['redirection'] );
		$this->assertTrue( $args['sslverify'] );

		$payload = $this->payload();
		$this->assertEqualsWithDelta( time(), $payload['timestamp'], 5 );
		unset( $payload['timestamp'] );
		$this->assertSame(
			array(
				'store_id'      => 42,
				'email_type'    => 'password_reset',
				'user_id'       => 7,
				'to'            => self::EMAIL,
				'first_name'    => 'Jóna',
				'action_url'    => 'https://wp.shop.test/my-account/lost-password/?key=SECRETKEY&id=7&login=j%C3%B3na%2B1',
				'sets_password' => true,
				'link_ttl'      => 86400,
			),
			$payload
		);
	}

	public static function not_sent(): array {
		return array(
			'off'           => array( 409, '{"sent":false}', false ),
			'bad signature' => array( 401, '{"sent":false}', false ),
			'server error'  => array( 500, '', true ),
			'mail failed'   => array( 502, '{"sent":false}', true ),
			'html page'     => array( 200, '<html>', false ),
			'empty'         => array( 200, '', false ),
			'truthy string' => array( 200, '{"sent":"true"}', false ),
			'says no'       => array( 200, '{"sent":false}', false ),
			'redirect'      => array( 302, '{"sent":true}', false ),
			'error + sent'  => array( 500, '{"sent":true}', true ),
		);
	}

	/** @dataProvider not_sent */
	public function test_anything_but_a_clear_yes_sends_the_original( int $code, string $body, bool $pauses ): void {
		SD_Mail_World::$response = $this->answer( $code, $body );

		$this->assertTrue( $this->woo_send( 'customer_reset_password' ) );
		$this->assertSame( array( array( self::EMAIL, 'Subject', 'Body', 'Headers', array() ) ), $this->wp_mail );
		$this->assertSame( $pauses, (bool) get_transient( StoreDash_Account_Emails::PAUSE_TRANSIENT ) );

		SD_Mail_World::$transients = array();
		$this->assertSame( 'original', $this->wp_reset() );
		$this->assertStringNotContainsString( self::KEY, json_encode( StoreDash_Helpers::$logs ) );
	}

	public function test_an_outage_is_waited_for_only_once(): void {
		SD_Mail_World::$response = new WP_Error( 'http_request_failed', 'timed out' );

		$this->woo_send( 'customer_reset_password' );
		$this->woo_send( 'customer_reset_password' );
		$this->assertSame( 'original', $this->wp_reset() );

		$this->assertCount( 1, SD_Mail_World::$posts );
		$this->assertCount( 2, $this->wp_mail );
	}

	public function test_a_crash_sends_the_original_and_logs_no_link(): void {
		SD_Mail_World::$response = new RuntimeException( 'boom ' . self::KEY );

		$this->assertTrue( $this->woo_send( 'customer_reset_password' ) );
		$this->assertCount( 1, $this->wp_mail );
		$this->assertSame( 'original', $this->wp_reset() );
		$this->assertStringNotContainsString( self::KEY, json_encode( StoreDash_Helpers::$logs ) );
	}

	public function test_staff_keep_the_wordpress_email(): void {
		$this->add_user( array( 'customer', 'shop_manager' ) );

		$this->woo_send( 'customer_reset_password' );
		$this->woo_send( 'customer_new_account' );
		$this->assertSame( 'original', $this->wp_reset() );
		$this->assertSame( array(), SD_Mail_World::$posts );
		$this->assertCount( 2, $this->wp_mail );
	}

	public function test_previews_and_other_recipients_stay_in_woocommerce(): void {
		$this->woo_send( 'customer_reset_password', array( 'user_login' => 'user_preview' ), 'admin@example.com' );
		$this->woo_send( 'customer_reset_password', array(), 'admin@example.com' );
		$this->woo_send( 'customer_reset_password', array(), self::EMAIL . ', admin@example.com' );
		$this->woo_send( 'customer_reset_password', array( 'reset_key' => '' ) );

		$this->assertSame( array(), SD_Mail_World::$posts );
		$this->assertCount( 4, $this->wp_mail );
	}

	public function test_other_emails_and_disconnected_stores_are_untouched(): void {
		$filter = SD_Mail_World::$filters['woocommerce_mail_callback'][0];
		$this->assertSame( 'wp_mail', $filter( 'wp_mail', (object) array( 'id' => 'customer_processing_order' ) ) );
		$this->assertSame( 'wp_mail', $filter( 'wp_mail' ) );

		$GLOBALS['__seo_options']['woodash_webhook_secret'] = '';
		$this->woo_send( 'customer_reset_password' );
		$GLOBALS['__seo_options']['woodash_webhook_secret']    = 'shh';
		$GLOBALS['__seo_options']['storedash_account_email_url'] = '';
		$this->woo_send( 'customer_reset_password' );
		$this->assertSame( array(), SD_Mail_World::$posts );
		$this->assertCount( 2, $this->wp_mail );
	}

	public function test_wordpress_reset_is_replaced_by_storedash(): void {
		$this->assertSame( '', $this->wp_reset() );
		$this->assertSame( 'https://wp.shop.test/wp-login.php?action=rp&key=SECRETKEY&login=j%C3%B3na%2B1', $this->payload()['action_url'] );
	}

	public function test_an_already_empty_wordpress_message_stays_silent(): void {
		$this->assertSame( '', $this->wp_reset( null, '' ) );
		$this->assertSame( array(), SD_Mail_World::$posts );
	}

	public function test_headless_stores_link_to_the_storefront(): void {
		$GLOBALS['__seo_options']['storedash_storefront_url'] = 'https://shop.test/';
		$reset = 'https://shop.test/endursetja-lykilord?key=SECRETKEY&login=j%C3%B3na%2B1';

		$this->woo_send( 'customer_reset_password' );
		$this->wp_reset();
		$this->woo_send(
			'customer_new_account',
			array(
				'password_generated' => true,
				'set_password_url'   => 'https://wp.shop.test/my-account/lost-password/?action=newaccount&key=SECRETKEY&login=x',
			)
		);
		$this->woo_send( 'customer_new_account', array( 'password_generated' => false ) );

		$links = array_map(
			static function ( $post ) {
				return json_decode( $post[1]['body'], true )['action_url'];
			},
			SD_Mail_World::$posts
		);
		$this->assertSame( array( $reset, $reset, $reset, 'https://shop.test/minar-sidur' ), $links );
	}

	public function test_new_account_never_sends_the_password(): void {
		$this->assertTrue(
			$this->woo_send(
				'customer_new_account',
				array(
					'user_pass'          => 'hunter2',
					'password_generated' => false,
				)
			)
		);
		$this->assertStringNotContainsString( 'hunter2', SD_Mail_World::$posts[0][1]['body'] );
		$this->assertSame( 'https://wp.shop.test/my-account/', $this->payload()['action_url'] );
		$this->assertFalse( $this->payload()['sets_password'] );
		$this->assertArrayNotHasKey( 'link_ttl', $this->payload() );
	}

	public function test_new_account_without_a_usable_password_link_stays_in_woocommerce(): void {
		$this->woo_send( 'customer_new_account', array( 'password_generated' => true ) );
		$this->woo_send(
			'customer_new_account',
			array(
				'password_generated' => true,
				'set_password_url'   => 'https://wp.shop.test/my-account/',
			)
		);
		$this->assertSame( array(), SD_Mail_World::$posts );
		$this->assertCount( 2, $this->wp_mail );
	}

	public function test_a_long_accented_name_does_not_break_the_request(): void {
		SD_Mail_World::$meta['billing_first_name'] = str_repeat( 'é', 150 );
		$this->assertTrue( $this->woo_send( 'customer_reset_password' ) );
		$this->assertSame( str_repeat( 'é', 100 ), $this->payload()['first_name'] );
	}
}
