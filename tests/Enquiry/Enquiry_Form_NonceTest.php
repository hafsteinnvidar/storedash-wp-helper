<?php
/**
 * Which nonce the enquiry form really uses.
 *
 * The submit handler verifies ONE request field: `nonce`, which the widget
 * script sends from the localized `storedashEnquiry.nonce` (refreshed on first
 * interaction, so page-cached HTML keeps working). The script builds the
 * request body by hand and never serialises the form.
 *
 * The forms also used to print `wp_nonce_field( …, 'storedash_enquiry_nonce' )`:
 * a hidden nonce plus a `_wp_http_referer` input that nothing ever read, baked
 * into every cached product page and a duplicate DOM id whenever two enquiry
 * forms shared a page. It is gone from the markup. Pages cached before that
 * still carry it, so the handler must keep ignoring it — pinned here.
 *
 * @package StoreDash\Tests\Enquiry
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Services\Enquiry\Enquiry_Config;
use StoreDash\Services\Enquiry\Enquiry_Handler;
use StoreDash\Services\Enquiry\Enquiry_Renderer;
use StoreDash\Services\Enquiry\Enquiry_Test_Json_Response;

require_once __DIR__ . '/enquiry-stubs.php';

class Enquiry_Form_NonceTest extends TestCase {

	const PRODUCT_ID = 55;

	protected function setUp(): void {
		Enquiry_Test_Env::reset();

		$GLOBALS['__test_products'][ self::PRODUCT_ID ] = new Enquiry_Test_Product( self::PRODUCT_ID );
	}

	protected function tearDown(): void {
		Enquiry_Test_Env::restore();
	}

	private function submit( array $fields ): Enquiry_Test_Json_Response {
		Enquiry_Test_Env::post(
			array_merge(
				array(
					'action'         => 'storedash_enquiry_submit',
					'product_id'     => (string) self::PRODUCT_ID,
					'customer_name'  => 'Jón Jónsson',
					'customer_email' => 'shopper@example.com',
					'message'        => 'Is this in stock?',
				),
				$fields
			)
		);

		try {
			( new Enquiry_Handler() )->handle_submit();
		} catch ( Enquiry_Test_Json_Response $response ) {
			return $response;
		}

		$this->fail( 'The handler returned without answering the request.' );
	}

	// -------------------------------------------------------------- handler.

	public function test_the_handler_verifies_the_request_field_called_nonce(): void {
		$response = $this->submit( array( 'nonce' => 'nonce-storedash_enquiry_submit' ) );

		$this->assertTrue( $response->ok );
		$this->assertCount( 1, $GLOBALS['wpdb']->inserts );
		$this->assertSame(
			array( array( 'storedash_enquiry_submit', 'nonce', false ) ),
			$GLOBALS['__enquiry']['referer_checks']
		);
	}

	public function test_the_old_hidden_nonce_field_cannot_authorise_a_submission(): void {
		// Only the form's own hidden field, no `nonce`: the handler never
		// looked at it, so this was always a 403.
		$response = $this->submit(
			array(
				'storedash_enquiry_nonce' => 'nonce-storedash_enquiry_submit',
				'_wp_http_referer'        => '/product/test/',
			)
		);

		$this->assertFalse( $response->ok );
		$this->assertSame( 403, $response->status );
		$this->assertSame( array(), $GLOBALS['wpdb']->inserts );
	}

	/**
	 * @dataProvider stale_hidden_fields
	 */
	public function test_a_page_cached_with_the_old_hidden_field_still_submits( string $hidden_value ): void {
		$response = $this->submit(
			array(
				'nonce'                   => 'nonce-storedash_enquiry_submit',
				'storedash_enquiry_nonce' => $hidden_value,
				'_wp_http_referer'        => '/product/test/',
			)
		);

		$this->assertTrue( $response->ok, 'the old field is ignored, whatever it holds' );
		$this->assertCount( 1, $GLOBALS['wpdb']->inserts );
		$this->assertCount( 1, $GLOBALS['__enquiry']['remote_posts'] );
	}

	public function stale_hidden_fields(): array {
		return array(
			'still valid' => array( 'nonce-storedash_enquiry_submit' ),
			'expired'     => array( 'expired-nonce' ),
			'empty'       => array( '' ),
		);
	}

	// ------------------------------------------------------- widget script.

	public function test_the_widget_script_sends_the_localized_nonce_and_never_reads_the_form_field(): void {
		$js = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/js/enquiry-widget.js' );

		$this->assertStringContainsString( 'nonce: storedashEnquiry.nonce', $js );
		$this->assertStringNotContainsString( 'storedash_enquiry_nonce', $js );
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
	public function test_the_rendered_form_carries_no_unused_nonce_field( bool $modal ): void {
		$html = Enquiry_Renderer::render( Enquiry_Config::get(), wc_get_product( self::PRODUCT_ID ), $modal );

		$this->assertStringNotContainsString( 'storedash_enquiry_nonce', $html );
		$this->assertStringNotContainsString( '_wp_http_referer', $html );
		$this->assertStringNotContainsString( 'nonce', $html );
	}

	/**
	 * @dataProvider display_modes
	 */
	public function test_the_rendered_form_still_carries_everything_the_script_reads( bool $modal ): void {
		$html = Enquiry_Renderer::render( Enquiry_Config::get(), wc_get_product( self::PRODUCT_ID ), $modal );

		$this->assertStringContainsString( '<form class="storedash-enquiry-form-fields"', $html );
		$this->assertStringContainsString( 'data-product-id="55"', $html );
		$this->assertStringContainsString( 'data-variation-id="0"', $html );
		$this->assertStringContainsString( 'name="customer_name"', $html );
		$this->assertStringContainsString( 'name="customer_email"', $html );
		$this->assertStringContainsString( 'name="message"', $html );
		$this->assertStringContainsString( 'name="website"', $html );

		$stamp = Enquiry_Handler::form_stamp();

		$this->assertStringContainsString( '<input type="hidden" name="_ts" value="' . $stamp['ts'] . '" />', $html );
		$this->assertStringContainsString( '<input type="hidden" name="_tsh" value="' . $stamp['hash'] . '" />', $html );
	}

	public function display_modes(): array {
		return array(
			'inline form'          => array( false ),
			'trigger button+modal' => array( true ),
		);
	}
}
