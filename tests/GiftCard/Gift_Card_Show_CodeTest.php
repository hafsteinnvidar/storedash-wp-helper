<?php
/**
 * Staff can read a card's full code (to write it on a paper card).
 *
 * @package StoreDash\Tests\GiftCard
 */

use PHPUnit\Framework\TestCase;
use StoreDash\GiftCard\Code;
use StoreDash\GiftCard\Controllers\Gift_Card_Action_Controller;

require_once __DIR__ . '/gift-card-stubs.php';
require_once __DIR__ . '/Card_LedgerTest.php';
require_once __DIR__ . '/../Credit/Credit_ControllersTest.php';
require_once __DIR__ . '/../../inc/GiftCard/Controllers/Abstract_Gift_Card_Controller.php';
require_once __DIR__ . '/../../inc/GiftCard/Controllers/Gift_Card_Action_Controller.php';

/**
 * Request with only the `{id}` route param.
 */
class Show_Code_Test_Request extends WP_REST_Request {
	private $card_id;
	public function __construct( int $id ) {
		$this->card_id = $id;
	}
	public function get_param( $key ) {
		return 'id' === $key ? $this->card_id : null;
	}
}

/**
 * @covers \StoreDash\GiftCard\Controllers\Gift_Card_Action_Controller::code
 */
class Gift_Card_Show_CodeTest extends TestCase {

	private $ledger;
	private $issued;

	protected function setUp(): void {
		$this->ledger = new Memory_Card_Ledger();
		$this->issued = $this->ledger->issue(
			array(
				'initial_amount' => 5000,
				'currency'       => 'ISK',
			),
			'issue:manual:show-code'
		);
	}

	private function code( int $id ) {
		return ( new Gift_Card_Action_Controller( $this->ledger ) )->code( new Show_Code_Test_Request( $id ) );
	}

	public function test_answers_the_code_with_dashes_and_nothing_else() {
		$this->assertSame(
			array( 'code' => Code::format( Code::normalize( $this->issued['code'] ) ) ),
			$this->code( (int) $this->issued['card']->id )
		);
	}

	public function test_unknown_card_is_not_found() {
		$this->assertSame( 'storedash_gift_card_not_found', $this->code( 999999 )->get_error_code() );
	}

	public function test_unreadable_code_is_an_error_and_not_an_empty_code() {
		$card = $this->ledger->get_card( (int) $this->issued['card']->id );
		$card->code_enc = 'g1:broken';
		$ledger = new class( $card ) extends Memory_Card_Ledger {
			private $only;
			public function __construct( $card ) {
				$this->only = $card;
			}
			public function get_card( int $id ) {
				return $this->only;
			}
		};
		$answer = ( new Gift_Card_Action_Controller( $ledger ) )->code( new Show_Code_Test_Request( 1 ) );
		$this->assertSame( 'storedash_gift_card_code_unavailable', $answer->get_error_code() );
	}
}
