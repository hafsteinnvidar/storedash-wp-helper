<?php
/**
 * Unit tests for StoreDash\Products\Video_Embeds.
 *
 * The WooCommerce hooks and wp_kses() pass are WordPress glue verified on a
 * live store; this test pins the pure logic: which iframe srcs are trusted and
 * that untrusted iframes are removed.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Products\Video_Embeds;

require_once __DIR__ . '/../../inc/Products/Video_Embeds.php';

if ( ! function_exists( 'wp_parse_url' ) ) {
	// Same signature as WordPress (and as every other suite's stub): when this
	// file loads first, a caller asking for one component must get that
	// component, not the whole array.
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
	}
}

/**
 * @covers \StoreDash\Products\Video_Embeds
 */
class Video_EmbedsTest extends TestCase {

	public function test_allows_youtube_and_vimeo_embed_urls(): void {
		$this->assertTrue( Video_Embeds::is_allowed_video_src( 'https://www.youtube-nocookie.com/embed/xJpJ7nLGKk0?rel=1' ) );
		$this->assertTrue( Video_Embeds::is_allowed_video_src( 'https://www.youtube.com/embed/xJpJ7nLGKk0' ) );
		$this->assertTrue( Video_Embeds::is_allowed_video_src( 'https://youtube.com/embed/xJpJ7nLGKk0' ) );
		$this->assertTrue( Video_Embeds::is_allowed_video_src( 'https://player.vimeo.com/video/76979871' ) );
	}

	public function test_rejects_other_hosts_schemes_and_paths(): void {
		$this->assertFalse( Video_Embeds::is_allowed_video_src( 'http://www.youtube.com/embed/xJpJ7nLGKk0' ) );
		$this->assertFalse( Video_Embeds::is_allowed_video_src( '//www.youtube.com/embed/xJpJ7nLGKk0' ) );
		$this->assertFalse( Video_Embeds::is_allowed_video_src( 'https://evil.com/embed/x' ) );
		$this->assertFalse( Video_Embeds::is_allowed_video_src( 'https://www.youtube.com.evil.com/embed/x' ) );
		$this->assertFalse( Video_Embeds::is_allowed_video_src( 'https://www.youtube.com/watch?v=xJpJ7nLGKk0' ) );
		$this->assertFalse( Video_Embeds::is_allowed_video_src( 'javascript:alert(1)' ) );
		$this->assertFalse( Video_Embeds::is_allowed_video_src( '' ) );
	}

	public function test_keeps_trusted_iframe_untouched(): void {
		$html = '<p>d</p><div data-youtube-video=""><iframe width="640" height="360" allowfullscreen="true" src="https://www.youtube-nocookie.com/embed/xJpJ7nLGKk0?rel=1&amp;start=5"></iframe></div>';

		$this->assertSame( $html, Video_Embeds::keep_allowed_iframes( $html ) );
	}

	public function test_removes_untrusted_iframes_and_keeps_the_rest(): void {
		$html = '<p>a</p><iframe src="https://evil.com/embed/x"></iframe><p>b</p><iframe width="1"></iframe><iframe src="https://evil.com/x">';

		$this->assertSame( '<p>a</p><p>b</p>', Video_Embeds::keep_allowed_iframes( $html ) );
	}

	public function test_mixed_iframes_only_drop_the_untrusted_one(): void {
		$good = '<iframe src="https://player.vimeo.com/video/1"></iframe>';
		$html = $good . '<IFRAME SRC=\'https://evil.com/embed/x\'></IFRAME>';

		$this->assertSame( $good, Video_Embeds::keep_allowed_iframes( $html ) );
	}

	// ---- The src is read from the tag's own attributes, in order ----------------
	//
	// keep_allowed_iframes() runs on wp_kses() output. WordPress before 7.0 keeps
	// the author's quote style and copies other attributes' values as written;
	// 7.0+ re-quotes everything with double quotes and entity-encodes quotes.
	// Both shapes are covered below.

	/**
	 * @dataProvider trusted_embeds
	 */
	public function test_trusted_embed_is_kept_byte_for_byte( string $iframe ): void {
		$this->assertSame( $iframe, Video_Embeds::keep_allowed_iframes( $iframe ) );

		// Also inside surrounding markup, next to an untrusted iframe.
		$html = '<p>before</p><div data-youtube-video="">' . $iframe . '</div><iframe src="https://evil.example/x"></iframe><p>after</p>';
		$this->assertSame(
			'<p>before</p><div data-youtube-video="">' . $iframe . '</div><p>after</p>',
			Video_Embeds::keep_allowed_iframes( $html )
		);
	}

