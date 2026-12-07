<?php
/**
 * Who registers the enquiry widget's script, and what it is told.
 *
 * `Enquiry_Placement` is always loaded and registers the
 * `storedash-enquiry-widget` style + script (and the `storedashEnquiry`
 * object the script reads) on `wp_enqueue_scripts` priority 5, with or
 * without Elementor.
 *
 * `Widgets_Manager` only exists on Elementor sites. It used to register the
 * same handles again at priority 10 and call `wp_localize_script()` a second
 * time. WordPress ignores a second registration but APPENDS a second
 * `var storedashEnquiry = …;`, and the later statement wins — so on every
 * Elementor store the form used an older set of strings, including an error
 * that demanded "at least 10 characters" for a rule that no longer exists.
 *
 * The object must be printed exactly once, identically on both kinds of
 * site, under the same global name.
 *
 * @package StoreDash\Tests\Widgets
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Services\Enquiry\Enquiry_Placement;
use StoreDash\Widgets\Widgets_Manager;

require_once __DIR__ . '/widget-stubs.php';

class Enquiry_Widget_Asset_RegistrationTest extends TestCase {

	const HANDLE = 'storedash-enquiry-widget';

	protected function setUp(): void {
		Enquiry_Test_Env::reset();
	}

	protected function tearDown(): void {
		Enquiry_Test_Env::restore();
	}

	/**
	 * Load a front-end page up to and including `wp_enqueue_scripts`.
	 *
	 * @param bool $with_elementor Whether Elementor is active (which is what
	 *                             makes the plugin load Widgets_Manager).
	 */
	private function load_page( bool $with_elementor ): void {
		Enquiry_Test_Env::reset();

		new Enquiry_Placement();

		if ( $with_elementor ) {
			new Widgets_Manager();
		}

		Enquiry_Test_Env::do_action( 'wp_enqueue_scripts' );
	}

	public function sites(): array {
		return array(
			'without Elementor' => array( false ),
			'with Elementor'    => array( true ),
		);
	}

	/**
	 * @dataProvider sites
	 */
	public function test_the_style_and_script_are_registered_exactly_once( bool $with_elementor ): void {
		$this->load_page( $with_elementor );

		$this->assertSame(
			array(
				'src'  => STOREDASH_URL . 'assets/css/enquiry-widget.css',
				'ver'  => STOREDASH_VERSION,
				'args' => null,
				'data' => array(),
			),
			$GLOBALS['__enquiry']['assets']['styles'][ self::HANDLE ]
		);

		$script = $GLOBALS['__enquiry']['assets']['scripts'][ self::HANDLE ];

		$this->assertSame( STOREDASH_URL . 'assets/js/enquiry-widget.js', $script['src'] );
		$this->assertSame( STOREDASH_VERSION, $script['ver'] );
		$this->assertTrue( $script['args'], 'the script loads in the footer' );

		$attempts = array_count_values(
			array_map(
				static function ( $call ) {
					return $call[0] . ':' . $call[1];
				},
				$GLOBALS['__enquiry']['register_calls']
			)
		);

		$this->assertSame( 1, $attempts[ 'styles:' . self::HANDLE ] );
		$this->assertSame( 1, $attempts[ 'scripts:' . self::HANDLE ] );
	}

	/**
	 * @dataProvider sites
	 */
	public function test_the_script_data_is_printed_exactly_once_as_storedashEnquiry( bool $with_elementor ): void {
		$this->load_page( $with_elementor );

		$printed = Enquiry_Test_Env::localized( self::HANDLE );

		$this->assertCount( 1, $printed, 'one `var storedashEnquiry = …;` statement, not two' );
		$this->assertSame( 'storedashEnquiry', $printed[0]['object'] );
	}

	/**
	 * @dataProvider sites
	 */
	public function test_the_script_is_told_the_ajax_url_the_nonce_and_the_current_strings( bool $with_elementor ): void {
		$this->load_page( $with_elementor );

		$printed = Enquiry_Test_Env::localized( self::HANDLE );
		$data    = end( $printed )['value'];

		$this->assertSame(
			array(
				'ajax_url' => 'https://shop.test/wp-admin/admin-ajax.php',
				'nonce'    => 'nonce-storedash_enquiry_submit',
				'strings'  => array(
					'error_general' => 'An error occurred. Please try again.',
					'error_email'   => 'Please enter a valid email address.',
					'error_name'    => 'Please enter your name.',
					// The only rule is "not blank" — client and server alike.
					'error_message' => 'Please enter a message.',
					// Fallbacks for an Elementor widget whose own
					// "submitting" / "success" texts were left empty.
					'submitting'    => 'Sending...',
					'success'       => 'Thank you! Your enquiry has been submitted.',
				),
			),
			$data
		);
	}

	public function test_an_elementor_site_gets_exactly_what_every_other_site_gets(): void {
		$this->load_page( false );
		$without = $GLOBALS['__enquiry']['assets'];

		$this->load_page( true );
		$with = $GLOBALS['__enquiry']['assets'];

		$this->assertSame( $without, $with );
	}

	public function test_every_string_the_widget_script_reads_is_provided(): void {
		$this->load_page( true );

		$printed = Enquiry_Test_Env::localized( self::HANDLE );
		$strings = end( $printed )['value']['strings'];

		$js = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/js/enquiry-widget.js' );

		$this->assertGreaterThan( 0, preg_match_all( '/storedashEnquiry\.strings\.([a-z_]+)/', $js, $matches ) );

		foreach ( array_unique( $matches[1] ) as $key ) {
			$this->assertArrayHasKey( $key, $strings, "the script reads strings.$key" );
			$this->assertNotSame( '', $strings[ $key ] );
		}
	}

	public function test_widgets_manager_only_registers_the_elementor_widgets(): void {
		Enquiry_Test_Env::reset();

		new Widgets_Manager();

		$this->assertSame(
			array( 'elementor/widgets/register' ),
			array_column( $GLOBALS['__enquiry']['hooks'], 0 )
		);
	}
}
