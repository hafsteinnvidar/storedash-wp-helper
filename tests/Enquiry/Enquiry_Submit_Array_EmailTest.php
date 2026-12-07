<?php
/**
 * A crafted enquiry submit whose email field is an array (`customer_email[]=x`).
 *
 * WordPress's sanitize_email() only takes text. Handed an array it is a PHP
 * error (a fatal TypeError on PHP 8), so the shopper-facing form answered with
 * a server error instead of its normal "enter a valid email" message. The
 * handler now reads the field only when it is text; an array counts as "no
 * email given". Text values behave exactly as before.
 *
 * @package StoreDash\Tests\Enquiry
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Services\Enquiry\Enquiry_Handler;
use StoreDash\Services\Enquiry\Enquiry_Test_Json_Response;

require_once __DIR__ . '/enquiry-stubs.php';

class Enquiry_Submit_Array_EmailTest extends TestCase {

	const PRODUCT_ID = 55;

	protected function setUp(): void {
		Enquiry_Test_Env::reset();

		$GLOBALS['__test_products'][ self::PRODUCT_ID ] = new Enquiry_Test_Product( self::PRODUCT_ID );
	}

	protected function tearDown(): void {
		Enquiry_Test_Env::restore();
	}

	private function submit( $customer_email ): Enquiry_Test_Json_Response {
		Enquiry_Test_Env::post(
			array(
				'action'         => 'storedash_enquiry_submit',
				'nonce'          => 'nonce-storedash_enquiry_submit',
				'product_id'     => (string) self::PRODUCT_ID,
				'customer_name'  => 'Test Shopper',
				'customer_email' => $customer_email,
				'message'        => 'Is this in stock?',
			)
		);

		try {
			( new Enquiry_Handler() )->handle_submit();
		} catch ( Enquiry_Test_Json_Response $response ) {
			return $response;
		}

		$this->fail( 'The handler returned without answering the request.' );
	}

	public function array_emails(): array {
		return array(
			'one item'   => array( array( 'shopper@example.com' ) ),
			'empty'      => array( array() ),
			'nested'     => array( array( 'a' => array( 'b' ) ) ),
		);
	}

	/**
	 * @dataProvider array_emails
	 */
	public function test_an_array_email_gets_the_same_answer_as_no_email( $value ): void {
		$missing = $this->submit( '' );

		Enquiry_Test_Env::reset();
		$GLOBALS['__test_products'][ self::PRODUCT_ID ] = new Enquiry_Test_Product( self::PRODUCT_ID );

		$response = $this->submit( $value );

		$this->assertFalse( $response->ok );
		$this->assertNotSame( 500, $response->status, 'an array email must not end in a server error' );
		$this->assertSame( $missing->status, $response->status );
		$this->assertSame( $missing->data, $response->data );
		$this->assertSame( array(), $GLOBALS['wpdb']->inserts, 'nothing is saved' );
		$this->assertSame( array(), $GLOBALS['__enquiry']['remote_posts'], 'nothing is sent' );
	}

	public function test_a_text_email_is_still_accepted(): void {
		$response = $this->submit( 'shopper@example.com' );

		$this->assertTrue( $response->ok );
		$this->assertCount( 1, $GLOBALS['wpdb']->inserts );
		$this->assertSame( 'shopper@example.com', $GLOBALS['wpdb']->inserts[0]['data']['customer_email'] );
	}
}
