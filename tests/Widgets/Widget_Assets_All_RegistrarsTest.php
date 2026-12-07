<?php
/**
 * The three widget scripts, on sites with and without Elementor.
 *
 * The Elementor widgets (back in stock, product enquiry, signup) name their
 * assets through get_script_depends() / get_style_depends(). The handles are
 * registered — and each script's data object localized — by three classes the
 * plugin loads on EVERY site: Waitlist_Placement, Enquiry_Placement and
 * Signup_Shortcode. Widgets_Manager, which exists only on Elementor sites,
 * must add nothing on top: a second wp_localize_script() prints a second
 * `var x = …;` and the later copy silently replaces the first.
 *
 * So for each handle, on both kinds of site: registered once, localized once,
 * under the same JS global name, with identical data.
 *
 * Runs in its own PHP process because it needs WordPress doubles inside the
 * waitlist and opt-in namespaces, which must not leak into those suites.
 *
 * @package StoreDash\Tests\Widgets
 */

use PHPUnit\Framework\TestCase;

class Widget_Assets_All_RegistrarsTest extends TestCase {

	/**
	 * Script handle => the JS global its data is printed under.
	 */
	const HANDLES = array(
		'storedash-waitlist-widget' => 'storedashWaitlist',
		'storedash-enquiry-widget'  => 'storedashEnquiry',
		'storedash-signup-widget'   => 'storedashSignup',
	);

	/**
	 * Load a front-end page up to and including `wp_enqueue_scripts`, and
	 * return what ended up registered.
	 *
	 * @param bool $with_elementor Whether Elementor is active (which is what
	 *                             makes the plugin load Widgets_Manager).
	 * @return array{assets:array,register_calls:array}
	 */
	private function load_page( bool $with_elementor ): array {
		Enquiry_Test_Env::reset();

		new \StoreDash\Services\Waitlist\Waitlist_Placement();
		new \StoreDash\Services\Enquiry\Enquiry_Placement();
		new \StoreDash\Services\Optin\Signup_Shortcode();

		if ( $with_elementor ) {
			new \StoreDash\Widgets\Widgets_Manager();
		}

		Enquiry_Test_Env::do_action( 'wp_enqueue_scripts' );

		return array(
			'assets'         => $GLOBALS['__enquiry']['assets'],
			'register_calls' => $GLOBALS['__enquiry']['register_calls'],
		);
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_each_widget_script_is_registered_and_localized_exactly_once_on_both_kinds_of_site(): void {
		require_once __DIR__ . '/widget-stubs.php';
		require_once __DIR__ . '/all-registrars-stubs.php';

		$pages = array(
			'without Elementor' => $this->load_page( false ),
			'with Elementor'    => $this->load_page( true ),
		);

		Enquiry_Test_Env::restore();

		foreach ( $pages as $site => $page ) {
			$attempts = array_count_values(
				array_map(
					static function ( $call ) {
						return $call[0] . ':' . $call[1];
					},
					$page['register_calls']
				)
			);

			foreach ( self::HANDLES as $handle => $object ) {
				$this->assertArrayHasKey( $handle, $page['assets']['styles'], "$site: $handle style is registered" );
				$this->assertArrayHasKey( $handle, $page['assets']['scripts'], "$site: $handle script is registered" );
				$this->assertSame( 1, $attempts[ 'styles:' . $handle ], "$site: $handle style registered once" );
				$this->assertSame( 1, $attempts[ 'scripts:' . $handle ], "$site: $handle script registered once" );

				$script = $page['assets']['scripts'][ $handle ];

				$this->assertTrue( $script['args'], "$site: $handle loads in the footer" );
				$this->assertCount( 1, $script['data'], "$site: $handle data is printed once" );
				$this->assertSame( $object, $script['data'][0]['object'], "$site: $handle data is printed as $object" );

				$data = $script['data'][0]['value'];

				$this->assertSame( 'https://shop.test/wp-admin/admin-ajax.php', $data['ajax_url'], "$site: $object.ajax_url" );
				$this->assertNotSame( '', $data['nonce'], "$site: $object.nonce" );
				$this->assertNotEmpty( $data['strings'], "$site: $object.strings" );
			}

			// Nothing else is registered behind the widgets' backs.
			$this->assertSame( array_keys( self::HANDLES ), array_keys( $page['assets']['scripts'] ), $site );
			$this->assertSame( array_keys( self::HANDLES ), array_keys( $page['assets']['styles'] ), $site );
		}

		$this->assertSame(
			$pages['without Elementor']['assets'],
			$pages['with Elementor']['assets'],
			'An Elementor site gets exactly what every other site gets.'
		);
	}
}
