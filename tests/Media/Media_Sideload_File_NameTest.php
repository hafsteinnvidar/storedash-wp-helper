<?php
/**
 * File name the media controller sideloads a downloaded image under
 * (POST storedash/v1/media/upload-from-url).
 *
 * WordPress refuses a sideload whose NAME has no known extension ("Sorry, you
 * are not allowed to upload this file type") — it maps the type from the name
 * and only then checks the bytes. An image whose URL file name has no extension
 * (".../summer-sale-a1b2c3") must therefore be given the extension of what the
 * downloaded bytes really are. The extension comes from WordPress's own sniff
 * of the file itself — never from the URL or a response header — and only when
 * the bytes are an image of an allowed type; anything else keeps its name and
 * is refused by WordPress exactly as before.
 *
 * Every test runs in its own PHP process: the fixture defines global
 * WordPress doubles that must not leak into other suites.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

/**
 * @covers StoreDash_API_Media
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class Media_Sideload_File_NameTest extends TestCase {

	// Smallest valid images of each type (1x1 pixel).
	const PNG  = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';
	const GIF  = 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';
	const JPEG = '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=';

	/**
	 * Temp files created by a test.
	 *
	 * @var string[]
	 */
	private $files = array();

	protected function setUp(): void {
		require_once __DIR__ . '/fixtures/media-stubs.php';
		require_once __DIR__ . '/../../inc/api/media.php';

		$GLOBALS['sd_test_image_mime_calls'] = array();
		unset( $GLOBALS['sd_test_allowed_mimes'] );
	}

	protected function tearDown(): void {
		foreach ( $this->files as $file ) {
			if ( file_exists( $file ) ) {
				unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
	}

	/**
	 * A downloaded temp file holding $bytes; named like download_url() names it.
	 */
	private function downloaded( string $bytes, string $suffix = '.tmp' ): string {
		$file = tempnam( sys_get_temp_dir(), 'sdmedia' );
		$path = $file . $suffix;
		rename( $file, $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		file_put_contents( $path, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->files[] = $path;
		return $path;
	}

	private function file_name( string $url, string $tmp ): string {
		$controller = new StoreDash_API_Media();
		$method     = new ReflectionMethod( $controller, 'sideload_file_name' );
		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}
		return $method->invoke( $controller, $url, $tmp );
	}

	public function extensionless_image_urls(): array {
		return array(
			'jpeg bytes'                 => array( self::JPEG, 'https://files.example.com/media/summer-sale-a1b2c3', 'summer-sale-a1b2c3.jpg' ),
			'png bytes'                  => array( self::PNG, 'https://files.example.com/media/summer-sale-a1b2c3', 'summer-sale-a1b2c3.png' ),
			'gif bytes'                  => array( self::GIF, 'https://files.example.com/media/summer-sale-a1b2c3', 'summer-sale-a1b2c3.gif' ),
			'signed URL with a query'    => array( self::PNG, 'https://files.example.com/object/sign/bucket/summer-sale-a1b2c3?token=abc.def.ghi', 'summer-sale-a1b2c3.png' ),
			'name that looks like a tag' => array( self::PNG, 'https://files.example.com/image-a1b2c3', 'image-a1b2c3.png' ),
		);
	}

	/**
	 * @dataProvider extensionless_image_urls
	 */
	public function test_extensionless_image_is_named_after_its_real_type( string $base64, string $url, string $expected ): void {
		$tmp = $this->downloaded( base64_decode( $base64 ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

		$this->assertSame( $expected, $this->file_name( $url, $tmp ) );
	}

	public function test_extension_comes_from_the_bytes_not_from_the_temp_file_name(): void {
		// download_url() names the temp file after the response Content-Type
		// header. A PNG served as "image/jpeg" must still be named .png.
		$tmp = $this->downloaded( base64_decode( self::PNG ), '.jpg' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

		$this->assertSame( 'summer-sale-a1b2c3.png', $this->file_name( 'https://files.example.com/summer-sale-a1b2c3', $tmp ) );
	}

	public function non_image_downloads(): array {
		return array(
			'html page'               => array( '<html><body>Sign in</body></html>', '.tmp' ),
			'html served as an image' => array( '<html><body>Sign in</body></html>', '.jpg' ),
			'php source'              => array( '<?php echo 1;', '.tmp' ),
			'empty file'              => array( '', '.tmp' ),
			'plain text'              => array( 'just some text', '.png' ),
		);
	}

	/**
	 * @dataProvider non_image_downloads
	 */
	public function test_extensionless_non_image_keeps_its_name_and_stays_refused( string $bytes, string $suffix ): void {
		$tmp = $this->downloaded( $bytes, $suffix );

		// No extension added → WordPress refuses the file type, as before.
		$this->assertSame( 'summer-sale-a1b2c3', $this->file_name( 'https://files.example.com/summer-sale-a1b2c3', $tmp ) );
	}

	public function test_image_type_the_site_does_not_allow_keeps_its_name(): void {
		$GLOBALS['sd_test_allowed_mimes'] = array( 'jpg|jpeg|jpe' => 'image/jpeg' );
		$tmp                              = $this->downloaded( base64_decode( self::PNG ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

		$this->assertSame( 'summer-sale-a1b2c3', $this->file_name( 'https://files.example.com/summer-sale-a1b2c3', $tmp ) );
	}

	public function urls_with_a_file_extension(): array {
		return array(
			'jpg'                         => array( 'https://shop.example.com/uploads/photo.jpg', 'photo.jpg' ),
			'upper-case extension'        => array( 'https://shop.example.com/uploads/PHOTO.JPG', 'PHOTO.JPG' ),
			'png with a query string'     => array( 'https://files.example.com/sign/summer-sale-a1b2c3.png?token=abc', 'summer-sale-a1b2c3.png' ),
			'extension that lies'         => array( 'https://shop.example.com/uploads/photo.gif', 'photo.gif' ),
			'unknown extension'           => array( 'https://shop.example.com/uploads/photo.final', 'photo.final' ),
			'script extension'            => array( 'https://shop.example.com/uploads/shell.php', 'shell.php' ),
			'dotted name, no known type'  => array( 'https://shop.example.com/uploads/v1.2', 'v1.2' ),
			'trailing dot'                => array( 'https://shop.example.com/uploads/photo.', 'photo.' ),
		);
	}

	/**
	 * @dataProvider urls_with_a_file_extension
	 */
	public function test_name_with_an_extension_is_used_exactly_as_before( string $url, string $expected ): void {
		// Real PNG bytes: any renaming of these names would show up here.
		$tmp = $this->downloaded( base64_decode( self::PNG ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

		$this->assertSame( $expected, $this->file_name( $url, $tmp ) );
		// …and the file is not even opened: WordPress checks it on sideload.
		$this->assertSame( array(), $GLOBALS['sd_test_image_mime_calls'] );
	}

	public function urls_without_a_file_name(): array {
		return array(
			'path is just a slash' => array( 'https://files.example.com/' ),
			'directory-style path' => array( 'https://files.example.com/?id=42' ),
		);
	}

	/**
	 * @dataProvider urls_without_a_file_name
	 */
	public function test_url_without_a_file_name_still_gets_a_generated_name( string $url ): void {
		// Unchanged: generated name + the extension of the temp file, which
		// download_url() named after the response type.
		$tmp = $this->downloaded( base64_decode( self::PNG ), '.png' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

		$this->assertMatchesRegularExpression( '/^image-\d+\.png$/', $this->file_name( $url, $tmp ) );
	}

	public function test_url_without_a_file_name_and_unknown_temp_type_gets_a_bare_generated_name(): void {
		$tmp = $this->downloaded( base64_decode( self::PNG ), '.tmp' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

		$this->assertMatchesRegularExpression( '/^image-\d+$/', $this->file_name( 'https://files.example.com/', $tmp ) );
	}
}
