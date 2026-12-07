<?php
/**
 * "Some items could not be added" — the bundle button's partial-failure message.
 *
 * The AJAX handler answers success as soon as the main product is in the
 * cart and lists every companion the cart refused in `failed`. The widget
 * script must not report that as "Added to cart": it shows the localized
 * `partial` string instead (its behaviour is exercised in a browser DOM
 * outside this suite). Pinned here: the handler really lists a refused
 * companion, the string is handed to the script, and the script carries the
 * same wording as its built-in fallback for pages cached before the string
 * existed.
 *
 * @package StoreDash\Tests\FBT
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Services\FBT\FBT_Cart;
use StoreDash\Services\FBT\FBT_Data;
use StoreDash\Services\FBT\FBT_Placement;
use StoreDash\Services\FBT\FBT_Test_Json_Response;

require_once __DIR__ . '/fbt-stubs.php';

class FBT_Partial_Add_MessageTest extends TestCase {

	const MESSAGE = 'Some items could not be added to your cart.';

	protected function setUp(): void {
		$GLOBALS['__fbt_hooks']     = array();
		$GLOBALS['__fbt_localized'] = array();
		$GLOBALS['__fbt_currency']  = array(
			'decimals'           => 2,
			'decimal_separator'  => '.',
			'thousand_separator' => ',',
			'symbol'             => '&#36;',
			'format'             => '%1$s%2$s',
		);
		$_POST                      = array();
	}

	protected function tearDown(): void {
		$_POST = array();
	}

	public function test_script_is_given_the_partial_failure_message(): void {
		( new FBT_Placement() )->register_assets();

		$this->assertSame(
			array(
				'error_general'  => 'Could not add to cart. Please try again.',
				'choose_options' => 'Please choose product options before adding to cart.',
				'partial'        => self::MESSAGE,
			),
			$GLOBALS['__fbt_localized']['storedashFbt']['strings']
		);
	}

	public function test_script_reads_the_failed_list_and_falls_back_to_the_same_wording(): void {
		$script = (string) file_get_contents( __DIR__ . '/../../assets/js/fbt-widget.js' );

		$this->assertStringContainsString( 'json.data.failed', $script );
		$this->assertStringContainsString( 'config.strings.partial', $script );
		$this->assertStringContainsString( "'" . self::MESSAGE . "'", $script );
	}

	public function test_handler_succeeds_and_lists_a_companion_the_cart_refused(): void {
		$unaddable       = new FBT_Test_Product( 700 );
		$unaddable->type = 'variable'; // The cart double refuses it, like WooCommerce.

		$GLOBALS['__fbt_products'] = array(
			600 => new FBT_Test_Product( 600 ),
			900 => new FBT_Test_Product( 900 ),
			700 => $unaddable,
		);
		$GLOBALS['__fbt_meta']     = array(
			600 => array(
				'storedash_fbt_ids'      => array( array( 'id' => 900 ), array( 'id' => 700 ) ),
				'storedash_fbt_discount' => '10',
			),
		);
		$GLOBALS['__fbt_filters']  = array();

		$wc                  = new stdClass();
		$wc->cart            = new FBT_Test_Cart();
		$GLOBALS['__fbt_wc'] = $wc;
		FBT_Data::flush_cache();

		$_POST = array(
			'nonce'      => 'n',
			'product_id' => '600',
			'items'      => '[{"id":900,"qty":1},{"id":700,"qty":1}]',
		);

		$response = null;
		try {
			( new ReflectionClass( FBT_Cart::class ) )->newInstanceWithoutConstructor()->handle_add_bundle();
		} catch ( FBT_Test_Json_Response $caught ) {
			$response = $caught;
		}

		$this->assertNotNull( $response );
		$this->assertTrue( $response->ok, 'The main product went in, so the request succeeds.' );
		$this->assertSame( array( 700 ), $response->data['failed'] );
		$this->assertSame( array( 'key_900_0' ), $response->data['companion_keys'] );
	}
}
