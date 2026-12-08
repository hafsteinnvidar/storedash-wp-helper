<?php
/**
 * Classic-store claim form (My Account): opening the emailed link never claims;
 * the logged-in page shows a nonce-protected POST form naming the account the
 * orders will join; the login form keeps the token through WooCommerce's login.
 *
 * @package StoreDash\Tests\Credit
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Credit\Checkout\Claim_Form;
use StoreDash\Credit\Engine\Claim_Service;

require_once __DIR__ . '/credit-engine-stubs.php';
require_once __DIR__ . '/../../inc/Credit/Engine/Claim_Service.php';
require_once __DIR__ . '/../../inc/Credit/Controllers/Credit_Claim_Controller.php';
require_once __DIR__ . '/../../inc/Credit/Checkout/Claim_Form.php';

// Guarded: whichever stub file loads first wins; assertions only rely on
// esc_* passing plain text through and the nonce field carrying its name.
if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}
if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}
if ( ! function_exists( 'esc_url' ) ) {
	// Same as tests/Seo/seo-stubs.php: other suites rely on unsafe schemes being dropped.
	function esc_url( $url ) {
		$url = trim( (string) $url );
		if ( ! preg_match( '#^https?://#i', $url ) ) {
			return '';
		}
		return htmlspecialchars( $url, ENT_QUOTES, 'UTF-8' );
	}
}
if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( $text, $domain = 'default' ) {
		return esc_html( $text );
	}
}
if ( ! function_exists( 'esc_html_e' ) ) {
	function esc_html_e( $text, $domain = 'default' ) {
		echo esc_html( $text ); // phpcs:ignore
	}
}
if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( $value ) {
		return $value;
	}
}
if ( ! function_exists( 'wp_nonce_field' ) ) {
	function wp_nonce_field( $action = -1, $name = '_wpnonce', $referer = true, $display = true ) {
		echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="nonce" />'; // phpcs:ignore
	}
}
if ( ! function_exists( 'add_query_arg' ) ) {
	function add_query_arg( $key, $value, $url = '' ) {
		return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . $key . '=' . $value;
	}
}

/** Claim service whose setting is pinned (no Earn_Handler needed). */
class Claim_Form_Test_Service extends Claim_Service {
	public $enabled = true;
	public function __construct() {}
	public function claim_enabled(): bool {
		return $this->enabled;
	}
}

/** Claim_Form with the WordPress seams pinned. */
class Claim_Form_Test_Form extends Claim_Form {
	protected function account_email(): string {
		return 'anna@example.com';
	}
	protected function account_page_url(): string {
		return 'https://shop.example/my-account/';
	}
}

/**
 * @covers \StoreDash\Credit\Checkout\Claim_Form
 */
class Claim_FormTest extends TestCase {

	/** @var Claim_Form_Test_Service */
	private $service;
	/** @var Claim_Form_Test_Form */
	private $form;

	protected function setUp(): void {
		$this->service = new Claim_Form_Test_Service();
		$this->form    = new Claim_Form_Test_Form( $this->service );
	}

	protected function tearDown(): void {
		unset( $_GET[ Claim_Service::LINK_PARAM ] );
	}

	private function output( string $method ): string {
		ob_start();
		$this->form->$method();
		return (string) ob_get_clean();
	}

	public function test_clean_token_accepts_only_64_hex_characters(): void {
		$raw = str_repeat( 'ab', 32 );
		$this->assertSame( $raw, Claim_Form::clean_token( $raw ) );
		$this->assertSame( $raw, Claim_Form::clean_token( ' ' . strtoupper( $raw ) . ' ' ) );
		$this->assertSame( '', Claim_Form::clean_token( substr( $raw, 1 ) ) );
		$this->assertSame( '', Claim_Form::clean_token( str_repeat( 'zz', 32 ) ) );
		$this->assertSame( '', Claim_Form::clean_token( array( $raw ) ) );
		$this->assertSame( '', Claim_Form::clean_token( $raw . '"><script>' ) );
	}

	public function test_no_form_without_a_link_token_or_with_the_setting_off(): void {
		$this->assertSame( '', $this->output( 'render' ), 'plain My Account visit' );

		$_GET[ Claim_Service::LINK_PARAM ] = 'not-a-token';
		$this->assertSame( '', $this->output( 'render' ), 'malformed token' );

		$_GET[ Claim_Service::LINK_PARAM ] = str_repeat( 'ab', 32 );
		$this->service->enabled            = false;
		$this->assertSame( '', $this->output( 'render' ), 'claim switched off' );
		$this->assertSame( '', $this->output( 'render_login_hint' ) );
	}

	public function test_link_shows_a_post_form_naming_the_account(): void {
		$raw                               = str_repeat( 'ab', 32 );
		$_GET[ Claim_Service::LINK_PARAM ] = $raw;

		$html = $this->output( 'render' );

		$this->assertStringContainsString( '<form method="post"', $html );
		$this->assertStringContainsString( 'name="token" value="' . $raw . '"', $html );
		$this->assertStringContainsString( 'name="' . Claim_Form::NONCE_FIELD . '"', $html );
		$this->assertStringContainsString( 'name="' . Claim_Form::SUBMIT_FIELD . '"', $html );
		$this->assertStringContainsString( '<strong>anna@example.com</strong>', $html, 'the shopper sees which account the orders join' );
	}

	public function test_login_form_keeps_the_token_through_login(): void {
		$this->assertSame( '', $this->output( 'keep_token_through_login' ), 'no token, no redirect field' );

		$raw                               = str_repeat( 'ab', 32 );
		$_GET[ Claim_Service::LINK_PARAM ] = $raw;

		$this->assertSame(
			'<input type="hidden" name="redirect" value="https://shop.example/my-account/?credit_claim_token=' . $raw . '" />',
			$this->output( 'keep_token_through_login' )
		);
		$this->assertStringContainsString( 'Log in', $this->output( 'render_login_hint' ) );
	}
}
