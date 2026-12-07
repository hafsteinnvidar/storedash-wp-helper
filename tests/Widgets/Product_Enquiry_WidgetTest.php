<?php
/**
 * The Elementor "Product Enquiry" widget's rendered form.
 *
 *  - Product / variation ids. The widget prints the ids twice: on its wrapper
 *    and on the form. The widget script submits the form's ids first and
 *    falls back to the wrapper's, so the two must always agree — for simple
 *    and variable products (product id, variation 0) and for a variation
 *    (parent id + variation id). Both are resolved once, in render().
 *  - No unused nonce field (the script sends the localized nonce).
 *  - The anti-bot stamp is server-rendered and signed.
 *  - The plan notice merchants see in the editor.
 *
 * @package StoreDash\Tests\Widgets
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Services\Enquiry\Enquiry_Handler;

require_once __DIR__ . '/widget-stubs.php';

class Product_Enquiry_WidgetTest extends TestCase {

	/** @var mixed */
	private $saved_product;
	/** @var bool */
	private $had_product;
	/** @var object|null */
	private $saved_plugin;
	/** @var Enquiry_Widget_Test_Editor */
	private $editor;

	protected function setUp(): void {
		Enquiry_Test_Env::reset();

		$this->had_product   = array_key_exists( 'product', $GLOBALS );
		$this->saved_product = $this->had_product ? $GLOBALS['product'] : null;
		$this->saved_plugin  = \Elementor\Plugin::$instance;

		$this->editor               = new Enquiry_Widget_Test_Editor();
		\Elementor\Plugin::$instance = (object) array( 'editor' => $this->editor );

		$GLOBALS['__enquiry']['is_product'] = true;
	}

	protected function tearDown(): void {
		if ( $this->had_product ) {
			$GLOBALS['product'] = $this->saved_product;
		} else {
			unset( $GLOBALS['product'] );
		}

		\Elementor\Plugin::$instance = $this->saved_plugin;

		Enquiry_Test_Env::restore();
	}

	/**
	 * Render the widget for the current `$product` global.
	 *
	 * @param array $overrides Widget settings to replace.
	 */
	private function render_widget( array $overrides = array() ): string {
		$widget                = new Product_Enquiry_Widget_Test_Double();
		$widget->test_settings = array_merge(
			array(
				'display_mode'            => 'inline',
				'full_width'              => 'yes',
				'trigger_hover_animation' => '',
				'button_icon'             => array( 'value' => '' ),
				'button_icon_position'    => 'before',
				'button_text'             => 'Ask a question',
				'button_hover_animation'  => '',
				'button_width'            => 'full',
				'form_title'              => 'Have a question?',
				'form_description'        => 'We will reply by email.',
				'success_message'         => 'Thank you!',
				'submitting_text'         => 'Sending...',
				'show_name_field'         => 'yes',
				'placeholder_name'        => 'Your name',
				'placeholder_email'       => 'Your email',
				'placeholder_message'     => 'Your question',
				'privacy_notice'          => '',
				'submit_button_text'      => 'Send',
			),
			$overrides
		);

		return $widget->output();
	}

	/**
	 * @return WC_Product
	 */
	private function product( int $id, string $type, int $parent_id = 0 ) {
		$product            = new WC_Product( $id );
		$product->type      = $type;
		$product->parent_id = $parent_id;

		return $product;
	}

	/**
	 * The ids printed on the widget wrapper and on the form inside it.
	 *
	 * @return array{wrapper:array{0:string,1:string},form:array{0:string,1:string}}
	 */
	private function printed_ids( string $html ): array {
		$this->assertSame(
			1,
			preg_match( '/<div class="storedash-enquiry-widget[^"]*" data-product-id="([^"]*)" data-variation-id="([^"]*)">/', $html, $wrapper ),
			'widget wrapper not found'
		);
		$this->assertSame(
			1,
			preg_match( '/<form class="storedash-enquiry-form-fields" data-product-id="([^"]*)" data-variation-id="([^"]*)"/', $html, $form ),
			'form not found'
		);

		return array(
			'wrapper' => array( $wrapper[1], $wrapper[2] ),
			'form'    => array( $form[1], $form[2] ),
		);
	}

	// ----------------------------------------------- product / variation ids.

	/**
	 * @dataProvider product_contexts
	 */
	public function test_the_wrapper_and_the_form_carry_the_same_ids( string $display_mode, string $type, int $id, int $parent_id, string $expected_product, string $expected_variation ): void {
		$GLOBALS['product'] = $this->product( $id, $type, $parent_id );

		$ids = $this->printed_ids( $this->render_widget( array( 'display_mode' => $display_mode ) ) );

		$this->assertSame( array( $expected_product, $expected_variation ), $ids['wrapper'], 'wrapper ids' );
		$this->assertSame( array( $expected_product, $expected_variation ), $ids['form'], 'form ids' );
	}

	public function product_contexts(): array {
		$cases = array();

		foreach ( array( 'inline', 'modal' ) as $mode ) {
			$cases[ "$mode: simple product" ]   = array( $mode, 'simple', 55, 0, '55', '0' );
			$cases[ "$mode: variable product" ] = array( $mode, 'variable', 60, 0, '60', '0' );
			// A variation is reported as its parent product + its own id.
			$cases[ "$mode: variation" ]       = array( $mode, 'variation', 61, 60, '60', '61' );
			$cases[ "$mode: grouped product" ] = array( $mode, 'grouped', 70, 0, '70', '0' );
		}

		return $cases;
	}

	public function test_the_form_is_printed_once_per_widget(): void {
		$GLOBALS['product'] = $this->product( 55, 'simple' );

		foreach ( array( 'inline', 'modal' ) as $mode ) {
			$html = $this->render_widget( array( 'display_mode' => $mode ) );

			$this->assertSame( 1, substr_count( $html, '<form class="storedash-enquiry-form-fields"' ), $mode );
		}
	}

	public function test_modal_mode_wraps_the_form_in_a_modal_opened_by_the_trigger(): void {
		$GLOBALS['product'] = $this->product( 55, 'simple' );

		$html = $this->render_widget( array( 'display_mode' => 'modal' ) );

		$this->assertStringContainsString( '<button type="button" class="storedash-enquiry-trigger" data-target="storedash-enquiry-abc1234">', $html );
		$this->assertStringContainsString( '<div id="storedash-enquiry-abc1234" class="storedash-enquiry-modal" style="display:none;">', $html );

		$inline = $this->render_widget( array( 'display_mode' => 'inline' ) );

		$this->assertStringNotContainsString( 'storedash-enquiry-trigger', $inline );
		$this->assertStringNotContainsString( 'storedash-enquiry-modal', $inline );
	}

	// --------------------------------------------------------- nothing shown.

	public function test_nothing_is_printed_off_a_product_page(): void {
		$GLOBALS['product']                 = $this->product( 55, 'simple' );
		$GLOBALS['__enquiry']['is_product'] = false;

		$this->assertSame( '', $this->render_widget() );
	}

	public function test_nothing_is_printed_without_a_product(): void {
		$GLOBALS['product'] = null;

		$this->assertSame( '', $this->render_widget() );
	}

	// ----------------------------------------------------------- form fields.

	public function test_the_form_carries_no_unused_nonce_field(): void {
		$GLOBALS['product'] = $this->product( 55, 'simple' );

		foreach ( array( 'inline', 'modal' ) as $mode ) {
			$html = $this->render_widget( array( 'display_mode' => $mode ) );

			$this->assertStringNotContainsString( 'storedash_enquiry_nonce', $html, $mode );
			$this->assertStringNotContainsString( '_wp_http_referer', $html, $mode );
			$this->assertStringNotContainsString( 'nonce', $html, $mode );
		}
	}

	public function test_the_form_still_carries_everything_the_script_reads(): void {
		$GLOBALS['product'] = $this->product( 55, 'simple' );

		$html  = $this->render_widget();
		$stamp = Enquiry_Handler::form_stamp();

		$this->assertStringContainsString( 'data-success-message="Thank you!"', $html );
		$this->assertStringContainsString( 'data-submitting-text="Sending..."', $html );
		$this->assertStringContainsString( 'name="customer_name"', $html );
		$this->assertStringContainsString( 'name="customer_email"', $html );
		$this->assertStringContainsString( 'name="message"', $html );
		$this->assertStringContainsString( 'name="website"', $html );
		$this->assertStringContainsString( '<input type="hidden" name="_ts" value="' . $stamp['ts'] . '" />', $html );
		$this->assertStringContainsString( '<input type="hidden" name="_tsh" value="' . $stamp['hash'] . '" />', $html );
	}

	// ------------------------------------------------------------ plan gate.

	public function test_a_store_without_the_enquiries_plan_shows_shoppers_nothing(): void {
		Enquiry_Test_Env::set_config( array( 'entitled' => false ) );
		$GLOBALS['product'] = $this->product( 55, 'simple' );

		$this->assertSame( '', $this->render_widget() );
	}

	public function test_the_editor_notice_spells_the_brand_storedash(): void {
		Enquiry_Test_Env::set_config( array( 'entitled' => false ) );
		$GLOBALS['product']      = $this->product( 55, 'simple' );
		$this->editor->edit_mode = true;

		$this->assertSame(
			'<div class="storedash-enquiry-unavailable">Product enquiries are not included in your current Storedash plan, so this form is hidden on your store.</div>',
			$this->render_widget()
		);
	}

	public function test_the_widget_keeps_its_registered_name_and_asset_handles(): void {
		$widget = new Product_Enquiry_Widget_Test_Double();

		$this->assertSame( 'storedash_product_enquiry', $widget->get_name() );
		$this->assertSame( array( 'storedash-enquiry-widget' ), $widget->get_script_depends() );
		$this->assertSame( array( 'storedash-enquiry-widget' ), $widget->get_style_depends() );
	}
}
