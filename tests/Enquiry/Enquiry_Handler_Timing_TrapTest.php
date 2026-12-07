<?php
/**
 * The enquiry form's anti-bot timing check, branch by branch.
 *
 * Every rendered form carries a server-stamped render time (`_ts`) and an HMAC
 * over it (`_tsh`). On submit the handler decides:
 *
 *   no `_ts`                          → check skipped (form predates the stamp)
 *   `_ts` without `_tsh`              → check skipped (stale cached JS)
 *   `_ts` + wrong `_tsh`              → 400, rejected
 *   signed, older than MAX_FORM_AGE   → check skipped (page-cached HTML)
 *   signed, younger than MIN_FORM_AGE → 429 with `retry`, never "success"
 *   signed, anything else             → accepted (including a future stamp)
 *
 * This logic has shipped two bugs: a re-stamp that silently dropped a real
 * signup, and unsigned legacy stamps that broke every submission. The clock
 * is pinned, so each boundary second is exact.
 *
 * @package StoreDash\Tests\Enquiry
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Services\Enquiry\Enquiry_Handler;
use StoreDash\Services\Enquiry\Enquiry_Test_Json_Response;

require_once __DIR__ . '/enquiry-stubs.php';

class Enquiry_Handler_Timing_TrapTest extends TestCase {

	const PRODUCT_ID  = 55;
	const RENDERED_AT = 1800000000;

	const SUCCESS_MESSAGE = 'Thank you! Your enquiry has been submitted. We\'ll get back to you soon.';

	protected function setUp(): void {
		Enquiry_Test_Env::reset();

		$GLOBALS['__test_products'][ self::PRODUCT_ID ] = new Enquiry_Test_Product( self::PRODUCT_ID );
	}

	protected function tearDown(): void {
		Enquiry_Test_Env::restore();
	}

	/**
	 * Post the form and return what the handler answered.
	 *
	 * @param array $overrides Fields to add to / replace in a valid submission.
	 */
	private function submit( array $overrides = array() ): Enquiry_Test_Json_Response {
		Enquiry_Test_Env::post(
			array_merge(
				array(
					'action'         => 'storedash_enquiry_submit',
					'nonce'          => 'nonce-storedash_enquiry_submit',
					'product_id'     => (string) self::PRODUCT_ID,
					'variation_id'   => '0',
					'customer_name'  => 'Jón Jónsson',
					'customer_email' => 'shopper@example.com',
					'customer_phone' => '',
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
	 * The stamp a form rendered at RENDERED_AT carries, submitted `$age`
	 * seconds later.
	 *
	 * @param int $age Seconds between render and submit (negative = the
	 *                 stamp is in the future).
	 * @return array{_ts:string,_tsh:string}
	 */
	private function stamp_submitted_after( int $age ): array {
		$GLOBALS['__enquiry']['now'] = self::RENDERED_AT;
		$stamp                       = Enquiry_Handler::form_stamp();
		$GLOBALS['__enquiry']['now'] = self::RENDERED_AT + $age;

		return array(
			'_ts'  => (string) $stamp['ts'],
			'_tsh' => $stamp['hash'],
		);
	}

	private function assertAccepted( Enquiry_Test_Json_Response $response ): void {
		$this->assertTrue( $response->ok, 'expected the enquiry to be accepted, got: ' . wp_json_encode( $response->data ) );
		$this->assertSame( array( 'message' => self::SUCCESS_MESSAGE ), $response->data );
		$this->assertCount( 1, $GLOBALS['wpdb']->inserts, 'the enquiry is saved' );
		$this->assertCount( 1, $GLOBALS['__enquiry']['remote_posts'], 'the enquiry is sent to Storedash' );
	}

	private function assertNothingSaved(): void {
		$this->assertSame( array(), $GLOBALS['wpdb']->inserts, 'nothing is saved' );
		$this->assertSame( array(), $GLOBALS['__enquiry']['remote_posts'], 'nothing is sent' );
	}

	// ---------------------------------------------------------------- stamp.

	public function test_the_thresholds_are_three_seconds_and_one_day(): void {
		$this->assertSame( 3, Enquiry_Handler::MIN_FORM_AGE );
		$this->assertSame( 86400, Enquiry_Handler::MAX_FORM_AGE );
	}

	public function test_a_form_stamp_is_the_render_time_plus_an_hmac_over_it(): void {
		$GLOBALS['__enquiry']['now'] = self::RENDERED_AT;

		$this->assertSame(
			array(
				'ts'   => self::RENDERED_AT,
				'hash' => hash_hmac( 'md5', self::RENDERED_AT . '|storedash_enquiry_stamp', 'enquiry-test-salt|nonce' ),
			),
			Enquiry_Handler::form_stamp()
		);
	}

	// -------------------------------------------------- branch: no stamp.

	public function test_a_form_with_no_stamp_fields_is_accepted(): void {
		$this->assertAccepted( $this->submit() );
	}

	/**
	 * @dataProvider absent_timestamps
	 */
	public function test_a_blank_or_zero_timestamp_counts_as_no_stamp( string $ts, string $tsh ): void {
		$this->assertAccepted(
			$this->submit(
				array(
					'_ts'  => $ts,
					'_tsh' => $tsh,
				)
			)
		);
	}

	public function absent_timestamps(): array {
		return array(
			// What the widget script posts when the form has no stamp inputs.
			'both empty'             => array( '', '' ),
			'zero, no hash'          => array( '0', '' ),
			// With no usable timestamp the hash is never looked at.
			'zero + a hash'          => array( '0', 'not-a-real-hash' ),
			'not a number + a hash'  => array( 'abc', 'not-a-real-hash' ),
			'empty ts + stray hash'  => array( '', 'not-a-real-hash' ),
		);
	}

	// ---------------------------------------- branch: legacy unsigned stamp.

	/**
	 * @dataProvider unsigned_stamp_ages
	 */
	public function test_a_timestamp_without_a_signature_skips_the_check( int $age ): void {
		$stamp = $this->stamp_submitted_after( $age );
		unset( $stamp['_tsh'] );

		$this->assertAccepted( $this->submit( $stamp ) );
	}

	public function unsigned_stamp_ages(): array {
		return array(
			// Even one the timing trap would otherwise reject.
			'same second' => array( 0 ),
			'1s'          => array( 1 ),
			'1 minute'    => array( 60 ),
			'2 days'      => array( 172800 ),
		);
	}

	public function test_an_empty_or_whitespace_signature_is_the_same_as_none(): void {
		$stamp = $this->stamp_submitted_after( 0 );

		$this->assertAccepted( $this->submit( array_merge( $stamp, array( '_tsh' => '' ) ) ) );

		Enquiry_Test_Env::reset();
		$GLOBALS['__test_products'][ self::PRODUCT_ID ] = new Enquiry_Test_Product( self::PRODUCT_ID );
		$stamp = $this->stamp_submitted_after( 0 );

		$this->assertAccepted( $this->submit( array_merge( $stamp, array( '_tsh' => '   ' ) ) ) );
	}

	// -------------------------------------------- branch: wrong signature.

	public function test_a_wrong_signature_is_rejected_with_a_400(): void {
		$stamp         = $this->stamp_submitted_after( 60 );
		$stamp['_tsh'] = 'not-a-real-hash';

		$response = $this->submit( $stamp );

		$this->assertFalse( $response->ok );
		$this->assertSame( 400, $response->status );
		$this->assertSame(
			array( 'message' => 'Something went wrong. Please refresh the page and try again.' ),
			$response->data
		);
		$this->assertNothingSaved();
	}

	public function test_a_back_dated_timestamp_with_a_real_signature_is_rejected(): void {
		// A bot fetches the page, keeps the genuine hash and rewinds `_ts`
		// by an hour to look like a slow human.
		$stamp        = $this->stamp_submitted_after( 0 );
		$stamp['_ts'] = (string) ( self::RENDERED_AT - 3600 );

		$response = $this->submit( $stamp );

		$this->assertFalse( $response->ok );
		$this->assertSame( 400, $response->status );
		$this->assertNothingSaved();
	}

	public function test_a_wrong_signature_is_rejected_even_on_a_stamp_older_than_a_day(): void {
		// The signature is checked BEFORE the age: "too old to judge" is only
		// ever granted to a stamp this site really issued.
		$stamp         = $this->stamp_submitted_after( 200000 );
		$stamp['_tsh'] = 'not-a-real-hash';

		$response = $this->submit( $stamp );

		$this->assertSame( 400, $response->status );
		$this->assertNothingSaved();
	}

	// ------------------------------------------ branches: signed stamp age.

	/**
	 * @dataProvider too_fast_ages
	 */
	public function test_a_signed_stamp_younger_than_three_seconds_gets_a_retryable_429( int $age ): void {
		$response = $this->submit( $this->stamp_submitted_after( $age ) );

		$this->assertFalse( $response->ok, 'the timing trap must never answer success' );
		$this->assertSame( 429, $response->status );
		$this->assertSame(
			array(
				'message' => 'Please try again.',
				'retry'   => true,
			),
			$response->data
		);
		$this->assertNothingSaved();
	}

	public function too_fast_ages(): array {
		return array(
			'same second' => array( 0 ),
			'1s'          => array( 1 ),
			'2s'          => array( 2 ),
		);
	}

	/**
	 * @dataProvider accepted_ages
	 */
	public function test_a_signed_stamp_of_any_other_age_is_accepted( int $age ): void {
		$this->assertAccepted( $this->submit( $this->stamp_submitted_after( $age ) ) );
	}

	public function accepted_ages(): array {
		return array(
			// Lower boundary: exactly MIN_FORM_AGE is old enough.
			'3s (exactly the minimum)'       => array( 3 ),
			'4s'                             => array( 4 ),
			'1 minute'                       => array( 60 ),
			'1 second under a day'           => array( 86399 ),
			// Upper boundary: exactly MAX_FORM_AGE is still timed (and passes).
			'1 day (exactly the maximum)'    => array( 86400 ),
			// Past it the check is skipped: page-cached HTML.
			'1 day + 1s (check skipped)'     => array( 86401 ),
			'30 days (check skipped)'        => array( 2592000 ),
			// A stamp from the future (clock moved back between render and
			// submit) is not "too fast": the trap only fires for 0..2.
			'1s in the future'               => array( -1 ),
			'1 hour in the future'           => array( -3600 ),
		);
	}

	public function test_a_shopper_rejected_as_too_fast_gets_through_by_submitting_again(): void {
		$too_soon = $this->submit( $this->stamp_submitted_after( 2 ) );

		$this->assertSame( 429, $too_soon->status );
		$this->assertTrue( $too_soon->data['retry'] );
		$this->assertNothingSaved();

		// Same form, same stamp, one second later.
		$this->assertAccepted( $this->submit( $this->stamp_submitted_after( 3 ) ) );
	}

	// ------------------------------------------------------------- ordering.

	public function test_a_timing_rejection_does_not_use_up_the_shoppers_rate_limit(): void {
		$this->submit( $this->stamp_submitted_after( 0 ) );

		$this->assertSame( array(), $GLOBALS['__enquiry']['transients'], 'the rate-limit counters are untouched' );

		$stamp         = $this->stamp_submitted_after( 60 );
		$stamp['_tsh'] = 'not-a-real-hash';
		$this->submit( $stamp );

		$this->assertSame( array(), $GLOBALS['__enquiry']['transients'] );
	}

	public function test_an_accepted_submission_counts_once_against_both_rate_limits(): void {
		$this->assertAccepted( $this->submit( $this->stamp_submitted_after( 3 ) ) );

		$ip_hash = md5( '127.0.0.1' );

		$this->assertSame(
			array(
				'storedash_eq_burst_' . $ip_hash => 1,
				'enquiry_rate_' . $ip_hash       => 1,
			),
			$GLOBALS['__enquiry']['transients']
		);
	}

	public function test_a_failed_nonce_is_answered_before_the_stamp_is_looked_at(): void {
		$response = $this->submit( array_merge( $this->stamp_submitted_after( 60 ), array( 'nonce' => 'stale' ) ) );

		$this->assertFalse( $response->ok );
		$this->assertSame( 403, $response->status );
		$this->assertSame(
			array( 'message' => 'Security verification failed. Please refresh the page and try again.' ),
			$response->data
		);
		$this->assertNothingSaved();
	}

	public function test_a_store_without_the_enquiries_plan_is_answered_before_the_stamp_is_looked_at(): void {
		Enquiry_Test_Env::set_config( array( 'entitled' => false ) );

		$response = $this->submit( $this->stamp_submitted_after( 0 ) );

		$this->assertFalse( $response->ok );
		$this->assertSame( 403, $response->status );
		$this->assertSame( array( 'message' => 'Product enquiries are not available right now.' ), $response->data );
		$this->assertNothingSaved();
	}

	/**
	 * @dataProvider stamps_the_honeypot_outranks
	 */
	public function test_a_filled_honeypot_answers_success_and_saves_nothing_whatever_the_stamp( int $age, bool $break_signature ): void {
		$stamp = $this->stamp_submitted_after( $age );
		if ( $break_signature ) {
			$stamp['_tsh'] = 'not-a-real-hash';
		}

		$response = $this->submit( array_merge( $stamp, array( 'website' => 'https://spam.example' ) ) );

		$this->assertTrue( $response->ok );
		$this->assertSame( array( 'message' => self::SUCCESS_MESSAGE ), $response->data );
		$this->assertNothingSaved();
		$this->assertSame( array(), $GLOBALS['__enquiry']['transients'] );
	}

	public function stamps_the_honeypot_outranks(): array {
		return array(
			'too fast'        => array( 0, false ),
			'wrong signature' => array( 60, true ),
			'valid'           => array( 60, false ),
		);
	}
}
