<?php
/**
 * Over-long names and email addresses on the enquiry form.
 *
 * The enquiry table stores `customer_name` and `customer_email` as
 * VARCHAR(100). WordPress refuses an insert whose value is longer than its
 * column (`wpdb::process_fields()` returns false before any SQL runs), so an
 * unchecked over-long value used to end in "Failed to save your enquiry" on
 * every retry and the question never reached the merchant.
 *
 *  - A name is a display label: it is cut to the column length and the
 *    question goes through.
 *  - An email address cannot be cut (it would become a different address),
 *    so the shopper is told to use a shorter one.
 *
 * Lengths are counted in CHARACTERS, the way the column counts them: a
 * 100-letter Icelandic name is 200 bytes and must still fit untouched.
 *
 * @package StoreDash\Tests\Enquiry
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Services\Enquiry\Enquiry_Handler;
use StoreDash\Services\Enquiry\Enquiry_Test_Json_Response;

require_once __DIR__ . '/enquiry-stubs.php';

class Enquiry_Handler_Field_LengthTest extends TestCase {

	const PRODUCT_ID = 55;

	const SUCCESS_MESSAGE = 'Thank you! Your enquiry has been submitted. We\'ll get back to you soon.';

	protected function setUp(): void {
		Enquiry_Test_Env::reset();

		$GLOBALS['__test_products'][ self::PRODUCT_ID ] = new Enquiry_Test_Product( self::PRODUCT_ID );
	}

	protected function tearDown(): void {
		Enquiry_Test_Env::restore();
	}

	private function submit( array $overrides = array() ): Enquiry_Test_Json_Response {
		Enquiry_Test_Env::post(
			array_merge(
				array(
					'action'         => 'storedash_enquiry_submit',
					'nonce'          => 'nonce-storedash_enquiry_submit',
					'product_id'     => (string) self::PRODUCT_ID,
					'customer_name'  => 'Jón Jónsson',
					'customer_email' => 'shopper@example.com',
					'message'        => 'Is this in stock?',
				),
				$overrides
			)
		);

		try {
			( new Enquiry_Handler() )->handle_submit();
		} catch ( Enquiry_Test_Json_Response $response ) {
			return $response;
		}

		$this->fail( 'The handler returned without answering the request.' );
	}

	/**
	 * An address of exactly `$length` characters.
	 */
	private function email_of_length( int $length ): string {
		$domain = '@example.com';

		return str_repeat( 'a', $length - strlen( $domain ) ) . $domain;
	}

	private function saved_row(): array {
		$this->assertCount( 1, $GLOBALS['wpdb']->inserts, 'exactly one enquiry row is saved' );
		$this->assertSame( 'wp_storedash_product_enquiries', $GLOBALS['wpdb']->inserts[0]['table'] );

		return $GLOBALS['wpdb']->inserts[0]['data'];
	}

	private function sent_enquiry(): array {
		$this->assertCount( 1, $GLOBALS['__enquiry']['remote_posts'], 'exactly one enquiry is sent to Storedash' );

		$payload = json_decode( $GLOBALS['__enquiry']['remote_posts'][0]['args']['body'], true );

		$this->assertSame( 'enquiry.created', $payload['event'] );

		return $payload['data'];
	}

	private function assertAccepted( Enquiry_Test_Json_Response $response ): void {
		$this->assertTrue( $response->ok, 'expected the enquiry to be accepted, got: ' . wp_json_encode( $response->data ) );
		$this->assertSame( array( 'message' => self::SUCCESS_MESSAGE ), $response->data );
	}

	// ---------------------------------------------------------------- schema.

	public function test_the_handler_limits_are_the_enquiry_table_column_lengths(): void {
		$columns = Enquiry_Test_Env::enquiry_table_varchar_lengths();

		$this->assertSame( 100, $columns['customer_name'] );
		$this->assertSame( 100, $columns['customer_email'] );
		$this->assertSame( $columns['customer_name'], Enquiry_Handler::MAX_NAME_LENGTH );
		$this->assertSame( $columns['customer_email'], Enquiry_Handler::MAX_EMAIL_LENGTH );
	}

	// ------------------------------------------------------------------ name.

	public function test_a_name_of_exactly_100_multibyte_characters_is_kept_whole(): void {
		// 100 characters, 200 bytes: must be measured the way the column
		// measures it, or a long Icelandic name would be cut for no reason.
		$name = str_repeat( 'Þð', 50 );
		$this->assertSame( 100, mb_strlen( $name, 'UTF-8' ) );
		$this->assertSame( 200, strlen( $name ) );

		$this->assertAccepted( $this->submit( array( 'customer_name' => $name ) ) );

		$this->assertSame( $name, $this->saved_row()['customer_name'] );
		$this->assertSame( $name, $this->sent_enquiry()['customer_name'] );
	}

	public function test_a_name_one_character_too_long_no_longer_loses_the_question(): void {
		$name = str_repeat( 'Þð', 50 ) . 'æ';
		$this->assertSame( 101, mb_strlen( $name, 'UTF-8' ) );

		$this->assertAccepted( $this->submit( array( 'customer_name' => $name ) ) );

		$expected = str_repeat( 'Þð', 50 );

		$this->assertSame( $expected, $this->saved_row()['customer_name'] );
		$this->assertSame( $expected, $this->sent_enquiry()['customer_name'] );
		$this->assertSame( 'Is this in stock?', $this->sent_enquiry()['message'] );
	}

	public function test_a_very_long_plain_name_is_cut_to_100_characters(): void {
		$name = str_repeat( 'Anna ', 80 ); // 400 characters before trimming.

		$this->assertAccepted( $this->submit( array( 'customer_name' => $name ) ) );

		$saved = $this->saved_row()['customer_name'];

		$this->assertSame( 100, mb_strlen( $saved, 'UTF-8' ) );
		$this->assertSame( substr( trim( $name ), 0, 100 ), $saved );
		$this->assertSame( $saved, $this->sent_enquiry()['customer_name'] );
	}

	public function test_cutting_a_name_never_splits_a_multibyte_character(): void {
		// The 100th character is a 4-byte emoji; a byte-based cut would leave
		// half of it behind and the insert would fail again.
		$name = str_repeat( 'a', 99 ) . '🙂' . 'tail';

		$this->assertAccepted( $this->submit( array( 'customer_name' => $name ) ) );

		$saved = $this->saved_row()['customer_name'];

		$this->assertSame( str_repeat( 'a', 99 ) . '🙂', $saved );
		$this->assertTrue( mb_check_encoding( $saved, 'UTF-8' ) );
	}

	public function test_an_ordinary_name_is_saved_and_sent_unchanged(): void {
		$this->assertAccepted( $this->submit( array( 'customer_name' => 'Guðrún Ósk Þórðardóttir' ) ) );

		$this->assertSame( 'Guðrún Ósk Þórðardóttir', $this->saved_row()['customer_name'] );
		$this->assertSame( 'Guðrún Ósk Þórðardóttir', $this->sent_enquiry()['customer_name'] );
	}

	public function test_a_missing_name_is_still_accepted(): void {
		Enquiry_Test_Env::post(
			array(
				'nonce'          => 'nonce-storedash_enquiry_submit',
				'product_id'     => (string) self::PRODUCT_ID,
				'customer_email' => 'shopper@example.com',
				'message'        => 'Is this in stock?',
			)
		);

		try {
			( new Enquiry_Handler() )->handle_submit();
			$this->fail( 'The handler returned without answering the request.' );
		} catch ( Enquiry_Test_Json_Response $response ) {
			$this->assertAccepted( $response );
		}

		$this->assertSame( '', $this->saved_row()['customer_name'] );
		$this->assertSame( '', $this->sent_enquiry()['customer_name'] );
	}

	// ----------------------------------------------------------------- email.

	public function test_an_email_of_exactly_100_characters_is_accepted_unchanged(): void {
		$email = $this->email_of_length( 100 );

		$this->assertAccepted( $this->submit( array( 'customer_email' => $email ) ) );

		$this->assertSame( $email, $this->saved_row()['customer_email'] );
		$this->assertSame( $email, $this->sent_enquiry()['customer_email'] );
	}

	public function test_an_email_one_character_too_long_is_refused_with_a_clear_400(): void {
		$response = $this->submit( array( 'customer_email' => $this->email_of_length( 101 ) ) );

		$this->assertFalse( $response->ok );
		$this->assertSame( 400, $response->status );
		$this->assertSame( array( 'message' => 'Please use a shorter email address.' ), $response->data );

		// Never cut and accepted: a shortened address is a different address.
		$this->assertSame( array(), $GLOBALS['wpdb']->inserts );
		$this->assertSame( array(), $GLOBALS['__enquiry']['remote_posts'] );
		$this->assertSame( array(), \StoreDash_Helpers::$logs, 'a validation refusal is not a server error' );
	}

	public function test_a_very_long_email_is_refused_the_same_way(): void {
		$response = $this->submit( array( 'customer_email' => $this->email_of_length( 254 ) ) );

		$this->assertSame( 400, $response->status );
		$this->assertSame( array( 'message' => 'Please use a shorter email address.' ), $response->data );
		$this->assertSame( array(), $GLOBALS['wpdb']->inserts );
	}

	public function test_a_too_long_email_wins_over_a_too_long_name(): void {
		$response = $this->submit(
			array(
				'customer_name'  => str_repeat( 'a', 300 ),
				'customer_email' => $this->email_of_length( 150 ),
			)
		);

		$this->assertSame( 400, $response->status );
		$this->assertSame( array( 'message' => 'Please use a shorter email address.' ), $response->data );
		$this->assertSame( array(), $GLOBALS['wpdb']->inserts );
	}

	public function test_a_long_value_that_is_not_an_email_still_gets_the_invalid_email_message(): void {
		$response = $this->submit( array( 'customer_email' => str_repeat( 'a', 150 ) ) );

		$this->assertSame( 400, $response->status );
		$this->assertSame( array( 'message' => 'Please enter a valid email address.' ), $response->data );
	}

	// ------------------------------------------------- unrelated save errors.

	public function test_a_database_failure_is_still_a_500_and_nothing_is_sent(): void {
		$GLOBALS['wpdb']->fail_insert_with = 'Table is read only';

		$response = $this->submit();

		$this->assertFalse( $response->ok );
		$this->assertSame( 500, $response->status );
		$this->assertSame( array( 'message' => 'Failed to save your enquiry. Please try again.' ), $response->data );
		$this->assertSame( array(), $GLOBALS['__enquiry']['remote_posts'] );
		$this->assertSame( 'Enquiry: Database insert failed - Table is read only', \StoreDash_Helpers::$logs[0]['message'] );
	}
}
