<?php
/**
 * Passwords with a quote or backslash (store-credit ultra audit 2026-12-24 CI-14).
 *
 * WordPress and WooCommerce forms hash and check the SLASHED password (it's is
 * hashed as it\'s); a REST parameter arrives unslashed. So:
 * - register and reset must store the slashed form, like the forms do;
 * - login must accept both stored forms, because accounts created through
 *   these routes before the fix (and through wc/v3) hold the unslashed one.
 *
 * Every test runs in its own PHP process (global WordPress doubles).
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

/**
 * @covers StoreDash_API_Customer_Auth
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class Customer_Auth_Password_SlashesTest extends TestCase {

	const EMAIL = 'shopper@example.com';

	protected function setUp(): void {
		require_once __DIR__ . '/fixtures/customer-auth-stubs.php';
		require_once __DIR__ . '/../../inc/api/customer-auth.php';
	}

	public static function passwords(): array {
		return array(
			'plain'         => array( 'correct horse' ),
			'single quote'  => array( "it's mine" ),
			'double quote'  => array( 'say "hi"' ),
			'backslash'     => array( 'back\\slash' ),
			'all three'     => array( "a'b\"c\\d" ),
			'already slash' => array( "it\\'s" ),
			'outer spaces'  => array( " it's " ),
		);
	}

	private function api(): StoreDash_API_Customer_Auth {
		return StoreDash_API_Customer_Auth::instance();
	}

	private function login( string $password, string $email = self::EMAIL ) {
		return $this->api()->login(
			new SD_Auth_Request(
				array(
					'email'    => $email,
					'password' => $password,
				)
			)
		);
	}

	/** wp-login.php / My Account: $_POST is slashed by wp_magic_quotes(). */
	private function wordpress_form_accepts( string $password ): bool {
		return ! is_wp_error( wp_authenticate( self::EMAIL, addslashes( $password ) ) );
	}

	private function assert_logged_in( $result, int $user_id = 1 ): void {
		$this->assertIsArray( $result );
		$this->assertSame( $user_id, $result['customer']['id'] );
		$this->assertSame( 0, SD_Auth_World::$login_failed, 'a good login must not count as a failed one' );
		$this->assertCount( 1, SD_Auth_World::$authenticate_calls );
	}

	/** @dataProvider passwords */
	public function test_login_accepts_a_password_set_on_a_wordpress_form( string $password ): void {
		SD_Auth_World::add_user( 'shopper', self::EMAIL, addslashes( $password ) );

		$this->assert_logged_in( $this->login( $password ) );
	}

	/** @dataProvider passwords */
	public function test_login_still_accepts_a_password_stored_unslashed( string $password ): void {
		SD_Auth_World::add_user( 'shopper', self::EMAIL, $password );

		$this->assert_logged_in( $this->login( $password ) );
	}

	/** @dataProvider passwords */
	public function test_login_by_username_accepts_both_stored_forms( string $password ): void {
		SD_Auth_World::add_user( 'old', 'old@example.com', $password );
		SD_Auth_World::add_user( 'form', 'form@example.com', addslashes( $password ) );

		$this->assertSame( 1, $this->login( $password, 'old' )['customer']['id'] );
		$this->assertSame( 2, $this->login( $password, 'form' )['customer']['id'] );
	}

	/** Core tries the username first, then the email; so must the form check. */
	public function test_login_finds_the_email_account_when_another_username_equals_that_email(): void {
		SD_Auth_World::add_user( self::EMAIL, 'other@example.com', 'something else' );
		SD_Auth_World::add_user( 'shopper', self::EMAIL, "it's mine" );

		$this->assert_logged_in( $this->login( "it's mine" ), 2 );
	}

	/** @dataProvider passwords */
	public function test_register_works_here_and_on_wordpress_forms( string $password ): void {
		$registered = $this->api()->register_customer(
			new SD_Auth_Request(
				array(
					'email'    => self::EMAIL,
					'password' => $password,
				)
			)
		);

		$this->assertIsArray( $registered );
		$this->assertIsArray( $this->login( $password ) );
		$this->assertTrue( $this->wordpress_form_accepts( $password ) );
	}

	/** @dataProvider passwords */
	public function test_reset_works_here_and_on_wordpress_forms( string $password ): void {
		SD_Auth_World::add_user( 'shopper', self::EMAIL, "old'one" );

		$reset = $this->api()->reset_password(
			new SD_Auth_Request(
				array(
					'key'      => 'good-key',
					'login'    => 'shopper',
					'password' => $password,
				)
			)
		);

		$this->assertSame( array( 'success' => true ), $reset );
		$this->assertIsArray( $this->login( $password ) );
		$this->assertTrue( $this->wordpress_form_accepts( $password ) );
		$this->assertInstanceOf( WP_Error::class, $this->login( "old'one" ), 'the old password is dead' );
	}

	/** Change on My Account (slashed) or through wc/v3 customers (unslashed). */
	public function test_login_follows_a_password_change_made_elsewhere(): void {
		$user = SD_Auth_World::add_user( 'shopper', self::EMAIL, "old'one" );

		$user->user_pass = SD_Auth_World::hash( addslashes( "new'one" ) );
		$this->assertIsArray( $this->login( "new'one" ) );
		$this->assertInstanceOf( WP_Error::class, $this->login( "old'one" ) );

		$user->user_pass = SD_Auth_World::hash( "third'one" );
		$this->assertIsArray( $this->login( "third'one" ) );
		$this->assertInstanceOf( WP_Error::class, $this->login( "new'one" ) );
	}

	/** Lockout plugins must see one failure per attempt, and the answer must not tell accounts apart. */
	public function test_wrong_password_and_unknown_account_look_the_same(): void {
		SD_Auth_World::add_user( 'shopper', self::EMAIL, 'right' );
		SD_Auth_World::add_user( 'boss', 'boss@example.com', addslashes( "it's" ), array( 'administrator' ) );

		$wrong = $this->login( "wro'ng" );
		$this->assertSame( 1, SD_Auth_World::$login_failed );
		$this->assertCount( 1, SD_Auth_World::$authenticate_calls );

		$unknown = $this->login( "wro'ng", 'nobody@example.com' );
		$this->assertSame( 2, SD_Auth_World::$login_failed );
		$this->assertCount( 2, SD_Auth_World::$authenticate_calls );

		$staff = $this->login( "it's", 'boss@example.com' );

		$this->assertSame( 'storedash_invalid_credentials', $wrong->get_error_code() );
		$this->assertEquals( $wrong, $unknown );
		$this->assertEquals( $wrong, $staff );
	}

	/** The extra form check costs one hash whether or not the account exists, so it adds no timing signal. */
	public function test_form_check_costs_the_same_for_known_and_unknown_accounts(): void {
		SD_Auth_World::add_user( 'shopper', self::EMAIL, 'right' );

		$cost = function ( string $password, string $email ): int {
			SD_Auth_World::$hash_ops = 0;
			$this->login( $password, $email );
			return SD_Auth_World::$hash_ops;
		};

		$this->assertSame( 1, $cost( "wro'ng", self::EMAIL ) - $cost( 'wrong', self::EMAIL ) );
		$this->assertSame( 1, $cost( "wro'ng", 'nobody@example.com' ) - $cost( 'wrong', 'nobody@example.com' ) );
	}

	public function test_rate_limit_still_stops_before_any_password_check(): void {
		SD_Auth_World::add_user( 'shopper', self::EMAIL, addslashes( "it's" ) );
		for ( $i = 0; $i < StoreDash_API_Customer_Auth::LIMIT_LOGIN_IDENT[0]; $i++ ) {
			$this->login( "wro'ng" );
		}
		SD_Auth_World::$hash_ops = 0;

		$result = $this->login( "it's" );

		$this->assertSame( 'storedash_rate_limited', $result->get_error_code() );
		$this->assertSame( 0, SD_Auth_World::$hash_ops );
	}
}
