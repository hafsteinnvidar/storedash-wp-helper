<?php
/**
 * Unit tests for what Waitlist_Handler::create_entry() does with input that
 * is out of range. It is the only validator behind both ingresses: the arg
 * schema on `POST storedash/v1/waitlist/entries` (minimum, maxLength,
 * pattern, enum) is descriptive and not enforced by WordPress.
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
class Waitlist_Entry_Input_LimitsTest extends TestCase {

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

	private function create( array $overrides = array() ) {
		return Waitlist_Handler::create_entry(
			array_merge(
				array(
					'product_id'     => 10,
					'customer_email' => 'shopper@example.com',
					'customer_name'  => 'Shopper',
				),
				$overrides
			)
		);
	}

	private function assert_rejected( $result, string $code, int $status ): void {
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame( $status, $result->get_error_data()['status'] );
		$this->assertEmpty( $this->db->inserts );
	}

	/**
	 * @dataProvider missing_product_ids
	 */
	public function test_missing_product_id_is_a_400( $product_id ): void {
		$this->assert_rejected( $this->create( array( 'product_id' => $product_id ) ), 'storedash_waitlist_invalid_product', 400 );
	}

	public function missing_product_ids(): array {
		return array(
			'zero'        => array( 0 ),
			'empty'       => array( '' ),
			'not numeric' => array( 'abc' ),
		);
	}

	public function test_unknown_product_is_a_404(): void {
		$this->assert_rejected( $this->create( array( 'product_id' => 999 ) ), 'storedash_waitlist_product_not_found', 404 );
	}

	public function test_email_longer_than_the_column_is_a_400(): void {
		$email = str_repeat( 'a', 60 ) . '@' . str_repeat( 'b', 36 ) . '.com';
		$this->assertSame( 101, strlen( $email ) );

		$this->assert_rejected( $this->create( array( 'customer_email' => $email ) ), 'storedash_waitlist_invalid_email', 400 );
	}

	public function test_email_of_exactly_100_characters_is_accepted(): void {
		$email = str_repeat( 'a', 60 ) . '@' . str_repeat( 'b', 35 ) . '.com';
		$this->assertSame( 100, strlen( $email ) );

		$this->assertIsArray( $this->create( array( 'customer_email' => $email ) ) );
		$this->assertSame( $email, $this->db->inserts[0]['customer_email'] );
	}

	/** Not rejected: an over-long name is cut to the column width (100). */
	public function test_long_name_is_cut_to_100_characters(): void {
		$this->assertIsArray( $this->create( array( 'customer_name' => str_repeat( 'é', 150 ) ) ) );

		$this->assertSame( str_repeat( 'é', 100 ), $this->db->inserts[0]['customer_name'] );
	}

	/** Not rejected on the e-mail channel: an over-long phone is cut to the column width (20). */
	public function test_long_phone_on_the_email_channel_is_cut_to_20_characters(): void {
		$this->assertIsArray( $this->create( array( 'customer_phone' => '+354 555 1234 5678 9012 3456' ) ) );

		$this->assertSame( '+354 555 1234 5678 9', $this->db->inserts[0]['customer_phone'] );
	}

	/**
	 * @dataProvider languages
	 */
	public function test_language_must_be_two_letters_or_the_site_locale_is_used( $sent, string $stored ): void {
		$this->assertIsArray( $this->create( array( 'language' => $sent ) ) );

		$this->assertSame( $stored, $this->db->inserts[0]['language'] );
	}

	public function languages(): array {
		return array(
			'two letters' => array( 'en', 'en' ),
			'upper case'  => array( 'EN', 'en' ),
			'empty'       => array( '', 'is' ),
			'locale form' => array( 'en_US', 'is' ),
			'junk'        => array( '12', 'is' ),
		);
	}

	/** `source` has no allow-list in the handler: any key-safe label is stored. */
	public function test_source_is_stored_as_sent_after_key_sanitising(): void {
		$this->assertIsArray( $this->create( array( 'source' => 'storefront' ) ) );
		$this->assertSame( 'storefront', $this->db->inserts[0]['source'] );

		$this->db->pending_row = null;
		$this->assertIsArray(
			$this->create(
				array(
					'customer_email' => 'other@example.com',
					'source'         => 'My Custom-Front!',
				)
			)
		);
		$this->assertSame( 'mycustom-front', $this->db->inserts[1]['source'] );
	}

	public function test_source_defaults_to_the_widget_label(): void {
		$this->assertIsArray( $this->create() );

		$this->assertSame( 'waitlist_widget', $this->db->inserts[0]['source'] );
	}
}