	public function trusted_embeds(): array {
		return array(
			'editor youtube embed'                       => array( '<iframe width="640" height="360" allowfullscreen="true" src="https://www.youtube-nocookie.com/embed/xJpJ7nLGKk0?rel=1&amp;start=5"></iframe>' ),
			'youtube share code'                         => array( '<iframe width="560" height="315" src="https://www.youtube.com/embed/xJpJ7nLGKk0?si=AbC_d-9" title="YouTube video player" frameborder="0" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share" referrerpolicy="strict-origin-when-cross-origin" allowfullscreen></iframe>' ),
			'vimeo share code'                           => array( '<iframe src="https://player.vimeo.com/video/76979871?h=8272103f6e&amp;badge=0&amp;autopause=0" width="640" height="360" frameborder="0" allow="autoplay; fullscreen; picture-in-picture" allowfullscreen></iframe>' ),
			'vimeo share code with title'                => array( '<iframe title="vimeo-player" src="https://player.vimeo.com/video/76979871?h=8272103f6e" width="640" height="360" frameborder="0" referrerpolicy="strict-origin-when-cross-origin" allow="autoplay; fullscreen; picture-in-picture; clipboard-write; encrypted-media; web-share" allowfullscreen></iframe>' ),
			'src as the last attribute'                  => array( '<iframe loading="lazy" title="Video" allowfullscreen src="https://www.youtube.com/embed/xJpJ7nLGKk0"></iframe>' ),
			'src as the only attribute'                  => array( '<iframe src="https://player.vimeo.com/video/1"></iframe>' ),
			'youtube.com without www'                    => array( '<iframe src="https://youtube.com/embed/xJpJ7nLGKk0"></iframe>' ),
			'youtube-nocookie.com without www'           => array( '<iframe src="https://youtube-nocookie.com/embed/xJpJ7nLGKk0"></iframe>' ),
			'single-quoted src (WP < 7.0)'               => array( "<iframe width=\"640\" src='https://www.youtube.com/embed/xJpJ7nLGKk0?rel=0&amp;start=5' allowfullscreen></iframe>" ),
			'single-quoted src and apostrophe in title'  => array( "<iframe src='https://player.vimeo.com/video/1?h=a&amp;b=2' title=\"it's\"></iframe>" ),
			'quotes in title as entities (WP 7.0+)'      => array( '<iframe src="https://player.vimeo.com/video/1?h=a&amp;b=2" title="it&apos;s a &quot;demo&quot;"></iframe>' ),
			'numeric entity in query string'             => array( '<iframe src="https://www.youtube.com/embed/xJpJ7nLGKk0?rel=0&#038;start=5"></iframe>' ),
			'uppercase tag and attribute (WP < 7.0)'     => array( '<IFRAME SRC="https://www.youtube.com/embed/xJpJ7nLGKk0"></IFRAME>' ),
			'uppercase tag, lowercase attribute (7.0+)'  => array( '<IFRAME src="https://www.youtube.com/embed/xJpJ7nLGKk0"></IFRAME>' ),
			'attributes on separate lines'               => array( "<iframe\n\twidth=\"560\"\n\tsrc=\"https://www.youtube.com/embed/xJpJ7nLGKk0\"\n></iframe>" ),
			'spaces around the equals sign'              => array( '<iframe width = "560" src = "https://www.youtube.com/embed/xJpJ7nLGKk0"></iframe>' ),
			'iframe with fallback content'               => array( '<iframe src="https://www.youtube.com/embed/xJpJ7nLGKk0">Your browser does not support iframes.</iframe>' ),
			// The same duplicate handling as browsers: the first src is the one that loads.
			'duplicate src, trusted one first (WP < 7.0)' => array( '<iframe SRC="https://www.youtube.com/embed/xJpJ7nLGKk0" src="https://evil.example/"></iframe>' ),
			// Text in another attribute that looks like a src does not decide anything.
			'title that mentions a trusted src'          => array( '<iframe title="set src=\'https://www.youtube.com/embed/xJpJ7nLGKk0\' on it" src="https://www.youtube.com/embed/xJpJ7nLGKk0"></iframe>' ),
			'title that mentions another src'            => array( '<iframe title="not src=\'https://evil.example/p\' here" src="https://www.youtube.com/embed/xJpJ7nLGKk0"></iframe>' ),
			'allow that mentions another src'            => array( "<iframe allow='autoplay src=\"https://evil.example/p\"' src=\"https://player.vimeo.com/video/1\"></iframe>" ),
		);
	}

	public function test_self_closing_iframes_without_an_end_tag(): void {
		$trusted = '<iframe src="https://www.youtube.com/embed/xJpJ7nLGKk0" />';

		$this->assertSame( $trusted, Video_Embeds::keep_allowed_iframes( $trusted ) );
		$this->assertSame(
			'<p>a</p>' . $trusted . '<p>b</p>',
			Video_Embeds::keep_allowed_iframes( '<p>a</p>' . $trusted . '<p>b</p><iframe title="v src=\'https://www.youtube.com/embed/x\'" src="https://evil.example/p" />' )
		);
	}

	/**
	 * @dataProvider untrusted_iframes
	 */
	public function test_untrusted_iframe_is_removed( string $iframe ): void {
		$this->assertSame( '', Video_Embeds::keep_allowed_iframes( $iframe ) );
		$this->assertSame( '<p>a</p><p>b</p>', Video_Embeds::keep_allowed_iframes( '<p>a</p>' . $iframe . '<p>b</p>' ) );
	}

