<?php
/**
 * The FBT widget script recomputes the "extras" and grand-total rows in the
 * browser. It can only print them the way `wc_price()` does when the server
 * hands it the store's real price format — nothing else on the page does.
 *
 * Pins what `FBT_Placement::register_assets()` localizes as
 * `storedashFbt.price`: decimals, separators, the currency symbol and its
 * position, all entity-decoded (the script inserts them as text, never HTML).
 *
 * @package StoreDash\Tests\FBT
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Services\FBT\FBT_Placement;

require_once __DIR__ . '/fbt-stubs.php';

class FBT_Price_Format_LocalizeTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['__fbt_hooks']     = array();
		$GLOBALS['__fbt_localized'] = array();
	}

	/**
	 * Localize with the given store currency settings and return `price`.
	 *
	 * @param array $currency { decimals, decimal_separator, thousand_separator, symbol, format }.
	 * @return mixed
	 */
	private function localized_price( array $currency ) {
		$GLOBALS['__fbt_currency'] = $currency;

		( new FBT_Placement() )->register_assets();

		$this->assertArrayHasKey( 'storedashFbt', $GLOBALS['__fbt_localized'] );
		$this->assertArrayHasKey(
			'price',
			$GLOBALS['__fbt_localized']['storedashFbt'],
			'The widget script gets no price format, so it cannot print totals like wc_price() does.'
		);

		return $GLOBALS['__fbt_localized']['storedashFbt']['price'];
	}

	public function test_isk_store_gets_zero_decimals_dot_thousands_and_a_spaced_suffix_symbol(): void {
		$price = $this->localized_price(
			array(
				'decimals'           => 0,
				'decimal_separator'  => ',',
				'thousand_separator' => '.',
				'symbol'             => 'kr.',
				'format'             => '%2$s&nbsp;%1$s',
			)
		);

		$this->assertSame(
			array(
				'decimals'           => 0,
				'decimal_separator'  => ',',
				'thousand_separator' => '.',
				'currency_symbol'    => 'kr.',
				'price_format'       => "%v\u{00a0}%s",
			),
			$price
		);
	}

	public function test_usd_store_gets_a_decoded_dollar_prefix_and_two_decimals(): void {
		$price = $this->localized_price(
			array(
				'decimals'           => 2,
				'decimal_separator'  => '.',
				'thousand_separator' => ',',
				'symbol'             => '&#36;',
				'format'             => '%1$s%2$s',
			)
		);

		$this->assertSame(
			array(
				'decimals'           => 2,
				'decimal_separator'  => '.',
				'thousand_separator' => ',',
				'currency_symbol'    => '$',
				'price_format'       => '%s%v',
			),
			$price
		);
	}

	public function test_eur_store_gets_a_comma_decimal_and_a_decoded_euro_sign(): void {
		$price = $this->localized_price(
			array(
				'decimals'           => 2,
				'decimal_separator'  => ',',
				'thousand_separator' => '.',
				'symbol'             => '&euro;',
				'format'             => '%2$s&nbsp;%1$s',
			)
		);

		$this->assertSame( 2, $price['decimals'] );
		$this->assertSame( ',', $price['decimal_separator'] );
		$this->assertSame( '.', $price['thousand_separator'] );
		$this->assertSame( '€', $price['currency_symbol'] );
		$this->assertSame( "%v\u{00a0}%s", $price['price_format'] );
	}

	public function test_entity_separators_are_decoded_and_an_empty_thousand_separator_stays_empty(): void {
		$spaced = $this->localized_price(
			array(
				'decimals'           => 2,
				'decimal_separator'  => ',',
				'thousand_separator' => '&nbsp;',
				'symbol'             => 'kr',
				'format'             => '%2$s&nbsp;%1$s',
			)
		);
		$this->assertSame( "\u{00a0}", $spaced['thousand_separator'] );

		$none = $this->localized_price(
			array(
				'decimals'           => 2,
				'decimal_separator'  => '.',
				'thousand_separator' => '',
				'symbol'             => '&#36;',
				'format'             => '%1$s%2$s',
			)
		);
		$this->assertSame( '', $none['thousand_separator'] );
	}

	public function test_existing_localized_keys_are_unchanged(): void {
		$this->localized_price(
			array(
				'decimals'           => 2,
				'decimal_separator'  => '.',
				'thousand_separator' => ',',
				'symbol'             => '&#36;',
				'format'             => '%1$s%2$s',
			)
		);

		$data = $GLOBALS['__fbt_localized']['storedashFbt'];

		$this->assertSame( 'https://shop.test/wp-admin/admin-ajax.php', $data['ajax_url'] );
		$this->assertSame( 'nonce-storedash_fbt_add_bundle', $data['nonce'] );
		$this->assertArrayHasKey( 'cart_url', $data );
		$this->assertSame( 'Could not add to cart. Please try again.', $data['strings']['error_general'] );
	}
}
