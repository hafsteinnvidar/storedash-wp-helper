<?php
/**
 * Which nonce the waitlist form really uses.
 *
 * The submit handler verifies ONE request field: `nonce`, which the widget
 * script sends from the localized `storedashWaitlist.nonce` (refreshed at
 * init, so page-cached HTML keeps working). The script builds the request
 * body by hand and never serialises the form.
 *
 * The rendered form also used to print
 * `wp_nonce_field( …, 'storedash_waitlist_nonce' )`: a hidden nonce plus a
 * `_wp_http_referer` input that nothing ever read, baked into every cached
 * product page and a duplicate DOM id whenever two forms shared a page. It is
 * gone from the markup. Pages cached before that still carry it, so the
 * handler must keep ignoring it — pinned here.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Services\Waitlist\Waitlist_Config;
use StoreDash\Services\Waitlist\Waitlist_Handler;
use StoreDash\Services\Waitlist\Waitlist_Renderer;

require_once __DIR__ . '/waitlist-ajax-stubs.php';
require_once __DIR__ . '/../../inc/services/waitlist/class-waitlist-config.php';
require_once __DIR__ . '/../../inc/services/waitlist/class-waitlist-handler.php';
require_once __DIR__ . '/../../inc/services/waitlist/class-waitlist-renderer.php';

/**
 * @covers \StoreDash\Services\Waitlist\Waitlist_Handler
 * @covers \StoreDash\Services\Waitlist\Waitlist_Renderer
 */
class Waitlist_Form_NonceTest extends TestCase {

	const PRODUCT_ID = 10;

	/** @var Waitlist_Test_WPDB */
	private $db;

	/** @var mixed */
	private $previous_wpdb;

	protected function setUp(): void {
		Optin_Test_WP::reset();
		Waitlist_Ajax_Test_Env::reset();
		$GLOBALS['__seo_options']['woodash_store_id']       = 77;
		$GLOBALS['__seo_options']['woodash_webhook_secret'] = 'secret';
		$GLOBALS['__test_products'][ self::PRODUCT_ID ]     = new Waitlist_Test_Product( self::PRODUCT_ID );
		Waitlist_Config::flush_cache();

		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
		$this->db            = new Waitlist_Test_WPDB();
		$GLOBALS['wpdb']     = $this->db;
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->previous_wpdb;
		$_POST           = array();
		unset( $GLOBALS['__test_products'][ self::PRODUCT_ID ] );
		Waitlist_Config::flush_cache();
	}

	/** Posts the shopper's fields plus `$fields` and returns the handler's JSON answer. */
	private function submit( array $fields ): array {
		$_POST = array_merge(
			array(
				'action'         => 'storedash_waitlist_submit',
				'product_id'     => (string) self::PRODUCT_ID,
				'variation_id'   => '0',
				'customer_email' => 'shopper@example.com',
			),
			$fields
		);

		( new Waitlist_Handler() )->handle_submit();

		$this->assertCount( 1, Waitlist_Ajax_Test_Env::answers(), 'exactly one JSON answer expected' );
		return Waitlist_Ajax_Test_Env::answers()[0];
	}

	/** Stock result for a simple out-of-stock product, as Waitlist_Stock::resolve() shapes it. */
	private function stock(): array {
		return array(
			'eligible'     => true,
			'product_id'   => self::PRODUCT_ID,
			'variation_id' => 0,
			'is_variable'  => false,
			'all_oos'      => true,
			'variations'   => array(),
		);
	}

	private function render( string $display_mode ): string {
		$config                 = Waitlist_Config::defaults();
		$config['display_mode'] = $display_mode;

		return Waitlist_Renderer::render( $config, wc_get_product( self::PRODUCT_ID ), $this->stock() );
	}

	// -------------------------------------------------------------- handler.

	public function test_the_handler_verifies_the_request_field_called_nonce(): void {
		$answer = $this->submit( array( 'nonce' => Waitlist_Ajax_Test_Env::nonce() ) );

		$this->assertTrue( $answer['success'] );
		$this->assertCount( 1, $this->db->inserts );
		$this->assertSame(
			array( array( 'storedash_waitlist_submit', 'nonce', false ) ),
			$GLOBALS['__waitlist_ajax']['referer_checks']
		);
	}