	public function untrusted_iframes(): array {
		return array(
			// PHP reads `evil.example\` as a login name and youtube as the host;
			// a browser reads `\` as `/` and loads evil.example.
			'backslash before @ hides the real host'  => array( '<iframe src="https://evil.example\\@www.youtube.com/embed/x"></iframe>' ),
			'login part before a trusted host'        => array( '<iframe src="https://user:pass@www.youtube.com/embed/x"></iframe>' ),
			'backslash in the path'                   => array( '<iframe src="https://www.youtube.com/embed/x\\..\\y"></iframe>' ),
			// A trusted URL that only appears inside another attribute's value.
			'decoy src in a double-quoted title'      => array( '<iframe title="v src=\'https://www.youtube.com/embed/x\'" src="https://evil.example/p"></iframe>' ),
			'decoy src in a single-quoted title'      => array( "<iframe title='v src=\"https://www.youtube.com/embed/x\"' src=\"https://evil.example/p\"></iframe>" ),
			'decoy src in a double-quoted allow'      => array( '<iframe allow="x src=\'https://player.vimeo.com/video/1\'" src="https://evil.example/p"></iframe>' ),
			'decoy src in a single-quoted allow'      => array( "<iframe allow='x src=\"https://www.youtube.com/embed/x\"' src=\"https://evil.example/p\"></iframe>" ),
			'decoy src after the real one'            => array( '<iframe src="https://evil.example/p" title="v src=\'https://www.youtube.com/embed/x\'"></iframe>' ),
			'decoy src, real src single-quoted'       => array( "<iframe title=\"v src='https://www.youtube.com/embed/x'\" src='https://evil.example/p'></iframe>" ),
			'decoy src, no real src'                  => array( '<iframe title="v src=\'https://www.youtube.com/embed/x\'"></iframe>' ),
			'decoy src as entities (WP 7.0+)'         => array( '<iframe title="v src=&apos;https://www.youtube.com/embed/x&apos;" src="https://evil.example/p"></iframe>' ),
			// A trusted URL that only appears in the iframe's content.
			'decoy src in the content'                => array( '<iframe width="1"> src="https://www.youtube.com/embed/x"</iframe>' ),
			'decoy src in the content, no attributes' => array( '<iframe>b" src="https://www.youtube.com/embed/x"&gt;</iframe>' ),
			// Duplicates: the first src is the one a browser loads.
			'untrusted src before a trusted one'      => array( '<iframe src="https://evil.example/p" src="https://www.youtube.com/embed/x"></iframe>' ),
			'untrusted SRC before a trusted src'      => array( '<iframe SRC="https://evil.example/p" src="https://www.youtube.com/embed/x"></iframe>' ),
			'empty src before a trusted one'          => array( '<iframe src="" src="https://www.youtube.com/embed/x"></iframe>' ),
			// Not a src attribute.
			'data-src only'                           => array( '<iframe data-src="https://www.youtube.com/embed/x"></iframe>' ),
			'srcdoc only'                             => array( '<iframe srcdoc="https://www.youtube.com/embed/x"></iframe>' ),
			// No usable src.
			'no attributes'                           => array( '<iframe></iframe>' ),
			'valueless src'                           => array( '<iframe src></iframe>' ),
			'valueless src before a trusted one'      => array( '<iframe src allowfullscreen src="https://www.youtube.com/embed/x"></iframe>' ),
			'empty src'                               => array( '<iframe src=""></iframe>' ),
			'unquoted src'                            => array( '<iframe src=https://www.youtube.com/embed/x></iframe>' ),
			'src value spanning lines'                => array( "<iframe src=\"https://www.youtube.com/embed/x\n\"></iframe>" ),
			'unterminated src quote'                  => array( '<iframe src="https://www.youtube.com/embed/x></iframe>' ),
			'unterminated quote after a trusted src'  => array( '<iframe src="https://www.youtube.com/embed/x" title="oops></iframe>' ),
			'unterminated quote before a trusted src' => array( "<iframe title='oops src=\"https://www.youtube.com/embed/x\"></iframe>" ),
			// Untrusted targets.
			'other host'                              => array( '<iframe src="https://evil.example/embed/x" title="YouTube video player" allowfullscreen></iframe>' ),
			'http youtube'                            => array( '<iframe src="http://www.youtube.com/embed/x"></iframe>' ),
			'protocol-relative youtube'               => array( '<iframe src="//www.youtube.com/embed/x"></iframe>' ),
			'youtube watch page'                      => array( '<iframe src="https://www.youtube.com/watch?v=x"></iframe>' ),
			'lookalike host'                          => array( '<iframe src="https://www.youtube.com.evil.example/embed/x"></iframe>' ),
			'entity-encoded other host'               => array( '<iframe src="https&#58;//evil.example/embed/x"></iframe>' ),
		);
	}
}
