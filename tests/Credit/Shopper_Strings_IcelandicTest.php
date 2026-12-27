<?php
/**
 * Every rewards credit text a shopper can see has an Icelandic translation with
 * the same placeholders (audit 2026-12-24 CI-7). The strings are read from the
 * source, so a new or reworded one fails here until it is translated.
 *
 * @package StoreDash\Tests\Credit
 */

use PHPUnit\Framework\TestCase;

/**
 * @coversNothing
 */
class Shopper_Strings_IcelandicTest extends TestCase {

	/** Texts in shopper-only files that a shopper never sees. */
	const NOT_SHOPPER_FACING = array( 'Authentication required' );

	/** Shopper texts in files that also hold merchant order notes. */
	const MIXED_FILES = array(
		'Engine/Spend_Handler.php'         => array(
			'Rewards credit',
			'Your rewards credit balance no longer covers the amount applied. Please refresh the page and try again.',
			'Rewards credit could not be applied. Please try again.',
			'The rewards credit used on this order is no longer available, so the order cannot be paid right now. Please try again later or place a new order.',
		),
		'Blocks/Store_API_Integration.php' => array( 'Please log in to use rewards credit.' ),
	);

	/** Literal first arguments of the translation calls in a file. */
	private function strings_in( string $file ): array {
		preg_match_all( "/\\b(?:__|_e|esc_html__|esc_html_e|esc_attr__|esc_attr_e)\\(\\s*'((?:[^'\\\\\\\\]|\\\\\\\\.)*)'/", (string) file_get_contents( $file ), $m );
		return array_map( 'stripslashes', $m[1] );
	}

	private function placeholders( string $text ): array {
		preg_match_all( '/%(?:\d+\$)?[sd]/', $text, $m );
		sort( $m[0] );
		return $m[0];
	}

	public function test_shopper_strings_are_translated_with_the_same_placeholders(): void {
		$root     = __DIR__ . '/../../';
		$messages = ( require $root . 'languages/storedash-is_IS.l10n.php' )['messages'];
		$strings  = array();
		$files    = glob( $root . 'inc/Credit/Checkout/*.php' );
		$files[]  = $root . 'inc/Credit/Controllers/Credit_Claim_Controller.php';
		foreach ( $files as $file ) {
			$strings = array_merge( $strings, $this->strings_in( $file ) );
		}
		foreach ( self::MIXED_FILES as $file => $texts ) {
			$this->assertSame( array(), array_diff( $texts, $this->strings_in( $root . 'inc/Credit/' . $file ) ), "$file no longer has this text: update the list and the translation" );
			$strings = array_merge( $strings, $texts );
		}
		$strings = array_diff( array_unique( $strings ), self::NOT_SHOPPER_FACING );
		$this->assertGreaterThan( 20, count( $strings ), 'the strings were found' );

		$this->assertSame( array(), array_values( array_diff( $strings, array_keys( $messages ) ) ), 'missing in languages/storedash-is_IS.l10n.php' );
		foreach ( $strings as $string ) {
			$this->assertSame( $this->placeholders( $string ), $this->placeholders( $messages[ $string ] ), $string );
		}
	}
}
