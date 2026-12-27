<?php
/**
 * `GET /credit/ledger` (audit 2026-12-24 CI-20), the feed storedash-sync's
 * 6-hourly credit reconcile pages. That job reads a response without
 * `since_revision` as "helper too old" and skips the store, and sends
 * `since_revision=0` for a full pass, so both are pinned here.
 *
 * Real controller + Ledger logic on the in-memory ledger double.
 *
 * @package StoreDash\Tests\Credit
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Credit\Controllers\Credit_Ledger_Controller;
use StoreDash\Credit\Ledger;

require_once __DIR__ . '/Balance_Payload_ContractTest.php'; // Memory_Ledger, Balance_Contract_Request.
require_once __DIR__ . '/../../inc/Credit/Controllers/Credit_Ledger_Controller.php';

/**
 * @covers \StoreDash\Credit\Controllers\Credit_Ledger_Controller
 */
class Credit_Ledger_ControllerTest extends TestCase {

	/** @var Memory_Ledger */
	private $ledger;

	protected function setUp(): void {
		$this->ledger = new Memory_Ledger();
		foreach ( array( '1000', '2000', '2000' ) as $i => $revision ) { // Ids 1, 2, 3.
			$this->ledger->revision_clock = $revision;
			$this->ledger->add_credit(
				array(
					'customer_key' => 'a@b.is',
					'user_id'      => 7,
					'idem_key'     => 'seed:' . $i,
					'amount'       => 100,
					'type'         => Ledger::TYPE_MANUAL,
				)
			);
		}
	}

	private function feed( array $query ) {
		return ( new Credit_Ledger_Controller( $this->ledger ) )->feed( new Balance_Contract_Request( $query ) );
	}

	private static function ids( array $response ): array {
		return array_column( $response['rows'], 'id' );
	}

	/**
	 * @testWith ["0"]
	 *           ["000"]
	 *           [0]
	 */
	public function test_revision_zero_is_a_full_pass_and_is_echoed( $zero ): void {
		$result = $this->feed( array( 'since_revision' => $zero ) );

		$this->assertSame( array( 1, 2, 3 ), self::ids( $result ) );
		$this->assertSame( 3, $result['total'] );
		$this->assertSame( '0', $result['since_revision'] );
		$this->assertSame( 0, $result['after_id'] );
		$this->assertSame( 200, $result['per_page'] );
		$this->assertSame( array( '1000', '2000', '2000' ), array_column( $result['rows'], 'revision' ) );
	}

	public function test_after_id_continues_inside_one_revision(): void {
		$result = $this->feed(
			array(
				'since_revision' => '02000',
				'after_id'       => '2',
			)
		);

		$this->assertSame( array( 3 ), self::ids( $result ) );
		$this->assertSame( '2000', $result['since_revision'] );
		$this->assertSame( 2, $result['after_id'] );
	}

	public function test_since_revision_wins_over_since(): void {
		$result = $this->feed(
			array(
				'since_revision' => '2000',
				'since'          => 'not a date',
			)
		);

		$this->assertSame( array( 2, 3 ), self::ids( $result ) );
	}

	/**
	 * @testWith ["abc"]
	 *           ["-1"]
	 *           ["1.5"]
	 *           ["12345678901234567890"]
	 */
	public function test_bad_revision_is_a_400( string $revision ): void {
		$result = $this->feed( array( 'since_revision' => $revision ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'storedash_credit_invalid_since_revision', $result->get_error_code() );
		$this->assertSame( 400, $result->data['status'] );
	}

	public function test_per_page_is_kept_up_to_500(): void {
		// The job stops at a page shorter than it asked for, so 500 must stay 500.
		foreach ( array( '500' => 500, '9999' => 500, '2' => 2 ) as $asked => $used ) {
			$this->assertSame( $used, $this->feed( array( 'since_revision' => '0', 'per_page' => $asked ) )['per_page'] );
			$this->assertSame( $used, $this->feed( array( 'per_page' => $asked ) )['per_page'] );
		}
		$this->assertCount( 2, $this->feed( array( 'since_revision' => '0', 'per_page' => 2 ) )['rows'] );
	}

	/**
	 * @testWith [null]
	 *           [""]
	 */
	public function test_legacy_since_feed_does_not_claim_revision_support( $since_revision ): void {
		$result = $this->feed(
			array(
				'since_revision' => $since_revision,
				'since'          => '2020-01-01T00:00:00Z',
			)
		);

		$this->assertCount( 3, $result['rows'] );
		$this->assertArrayNotHasKey( 'since_revision', $result );
	}

	public function test_unparsable_since_is_a_400(): void {
		$result = $this->feed( array( 'since' => 'not a date' ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'storedash_credit_invalid_since', $result->get_error_code() );
		$this->assertSame( 400, $result->data['status'] );
	}
}
