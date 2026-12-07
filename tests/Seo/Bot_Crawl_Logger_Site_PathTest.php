<?php
/**
 * Bot_Crawl_Logger on WordPress installs that live in a sub-directory.
 *
 * The receiver rebuilds the crawled URL as `store_url + path`, so the path
 * the logger records must be relative to the store URL it sends
 * (get_site_url()). On a root install that is the request path as-is; on a
 * sub-directory install the directory must not be counted twice.
 *
 * Every test runs in its own PHP process: the fixture overrides
 * get_site_url(), which must not leak into the other suites.
 *
 * @package StoreDash\Tests\Seo
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Seo\Engine\Bot_Crawl_Logger;

/**
 * @covers \StoreDash\Seo\Engine\Bot_Crawl_Logger
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class Bot_Crawl_Logger_Site_PathTest extends TestCase {

	const GPTBOT = 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; GPTBot/1.4; +https://openai.com/gptbot';

	/** @var mixed */
	private $store_value = false;
	/** @var array */
	private $sent = array();
	/** @var bool Sender result. */
	private $send_ok = true;

	protected function setUp(): void {
		// Order matters: the site-URL override must win over the shared stub.
		require_once __DIR__ . '/fixtures/bot-crawl-site-url-stubs.php';
		require_once __DIR__ . '/seo-stubs.php';

		$GLOBALS['__seo_site_url']   = 'https://shop.test';
		$GLOBALS['__seo_transients'] = array();
		$GLOBALS['__seo_is_404']     = false;
		$GLOBALS['__seo_options']    = array(
			'woodash_store_id'       => '1105',
			'woodash_webhook_secret' => 'top-secret',
		);
		$this->store_value           = false;
		$this->sent                  = array();
		$this->send_ok               = true;
		unset( $_SERVER['HTTP_USER_AGENT'], $_SERVER['REQUEST_URI'] );
	}

	private function logger(): Bot_Crawl_Logger {
		$self = $this;
		return new Bot_Crawl_Logger(
			function ( $op, $value = null ) use ( $self ) {
				if ( 'get' === $op ) {
					return $self->store_value;
				}
				$self->store_value = 'set' === $op ? $value : false;
				return true;
			},
			function ( $to, $body, $headers ) use ( $self ) {
				$self->sent[] = json_decode( $body, true );
				return $self->send_ok;
			},
			static function () {
				return 'https://webhooks.storedash.io/seo';
			},
			static function () {
				return array();
			}
		);
	}

	/**
	 * A bot requests $request_uri; returns the URLs the receiver rebuilds
	 * from the flushed payload (`store_url + path`, exactly as it does).
	 */
	private function crawled_urls( string $request_uri ): array {
		$_SERVER['HTTP_USER_AGENT'] = self::GPTBOT;
		$_SERVER['REQUEST_URI']     = $request_uri;
		$logger                     = $this->logger();
		$logger->handle_request();
		$logger->flush();
		return $this->rebuilt_urls();
	}

	private function rebuilt_urls(): array {
		$urls = array();
		foreach ( $this->sent as $payload ) {
			foreach ( $payload['crawls'] as $row ) {
				$urls[] = rtrim( $payload['store_url'], '/' ) . $row['path'];
			}
		}
		return $urls;
	}

	public function test_root_install_sends_the_request_path_unchanged(): void {
		$this->assertSame( array( 'https://shop.test/product/a/' ), $this->crawled_urls( '/product/a/?utm=1' ) );
		$this->assertSame( 'https://shop.test', $this->sent[0]['store_url'] );
		$this->assertSame( '/product/a/', $this->sent[0]['crawls'][0]['path'] );
	}

	public function test_root_install_keeps_a_first_segment_that_only_looks_like_a_directory(): void {
		$this->assertSame( array( 'https://shop.test/shop/product/a/' ), $this->crawled_urls( '/shop/product/a/' ) );
		$this->assertSame( '/shop/product/a/', $this->sent[0]['crawls'][0]['path'] );
	}

	public function test_sub_directory_install_does_not_count_the_directory_twice(): void {
		$GLOBALS['__seo_site_url'] = 'https://shop.test/shop';
		$this->assertSame( array( 'https://shop.test/shop/product/a/' ), $this->crawled_urls( '/shop/product/a/?utm=1' ) );
		$this->assertSame( 'https://shop.test/shop', $this->sent[0]['store_url'], 'store_url itself is unchanged' );
	}

	public function test_sub_directory_install_front_page(): void {
		$GLOBALS['__seo_site_url'] = 'https://shop.test/shop';
		$this->assertSame( array( 'https://shop.test/shop/' ), $this->crawled_urls( '/shop/' ) );
	}

	public function test_sub_directory_install_front_page_without_trailing_slash(): void {
		$GLOBALS['__seo_site_url'] = 'https://shop.test/shop';
		$this->assertSame( array( 'https://shop.test/shop/' ), $this->crawled_urls( '/shop' ) );
	}

	public function test_nested_sub_directory_install(): void {
		$GLOBALS['__seo_site_url'] = 'https://shop.test/eu/shop/';
		$this->assertSame( array( 'https://shop.test/eu/shop/product/a/' ), $this->crawled_urls( '/eu/shop/product/a/' ) );
	}

	public function test_only_a_whole_directory_segment_is_removed(): void {
		$GLOBALS['__seo_site_url'] = 'https://shop.test/shop';
		$_SERVER['HTTP_USER_AGENT'] = self::GPTBOT;
		$_SERVER['REQUEST_URI']     = '/shopping/a/';
		$logger                     = $this->logger();
		$logger->handle_request();
		$logger->flush();
		$this->assertSame( '/shopping/a/', $this->sent[0]['crawls'][0]['path'] );
	}

	public function test_a_page_named_like_the_directory_loses_the_prefix_once(): void {
		$GLOBALS['__seo_site_url'] = 'https://shop.test/shop';
		$this->assertSame( array( 'https://shop.test/shop/shop/a/' ), $this->crawled_urls( '/shop/shop/a/' ) );
	}

	public function test_a_failed_flush_does_not_shorten_the_path_again_on_retry(): void {
		$GLOBALS['__seo_site_url'] = 'https://shop.test/shop';
		$this->send_ok             = false;
		$this->crawled_urls( '/shop/shop/a/' );
		$this->assertNotFalse( $this->store_value, 'failed rows are kept for the next flush' );

		$this->sent                  = array();
		$this->send_ok               = true;
		$GLOBALS['__seo_transients'] = array(); // Release the flush throttle.
		$this->logger()->flush();
		$this->assertSame( array( 'https://shop.test/shop/shop/a/' ), $this->rebuilt_urls() );
	}

	public function test_redirected_404_is_recorded_relative_to_the_site_path(): void {
		$GLOBALS['__seo_site_url']  = 'https://shop.test/shop';
		$GLOBALS['__seo_is_404']    = true;
		$_SERVER['HTTP_USER_AGENT'] = self::GPTBOT;
		$_SERVER['REQUEST_URI']     = '/shop/old-page/';
		$logger                     = $this->logger();
		$logger->handle_request();
		$logger->record_pending();
		$logger->flush();
		$this->assertSame( array( 'https://shop.test/shop/old-page/' ), $this->rebuilt_urls() );
	}

	public function test_path_outside_the_site_directory_is_left_untouched(): void {
		// WordPress in its own directory: pages are served from the parent.
		$GLOBALS['__seo_site_url']  = 'https://shop.test/wp';
		$_SERVER['HTTP_USER_AGENT'] = self::GPTBOT;
		$_SERVER['REQUEST_URI']     = '/product/a/';
		$logger                     = $this->logger();
		$logger->handle_request();
		$logger->flush();
		$this->assertSame( '/product/a/', $this->sent[0]['crawls'][0]['path'] );
	}

	/**
	 * @dataProvider base_path_cases
	 */
	public function test_strip_base_path( string $path, string $base_path, string $expected ): void {
		$this->assertSame( $expected, Bot_Crawl_Logger::strip_base_path( $path, $base_path ) );
	}

	public function base_path_cases(): array {
		return array(
			'root, empty base'       => array( '/product/a/', '', '/product/a/' ),
			'root, slash base'       => array( '/product/a/', '/', '/product/a/' ),
			'sub-directory'          => array( '/shop/product/a/', '/shop', '/product/a/' ),
			'base with slash'        => array( '/shop/product/a/', '/shop/', '/product/a/' ),
			'front page'             => array( '/shop/', '/shop', '/' ),
			'front page, no slash'   => array( '/shop', '/shop', '/' ),
			'look-alike segment'     => array( '/shopping/', '/shop', '/shopping/' ),
			'outside the directory'  => array( '/product/a/', '/wp', '/product/a/' ),
			'case is not folded'     => array( '/Shop/a/', '/shop', '/Shop/a/' ),
		);
	}
}
