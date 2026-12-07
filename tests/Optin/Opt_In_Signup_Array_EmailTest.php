<?php
/**
 * A crafted newsletter-signup submit whose email field is an array
 * (`email[]=x`).
 *
 * WordPress's sanitize_email() only takes text. Handed an array it is a fatal
 * TypeError on PHP 8, which the handler's `catch ( \Exception )` does not
 * catch — the shopper-facing widget got an HTML server error and the store a
 * fatal log line. The handler now reads the field only when it is text; an
 * array gets the normal "enter a valid email address" answer. Text values
 * behave exactly as before.
 *
 * Every test runs in its own PHP process: the fixture defines doubles that
 * must not leak into other suites.
 *
 * @package StoreDash\Tests\Optin
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Services\Optin\Opt_In_Handler;
use StoreDash\Services\Optin\Optin_Test_Json_Response;

/**
 * @covers StoreDash\Services\Optin\Opt_In_Handler
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class Opt_In_Signup_Array_EmailTest extends TestCase {

	protected function setUp(): void {
		require_once __DIR__ . '/fixtures/optin-ajax-stubs.php';
		require_once __DIR__ . '/optin-stubs.php';

		foreach ( array( 'HOUR_IN_SECONDS' => 3600 ) as $name => $seconds ) {
			if ( ! defined( $name ) ) {
				define( $name, $seconds );
			}
		}

		$GLOBALS['__optin_transients'] = array();
		$GLOBALS['__optin_posts']      = array();
		$_POST                         = array();
	}

	protected function tearDown(): void {
		$_POST = array();
	}

	private function submit( $email ): Optin_Test_Json_Response {
		$_POST = array(
			'action' => 'storedash_optin_submit',
			'nonce'  => 'nonce-storedash_optin_submit',
			'email'  => $email,
		);

		try {
			( new ReflectionClass( Opt_In_Handler::class ) )->newInstanceWithoutConstructor()->handle_signup_submit();
		} catch ( Optin_Test_Json_Response $response ) {
			return $response;
		}

		$this->fail( 'The handler returned without answering the request.' );
	}

	public function array_emails(): array {
		return array(
			'one item' => array( array( 'shopper@example.com' ) ),
			'empty'    => array( array() ),
			'nested'   => array( array( 'a' => array( 'b' ) ) ),
		);
	}

	/**
	 * @dataProvider array_emails
	 */
	public function test_an_array_email_gets_the_same_answer_as_a_bad_email( $value ): void {
		$bad      = $this->submit( 'not-an-email' );
		$response = $this->submit( $value );

		$this->assertFalse( $response->ok );
		$this->assertSame( 400, $response->status );
		$this->assertSame( $bad->status, $response->status );
		$this->assertSame( $bad->data, $response->data );
	}

	public function test_a_text_email_is_still_accepted(): void {
		$response = $this->submit( 'shopper@example.com' );

		$this->assertTrue( $response->ok, 'got: ' . json_encode( $response->data ) );
	}

	public function test_a_wrong_nonce_is_still_refused_first(): void {
		$_POST = array(
			'nonce' => 'wrong',
			'email' => array( 'x' ),
		);

		try {
			( new ReflectionClass( Opt_In_Handler::class ) )->newInstanceWithoutConstructor()->handle_signup_submit();
			$this->fail( 'no answer' );
		} catch ( Optin_Test_Json_Response $response ) {
			$this->assertSame( 403, $response->status );
		}
	}
}
