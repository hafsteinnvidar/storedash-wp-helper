<?php
/**
 * Balance check by code: what it answers, what it hides, and the guess limit
 * it shares with checkout. Plus the signed Wallet link request.
 *
 * @package StoreDash\Tests\GiftCard
 */

use PHPUnit\Framework\TestCase;
use StoreDash\GiftCard\Card_Ledger;
use StoreDash\GiftCard\Code;
use StoreDash\GiftCard\Controllers\Gift_Card_Lookup_Controller;
use StoreDash\GiftCard\Engine\Rate_Limiter;
use StoreDash\GiftCard\Settings;
use StoreDash\GiftCard\Wallet_Link;

require_once __DIR__ . '/gift-card-stubs.php';
require_once __DIR__ . '/Card_LedgerTest.php';
require_once __DIR__ . '/Gift_Card_LogicTest.php';
require_once __DIR__ . '/wallet-link-stubs.php';
require_once __DIR__ . '/../Credit/Credit_ControllersTest.php';
require_once __DIR__ . '/../../inc/GiftCard/Controllers/Abstract_Gift_Card_Controller.php';
require_once __DIR__ . '/../../inc/GiftCard/Controllers/Gift_Card_Lookup_Controller.php';

if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( $value ) {
		return is_string( $value ) ? stripslashes( $value ) : $value;
	}
}
/**
 * Request with a JSON body, whichever WP_REST_Request double loaded first.
 */
class Lookup_Test_Request extends WP_REST_Request {
	private $json;
	public function __construct( array $body ) {
		$this->json = json_encode( $body );
	}
	public function get_body() {
		return $this->json;
	}
	public function get_params() {
		return array();
	}
}

/**
 * Wallet link source that needs no network.
 */
class Lookup_Test_Wallet extends Wallet_Link {
	public $asked = array();
	public function get( $card, string $normalized ) {
		$this->asked[] = array( (int) $card->id, $normalized );
		return 'https://app.test/wallet';
	}
}

/**
 * @covers \StoreDash\GiftCard\Controllers\Gift_Card_Lookup_Controller
 * @covers \StoreDash\GiftCard\Wallet_Link
 */
class Gift_Card_LookupTest extends TestCase {

	private $ledger;
	private $limiter;
	private $wallet;
	private $code;
	private $card;

	protected function setUp(): void {
		$GLOBALS['__test_price_decimals']         = 0;
		$GLOBALS['__seo_options'][ Settings::OPTION ] = array( 'enabled' => true );
		$_SERVER['HTTP_X_STOREDASH_CLIENT_IP']    = '85.220.1.2';

		$this->ledger  = new Memory_Card_Ledger();
		$this->limiter = new Memory_Rate_Limiter();
		$this->wallet  = new Lookup_Test_Wallet();
		$issued        = $this->ledger->issue(
			array(
				'initial_amount'  => 5000,
				'currency'        => 'ISK',
				'recipient_email' => 'secret@example.com',
			),
			'issue:manual:lookup'
		);
		$this->card    = $issued['card'];
		$this->code    = $issued['code'];
	}

	protected function tearDown(): void {
		$GLOBALS['__test_price_decimals'] = 2;
		$GLOBALS['__seo_options']         = array();
		unset( $_SERVER['HTTP_X_STOREDASH_CLIENT_IP'] );
	}

	private function lookup( $code ) {
		$controller = new Gift_Card_Lookup_Controller( $this->ledger, $this->limiter, $this->wallet );
		return $controller->lookup( new Lookup_Test_Request( array( 'code' => $code ) ) );
	}

	public function test_answers_balance_and_wallet_link_and_nothing_personal() {
		$typed = ' ' . strtolower( Code::format( Code::normalize( $this->code ) ) ) . ' ';
		$this->assertSame(
			array(
				'balance'          => '5000.00',
				'currency'         => 'ISK',
				'last4'            => (string) $this->card->code_last4,
				'apple_wallet_url' => 'https://app.test/wallet',
			),
			$this->lookup( $typed )
		);
		$this->assertSame( array( array( (int) $this->card->id, Code::normalize( $this->code ) ) ), $this->wallet->asked );
	}

	public function test_empty_card_shows_zero_without_a_wallet_link() {
		$this->ledger->move( (int) $this->card->id, -5000, 'adjust', 'adjust:empty' );
		$result = $this->lookup( $this->code );
		$this->assertSame( '0.00', $result['balance'] );
		$this->assertNull( $result['apple_wallet_url'] );
	}

	public function test_unknown_and_disabled_cards_get_the_same_answer() {
		$unknown = $this->lookup( 'AAAA-AAAA-AAAA-AAAA' );
		$this->ledger->set_status( (int) $this->card->id, Card_Ledger::STATUS_DISABLED, '' );
		$disabled = $this->lookup( $this->code );
		$this->assertSame( 'storedash_gift_card_invalid', $unknown->get_error_code() );
		$this->assertSame( $unknown->get_error_code(), $disabled->get_error_code() );
		$this->assertSame( $unknown->get_error_message(), $disabled->get_error_message() );
	}

	public function test_guessing_stops_at_the_limit_for_that_shopper_only() {
		for ( $i = 0; $i < Rate_Limiter::MAX_IP; $i++ ) {
			$this->assertSame( 'storedash_gift_card_invalid', $this->lookup( 'AAAA-AAAA-AAAA-AAAA' )->get_error_code() );
		}
		// Also the right code: a limited shopper learns nothing.
		$this->assertSame( 'storedash_gift_card_rate_limited', $this->lookup( $this->code )->get_error_code() );

		$_SERVER['HTTP_X_STOREDASH_CLIENT_IP'] = '85.220.1.3';
		$this->assertIsArray( $this->lookup( $this->code ) );
	}

	public function test_switched_off() {
		$GLOBALS['__seo_options'][ Settings::OPTION ] = array( 'enabled' => false );
		$this->assertSame( 'storedash_gift_card_disabled', $this->lookup( $this->code )->get_error_code() );
	}

	public function test_wallet_link_request_is_signed_and_failures_give_no_link() {
		$normalized                                        = Code::normalize( $this->code );
		$GLOBALS['__seo_options']['woodash_webhook_secret'] = 's3cret';
		$GLOBALS['__seo_options']['woodash_store_id']       = '1096';
		$GLOBALS['__gc_wallet_response']                    = array(
			'response' => array( 'code' => 200 ),
			'body'     => '{"url":"https://app.test/card"}',
		);
		$link = new Wallet_Link();

		$this->assertSame( 'https://app.test/card', $link->get( $this->card, $normalized ) );
		list( $url, $args ) = $GLOBALS['__gc_wallet_post'];
		$this->assertSame( Wallet_Link::DEFAULT_URL, $url );
		$this->assertSame( hash_hmac( 'sha256', $args['body'], 's3cret' ), $args['headers']['X-WooDash-Signature'] );
		$sent = json_decode( $args['body'], true );
		$this->assertSame( 1096, $sent['store_id'] );
		$this->assertSame( (int) $this->card->id, $sent['wp_card_id'] );
		$this->assertSame( Code::format( $normalized ), $sent['code'] );

		$GLOBALS['__gc_wallet_response'] = array( 'response' => array( 'code' => 503 ) );
		StoreDash_Helpers::$logs         = array();
		$this->assertNull( $link->get( $this->card, $normalized ) );
		$this->assertStringNotContainsString( Code::format( $normalized ), json_encode( StoreDash_Helpers::$logs ) );

		$GLOBALS['__seo_options'][ Wallet_Link::URL_OPTION ] = '';
		$this->assertNull( $link->get( $this->card, $normalized ) );
	}
}