	public function test_the_old_hidden_nonce_field_cannot_authorise_a_submission(): void {
		// Only the form's own hidden field, no `nonce`: the handler never
		// looked at it, so this was always a 403.
		$answer = $this->submit(
			array(
				'storedash_waitlist_nonce' => Waitlist_Ajax_Test_Env::nonce(),
				'_wp_http_referer'         => '/product/test/',
			)
		);

		$this->assertFalse( $answer['success'] );
		$this->assertSame( 403, $answer['status'] );
		$this->assertSame( array(), $this->db->inserts );
	}

	/**
	 * @dataProvider stale_hidden_fields
	 */
	public function test_a_page_cached_with_the_old_hidden_field_still_submits( string $hidden_value ): void {
		$answer = $this->submit(
			array(
				'nonce'                    => Waitlist_Ajax_Test_Env::nonce(),
				'storedash_waitlist_nonce' => $hidden_value,
				'_wp_http_referer'         => '/product/test/',
			)
		);

		$this->assertTrue( $answer['success'], 'the old field is ignored, whatever it holds' );
		$this->assertCount( 1, $this->db->inserts );
	}

	public function stale_hidden_fields(): array {
		return array(
			'still valid' => array( 'nonce-storedash_waitlist_submit' ),
			'expired'     => array( 'expired-nonce' ),
			'empty'       => array( '' ),
		);
	}

	// ------------------------------------------------------- widget script.

	public function test_the_widget_script_sends_the_localized_nonce_and_never_reads_the_form_field(): void {
		$js = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/js/waitlist-widget.js' );

		$this->assertStringContainsString( 'nonce: storedashWaitlist.nonce', $js );
		$this->assertStringNotContainsString( 'storedash_waitlist_nonce', $js );
		$this->assertStringNotContainsString( '_wp_http_referer', $js );
		$this->assertStringNotContainsString( '_wpnonce', $js );
		// The body is built field by field, never by serialising the form.
		$this->assertStringContainsString( 'new URLSearchParams(', $js );
		$this->assertStringNotContainsString( 'FormData', $js );
	}

	// ------------------------------------------------------------- renderer.

	/**
	 * @dataProvider display_modes
	 */
	public function test_the_rendered_form_carries_no_unused_nonce_field( string $display_mode ): void {
		$html = $this->render( $display_mode );

		$this->assertStringContainsString( 'storedash-waitlist-form-fields', $html, 'the form itself must render' );
		$this->assertStringNotContainsString( 'storedash_waitlist_nonce', $html );
		$this->assertStringNotContainsString( '_wp_http_referer', $html );
		$this->assertStringNotContainsString( 'nonce', $html );
	}

	/**
	 * Product hook + shortcode (or two shortcodes) put two forms on one page.
	 *
	 * @dataProvider display_modes
	 */
	public function test_two_forms_on_one_page_share_no_element_id( string $display_mode ): void {
		$html = $this->render( $display_mode ) . $this->render( $display_mode );

		preg_match_all( '/\sid="([^"]+)"/', $html, $matches );

		$this->assertSame( array_values( array_unique( $matches[1] ) ), $matches[1], 'duplicate DOM ids' );
	}

	/**
	 * Everything the widget script and the handler DO use is still printed.
	 *
	 * @dataProvider display_modes
	 */
	public function test_the_rendered_form_keeps_the_fields_the_script_reads( string $display_mode ): void {
		$html = $this->render( $display_mode );

		$this->assertStringContainsString( 'data-product-id="' . self::PRODUCT_ID . '"', $html );
		$this->assertStringContainsString( 'name="customer_email"', $html );
		$this->assertStringContainsString( 'name="website"', $html );
		$this->assertMatchesRegularExpression( '/name="_ts" value="\d+"/', $html );
		$this->assertMatchesRegularExpression( '/name="_tsh" value="[a-f0-9]+"/', $html );
		$this->assertStringContainsString( 'storedash-waitlist-submit', $html );
	}

	public function display_modes(): array {
		return array(
			'inline' => array( 'inline' ),
			'modal'  => array( 'modal' ),
		);
	}
}
