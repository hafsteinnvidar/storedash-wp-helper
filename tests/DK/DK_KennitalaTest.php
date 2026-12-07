<?php
/**
 * Unit tests for StoreDash\Services\DK\DK_Kennitala.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Services\DK\DK_Kennitala;

require_once __DIR__ . '/dk-stubs.php';

/**
 * @covers \StoreDash\Services\DK\DK_Kennitala
 */
class DK_KennitalaTest extends TestCase {

	public function test_normalize_keeps_only_ten_digit_values(): void {
		$this->assertSame( '0101302989', DK_Kennitala::normalize( '010130-2989' ) );
		$this->assertSame( '0101302989', DK_Kennitala::normalize( ' 0101302989 ' ) );
		$this->assertSame( '', DK_Kennitala::normalize( 101302989 ), 'int drops the leading zero → 9 digits' );
		$this->assertSame( '5302697609', DK_Kennitala::normalize( 5302697609 ) );
		$this->assertSame( '', DK_Kennitala::normalize( '010130298' ) );
		$this->assertSame( '', DK_Kennitala::normalize( '01013029891' ) );
		$this->assertSame( '', DK_Kennitala::normalize( null ) );
		$this->assertSame( '', DK_Kennitala::normalize( array( '0101302989' ) ) );
	}

	public function test_valid_individual_and_company_numbers(): void {
		$this->assertTrue( DK_Kennitala::is_valid( '0101302989' ) );
		$this->assertTrue( DK_Kennitala::is_valid( '010130-2989' ) );
		$this->assertTrue( DK_Kennitala::is_valid( '5302697609' ), 'company kennitala (day + 40)' );
	}

	public function test_bad_check_digit_is_invalid(): void {
		$this->assertFalse( DK_Kennitala::is_valid( '0101302999' ) );
		$this->assertFalse( DK_Kennitala::is_valid( '1234567890' ) );
	}

	public function test_impossible_date_parts_are_invalid(): void {
		$this->assertFalse( DK_Kennitala::is_valid( '3201302989' ), 'day 32' );
		$this->assertFalse( DK_Kennitala::is_valid( '0113302989' ), 'month 13' );
		$this->assertFalse( DK_Kennitala::is_valid( '0001302989' ), 'day 0' );
	}

	/**
	 * The date guard, on its own.
	 *
	 * Two of the numbers above ('0113302989', '0001302989') also fail the
	 * checksum, so they say nothing about the date check. Every number here has
	 * a correct check digit and century digit: only the day / month guard can
	 * turn it down. All are dated 2099, so none can be a real person's or
	 * company's number.
	 *
	 * @dataProvider impossible_dates_with_a_valid_checksum
	 *
	 * @param string $kennitala Checksum-valid number with an impossible date.
	 */
	public function test_date_guard_rejects_what_the_checksum_lets_through( string $kennitala ): void {
		$this->assertTrue( self::checksum_and_century_pass( $kennitala ), 'fixture must pass the checksum and century digit' );
		$this->assertFalse( DK_Kennitala::is_valid( $kennitala ) );
	}

	public function impossible_dates_with_a_valid_checksum(): array {
		return array(
			'day 0'                          => array( '0001992060' ),
			'day 32'                         => array( '3201992040' ),
			'day 40 (gap before companies)'  => array( '4001992050' ),
			'company day 32 (72 - 40)'       => array( '7201992030' ),
			'month 0'                        => array( '0100992180' ),
			'month 13'                       => array( '0113992070' ),
			'month 13 (audit fixture)'       => array( '0113300029' ),
			'day 0 (audit fixture)'          => array( '0001300019' ),
			'company day 32 (audit fixture)' => array( '7201300099' ),
		);
	}

	/**
	 * The edges of the allowed range must stay valid, so a guard that is made
	 * too tight (`$day > 30`, `$month > 11`, `$day > 39` for companies) fails too.
	 *
	 * @dataProvider edge_dates_that_are_valid
	 *
	 * @param string $kennitala Checksum-valid number on the edge of the range.
	 */
	public function test_date_guard_keeps_the_edges_of_the_range( string $kennitala ): void {
		$this->assertTrue( DK_Kennitala::is_valid( $kennitala ) );
	}

	public function edge_dates_that_are_valid(): array {
		return array(
			'day 1, month 1'      => array( '0101992040' ),
			'day 31'              => array( '3101992060' ),
			'month 12'            => array( '0112992020' ),
			'company day 1 (41)'  => array( '4101992030' ),
			'company day 31 (71)' => array( '7101992050' ),
		);
	}

	/**
	 * Mod-11 check digit + century digit, without any date check. Kept in the
	 * test on purpose: it proves a fixture gets past everything except the
	 * date guard.
	 *
	 * @param string $digits Ten digits.
	 * @return bool
	 */
	private static function checksum_and_century_pass( string $digits ): bool {
		$sum = 0;
		foreach ( array( 3, 2, 7, 6, 5, 4, 3, 2 ) as $i => $weight ) {
			$sum += (int) $digits[ $i ] * $weight;
		}
		$remainder = $sum % 11;
		$check     = 0 === $remainder ? 0 : 11 - $remainder;

		return 10 !== $check && (int) $digits[8] === $check && in_array( $digits[9], array( '8', '9', '0' ), true );
	}

	public function test_century_digit_must_be_8_9_or_0(): void {
		$this->assertFalse( DK_Kennitala::is_valid( '0101302985' ) );
	}

	public function test_too_short_or_empty_is_invalid(): void {
		$this->assertFalse( DK_Kennitala::is_valid( '' ) );
		$this->assertFalse( DK_Kennitala::is_valid( '010130298' ) );
	}

	public function test_format_adds_the_dash(): void {
		$this->assertSame( '010130-2989', DK_Kennitala::format( '0101302989' ) );
		$this->assertSame( '', DK_Kennitala::format( 'abc' ) );
	}
}
