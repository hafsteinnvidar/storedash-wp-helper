<?php
/**
 * The dashboard's "is the enquiry form really showing?" check.
 *
 * `GET storedash/v1/enquiry/placement-status` loads one in-scope product page
 * and looks for the form. Its promise is "never a false green": it may say it
 * could not check, but it must not say `verified` when the form is not there.
 *
 * The old marker was the bare string `storedash-enquiry-widget`, which is
 * also the handle of the stylesheet and script the plugin enqueues on every
 * eligible product page (`id='storedash-enquiry-widget-css'`) and the class
 * of the Elementor widget. So the check went green whenever the assets were
 * on the page, whether or not the automatic placement printed anything.
 *
 * The positive cases use the real Enquiry_Renderer output, so the verifier's
 * marker and the renderer's markup cannot drift apart unnoticed.
 *
 * @package StoreDash\Tests\Enquiry
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Services\Enquiry\Enquiry_Config;
use StoreDash\Services\Enquiry\Enquiry_Renderer;
use StoreDash\Services\Enquiry\Enquiry_Settings_Controller;

require_once __DIR__ . '/enquiry-stubs.php';

class Enquiry_Placement_VerifierTest extends TestCase {

	const PRODUCT_ID = 55;

	protected function setUp(): void {
		Enquiry_Test_Env::reset();

		$GLOBALS['__test_products'][ self::PRODUCT_ID ] = new Enquiry_Test_Product( self::PRODUCT_ID );
		$GLOBALS['wpdb']->col_result                    = array( (string) self::PRODUCT_ID );

		Enquiry_Test_Env::set_config(
			array(
				'enabled'        => true,
				'entitled'       => true,
				'placement_mode' => 'hook',
			)
		);
	}

	protected function tearDown(): void {
		Enquiry_Test_Env::restore();
	}

	/**
	 * Run the verification the way the REST route does.
	 *
	 * @param bool $refresh The `refresh` request parameter.
	 */
	private function verify( bool $refresh = true ): array {
		$request = new class( $refresh ) {

			/** @var bool */
			private $refresh;

			public function __construct( bool $refresh ) {
				$this->refresh = $refresh;
			}

			public function get_param( $key ) {
				return 'refresh' === $key ? $this->refresh : null;
			}
		};

		return ( new Enquiry_Settings_Controller() )->get_placement_status( $request );
	}

	/**
	 * A product page as WordPress prints it once the plugin has enqueued the
	 * enquiry assets: the stylesheet link in the head, the localized data and
	 * the script in the footer, and `$content` in between.
	 */
	private function page( string $content, string $head_extra = '' ): void {
		$base = 'https://shop.test/wp-content/plugins/storedash/assets/';

		$GLOBALS['__enquiry']['remote_get_response'] = array(
			'response' => array( 'code' => 200 ),
			'body'     => '<!DOCTYPE html><html><head>'
				. "<link rel='stylesheet' id='storedash-enquiry-widget-css' href='{$base}css/enquiry-widget.css?ver=1.0.0' media='all' />"
				. $head_extra
				. '</head><body class="single single-product"><div class="product"><div class="summary">'
				. $content
				. '</div></div>'
				. "<script id='storedash-enquiry-widget-js-extra'>var storedashEnquiry = {\"ajax_url\":\"https://shop.test/wp-admin/admin-ajax.php\"};</script>"
				. "<script src='{$base}js/enquiry-widget.js?ver=1.0.0' id='storedash-enquiry-widget-js'></script>"
				. '</body></html>',
		);
	}

	/**
	 * What Enquiry_Renderer really prints for the test product.
	 */
	private function form_markup( bool $modal ): string {
		$markup = Enquiry_Renderer::render( Enquiry_Config::get(), wc_get_product( self::PRODUCT_ID ), $modal );

		$this->assertNotSame( '', $markup );

		return $markup;
	}

	// ----------------------------------------------------- no false green.

	public function test_assets_on_the_page_without_the_form_is_not_verified(): void {
		// Assets enqueued for an eligible product, but the theme dropped the
		// tab / summary output and printed no footer fallback either.
		$this->page( '<p>No enquiry form here.</p>' );

		$result = $this->verify();

		$this->assertSame( 'not_found', $result['status'] );
		$this->assertSame( 'markup_absent', $result['reason'] );
		$this->assertSame( '', $result['position'] );
	}

	public function test_a_leftover_elementor_widget_is_not_the_automatic_placement(): void {
		// Store switched from the Elementor widget to automatic placement, the
		// old widget is still in the template, and the hook output is missing.
		$this->page(
			'<div class="elementor-widget-storedash_product_enquiry">'
			. '<div class="storedash-enquiry-widget storedash-enquiry-widget--full-width" data-product-id="55" data-variation-id="0">'
			. '<div class="storedash-enquiry-form"><form class="storedash-enquiry-form-fields"></form></div>'
			. '</div></div>'
		);

		$result = $this->verify();

		$this->assertSame( 'not_found', $result['status'] );
		$this->assertSame( 'markup_absent', $result['reason'] );
	}

	public function test_the_stylesheet_inlined_into_the_page_is_not_the_form(): void {
		// A CSS optimiser that inlines the plugin stylesheet puts every
		// selector, including the `--tokens` ones, into the HTML.
		$css = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/css/enquiry-widget.css' );
		$this->assertStringContainsString( '.storedash-enquiry-widget--tokens', $css );

		$this->page( '<p>No enquiry form here.</p>', '<style id="storedash-enquiry-widget-inline-css">' . $css . '</style>' );

		$this->assertSame( 'not_found', $this->verify()['status'] );
	}

	public function test_the_widget_script_inlined_into_the_page_is_not_the_form(): void {
		$js = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/js/enquiry-widget.js' );

		$this->page( '<p>No enquiry form here.</p><script>' . $js . '</script>' );

		$this->assertSame( 'not_found', $this->verify()['status'] );
	}

	// ------------------------------------------------------------ verified.

	public function test_the_form_in_the_summary_is_verified_as_summary(): void {
		$this->page( $this->form_markup( true ) );

		$result = $this->verify();

		$this->assertSame( 'verified', $result['status'] );
		$this->assertSame( 'summary', $result['position'] );
		$this->assertSame( '', $result['reason'] );
	}

	public function test_the_form_in_the_product_tab_is_verified_as_tab(): void {
		$this->page(
			'<div class="woocommerce-Tabs-panel" id="tab-storedash_enquiry" role="tabpanel">'
			. $this->form_markup( false )
			. '</div>'
		);

		$result = $this->verify();

		$this->assertSame( 'verified', $result['status'] );
		$this->assertSame( 'tab', $result['position'] );
	}

	public function test_the_form_is_still_verified_when_an_optimiser_rewrites_attribute_quotes(): void {
		$markup = str_replace( '"', "'", $this->form_markup( true ) );

		$this->page( $markup );

		$this->assertSame( 'verified', $this->verify()['status'] );
	}

	public function test_the_form_is_verified_alongside_a_leftover_elementor_widget(): void {
		$this->page(
			'<div class="storedash-enquiry-widget" data-product-id="55" data-variation-id="0"></div>'
			. $this->form_markup( true )
		);

		$this->assertSame( 'verified', $this->verify()['status'] );
	}

	// ------------------------------------------------------------- fallback.

	public function test_the_footer_fallback_template_is_reported_as_fallback(): void {
		$this->page( '<template id="storedash-enquiry-fallback">' . $this->form_markup( true ) . '</template>' );

		$result = $this->verify();

		$this->assertSame( 'fallback', $result['status'] );
		$this->assertSame( 'fallback', $result['position'] );
		$this->assertSame( 'theme_renders_no_tabs_or_summary', $result['reason'] );
	}

	// ------------------------------------------- everything else unchanged.

	public function test_the_result_names_the_product_that_was_checked(): void {
		$this->page( $this->form_markup( true ) );

		$result = $this->verify();

		$this->assertSame( self::PRODUCT_ID, $result['product_id'] );
		$this->assertSame( 'Test product', $result['product_name'] );
		$this->assertSame( 'https://shop.test/product/55/', $result['product_url'] );
		$this->assertFalse( $result['cached'] );
		$this->assertSame(
			array( 'https://shop.test/product/55/?storedash_enquiry_check=1800000000' ),
			$GLOBALS['__enquiry']['remote_gets']
		);
	}

	public function test_a_disabled_form_is_reported_as_disabled_without_loading_a_page(): void {
		Enquiry_Test_Env::set_config(
			array(
				'enabled'        => false,
				'placement_mode' => 'hook',
			)
		);

		$result = $this->verify();

		$this->assertSame( 'disabled', $result['status'] );
		$this->assertSame( 'enquiry_disabled', $result['reason'] );
		$this->assertSame( array(), $GLOBALS['__enquiry']['remote_gets'] );
	}

	public function test_elementor_mode_is_reported_without_loading_a_page(): void {
		Enquiry_Test_Env::set_config(
			array(
				'enabled'        => true,
				'placement_mode' => 'elementor',
			)
		);

		$result = $this->verify();

		$this->assertSame( 'elementor_mode', $result['status'] );
		$this->assertSame( 'placement_handled_by_elementor_widget', $result['reason'] );
		$this->assertSame( array(), $GLOBALS['__enquiry']['remote_gets'] );
	}

	public function test_a_store_with_no_in_scope_product_cannot_be_checked(): void {
		$GLOBALS['wpdb']->col_result = array();

		$result = $this->verify();

		$this->assertSame( 'no_test_product', $result['status'] );
		$this->assertSame( 'no_published_product_matches_scope', $result['reason'] );
	}

	public function test_a_blocked_loopback_request_is_unverifiable(): void {
		$GLOBALS['__enquiry']['remote_get_response'] = new WP_Error( 'http_request_failed', 'cURL error 28' );

		$result = $this->verify();

		$this->assertSame( 'unverifiable', $result['status'] );
		$this->assertSame( 'loopback_failed: http_request_failed', $result['reason'] );
	}

	public function test_an_error_page_is_unverifiable(): void {
		$this->page( $this->form_markup( true ) );
		$GLOBALS['__enquiry']['remote_get_response']['response']['code'] = 503;

		$result = $this->verify();

		$this->assertSame( 'unverifiable', $result['status'] );
		$this->assertSame( 'http_503', $result['reason'] );
	}

	public function test_a_result_is_cached_until_a_refresh_is_asked_for(): void {
		$this->page( $this->form_markup( true ) );

		$first = $this->verify( true );
		$this->assertSame( 'verified', $first['status'] );
		$this->assertFalse( $first['cached'] );

		// The page loses the form, but a plain read serves the stored result.
		$this->page( '<p>No enquiry form here.</p>' );

		$second = $this->verify( false );
		$this->assertSame( 'verified', $second['status'] );
		$this->assertTrue( $second['cached'] );
		$this->assertCount( 1, $GLOBALS['__enquiry']['remote_gets'] );

		$third = $this->verify( true );
		$this->assertSame( 'not_found', $third['status'] );
		$this->assertFalse( $third['cached'] );
	}
}
