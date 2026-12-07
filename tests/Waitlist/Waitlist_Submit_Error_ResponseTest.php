<?php
/**
 * Unit tests for the waitlist AJAX submit handler's failure path: whatever
 * goes wrong inside it, the shopper's browser gets the JSON error the widget
 * script can show — never an uncaught PHP error (an HTML 500).
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Services\Waitlist\Waitlist_Config;
use StoreDash\Services\Waitlist\Waitlist_Handler;

require_once __DIR__ . '/waitlist-ajax-stubs.php';
require_once __DIR__ . '/../../inc/services/waitlist/class-waitlist-config.php';
require_once __DIR__ . '/../../inc/services/waitlist/class-waitlist-handler.php';

if ( ! class_exists( 'Waitlist_Throwing_Product' ) ) {
	/**
	 * Product double whose stock check blows up, to stand in for any
	 * failure deep inside the signup.
	 */
	class Waitlist_Throwing_Product extends Waitlist_Test_Product {
		/** @var \Throwable|null */
		public $throw = null;

		public function is_in_stock() {
			if ( $this->throw ) {
				throw $this->throw;
			}
			return false;
		}
	}
}

/**
 * @covers \StoreDash\Services\Waitlist\Waitlist_Handler
 */
class Waitlist_Submit_Error_ResponseTest extends TestCase {

	/** @var Waitlist_Test_WPDB */
	private $db;

	/** @var mixed */
	private $previous_wpdb;

	/** @var Waitlist_Handler */
	private $handler;

	protected function setUp(): void {
		Optin_Test_WP::reset();
		Waitlist_Ajax_Test_Env::reset();
		StoreDash_Helpers::$logs                            = array();
		$GLOBALS['__seo_options']['woodash_store_id']       = 77;
		$GLOBALS['__seo_options']['woodash_webhook_secret'] = 'secret';
		$GLOBALS['__test_products'][10]                    = new Waitlist_Throwing_Product( 10 );
		Waitlist_Config::flush_cache();

		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
		$this->db            = new Waitlist_Test_WPDB();
		$GLOBALS['wpdb']     = $this->db;

		// Constructor registers hooks via the recorded add_action stub; harmless.
		$this->handler = new Waitlist_Handler();
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->previous_wpdb;
		$_POST           = array();
		unset( $GLOBALS['__test_products'][10] );
		Waitlist_Config::flush_cache();
	}

	private function submit( array $overrides = array() ): array {
		$_POST = array_merge(
			array(
				'nonce'          => Waitlist_Ajax_Test_Env::nonce(),
				'product_id'     => '10',
				'variation_id'   => '0',
				'customer_email' => 'shopper@example.com',
				'customer_name'  => 'Shopper',
			),
			$overrides
		);

		$this->handler->handle_submit();

		$this->assertCount( 1, Waitlist_Ajax_Test_Env::answers(), 'exactly one JSON answer expected' );
		return Waitlist_Ajax_Test_Env::answers()[0];
	}

	public function test_valid_submit_answers_success_and_stores_the_entry(): void {
		$answer = $this->submit();

		$this->assertTrue( $answer['success'] );
		$this->assertCount( 1, $this->db->inserts );
		$this->assertSame( 'shopper@example.com', $this->db->inserts[0]['customer_email'] );
		$this->assertSame( 'waitlist_widget', $this->db->inserts[0]['source'] );
		$this->assertSame( array(), StoreDash_Helpers::$logs );
	}

	/**
	 * A crafted request sends `customer_email[]=…`. WordPress's
	 * sanitize_email() cannot take an array (TypeError on PHP 8).
	 */
	public function test_array_email_field_is_answered_as_a_missing_email(): void {
		$answer = $this->submit( array( 'customer_email' => array( 'shopper@example.com' ) ) );

		$this->assertFalse( $answer['success'] );
		$this->assertSame( 400, $answer['status'] );
		$this->assertSame( 'email_required', $answer['data']['code'] );
		$this->assertEmpty( $this->db->inserts );
	}

	/** A PHP \Error (TypeError and friends) is not an \Exception. */
	public function test_php_error_inside_the_handler_answers_the_json_error_and_is_logged(): void {
		$GLOBALS['__test_products'][10]->throw = new \TypeError( 'boom' );

		$answer = $this->submit();

		$this->assertSame(
			array(
				'success' => false,
				'data'    => array( 'message' => 'An error occurred. Please try again.' ),
				'status'  => 500,
			),
			$answer
		);
		$this->assertEmpty( $this->db->inserts );
		$this->assertCount( 1, StoreDash_Helpers::$logs, 'the failure must be logged, never swallowed' );
		$this->assertSame( 'Waitlist: Error processing submission - boom', StoreDash_Helpers::$logs[0]['message'] );
	}

	/** Unchanged: an ordinary exception gets the same answer and log line. */
	public function test_exception_inside_the_handler_answers_the_json_error_and_is_logged(): void {
		$GLOBALS['__test_products'][10]->throw = new \RuntimeException( 'boom' );

		$answer = $this->submit();

		$this->assertSame(
			array(
				'success' => false,
				'data'    => array( 'message' => 'An error occurred. Please try again.' ),
				'status'  => 500,
			),
			$answer
		);
		$this->assertSame( 'Waitlist: Error processing submission - boom', StoreDash_Helpers::$logs[0]['message'] );
	}
}
