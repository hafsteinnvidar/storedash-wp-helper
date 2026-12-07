<?php
/**
 * PUT storedash/v1/media/<id>: a title, caption, description or alt text is
 * saved exactly as the merchant typed it — backslashes and quotes included.
 *
 * WordPress's wp_update_post() and update_post_meta() expect SLASHED input and
 * strip one level of slashes before saving, while REST request parameters
 * arrive unslashed. Passing them straight through silently eats every
 * backslash ("C:\files" is saved as "C:files").
 *
 * Every test runs in its own PHP process: the fixture defines global
 * WordPress doubles that must not leak into other suites.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

/**
 * @covers StoreDash_API_Media::update_media_metadata
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class Media_Metadata_Update_SlashesTest extends TestCase {

	const ATTACHMENT_ID = 77;

	protected function setUp(): void {
		require_once __DIR__ . '/fixtures/media-stubs.php';
		require_once __DIR__ . '/../../inc/api/media.php';

		$GLOBALS['sd_test_update_post_calls'] = array();
		$GLOBALS['sd_test_post_meta']         = array(
			self::ATTACHMENT_ID => array( '_wp_attachment_image_alt' => 'Old alt' ),
		);
		$GLOBALS['sd_test_posts']             = array(
			self::ATTACHMENT_ID => array(
				'ID'             => self::ATTACHMENT_ID,
				'post_type'      => 'attachment',
				'post_title'     => 'Old title',
				'post_excerpt'   => 'Old caption',
				'post_content'   => 'Old description',
				'post_mime_type' => 'image/jpeg',
				'post_date'      => '2026-01-05 10:00:00',
			),
		);
	}

	/**
	 * Run the update; returns the `data` part of the response.
	 */
	private function update( array $params ): array {
		$controller = new StoreDash_API_Media();
		$response   = $controller->update_media_metadata( new SD_Test_Media_Request( array( 'id' => self::ATTACHMENT_ID ) + $params ) );

		$this->assertIsArray( $response );
		$this->assertTrue( $response['success'] );

		return $response['data'];
	}

	private function saved_post(): array {
		return $GLOBALS['sd_test_posts'][ self::ATTACHMENT_ID ];
	}

	private function saved_alt() {
		return $GLOBALS['sd_test_post_meta'][ self::ATTACHMENT_ID ]['_wp_attachment_image_alt'];
	}

	/**
	 * Text a merchant can type, with the characters slashing touches.
	 */
	public function texts(): array {
		return array(
			'backslash path'           => array( 'C:\\files\\new' ),
			'double quotes'            => array( 'The "Classic" tee' ),
			'single quote'             => array( "Jón's 5' ladder" ),
			'backslash before a quote' => array( 'Size 5\\" wide' ),
			'two backslashes in a row' => array( 'a\\\\b' ),
			'trailing backslash'       => array( 'ends with \\' ),
			'mixed'                    => array( 'It\'s "C:\\temp\\x" \\ done' ),
			'plain text'               => array( 'Blue summer dress' ),
			'non-ascii'                => array( 'Þvottur ársins – 50% afsláttur' ),
		);
	}

	/**
	 * @dataProvider texts
	 */
	public function test_title_is_saved_exactly_as_typed( string $text ): void {
		$data = $this->update( array( 'title' => $text ) );

		$this->assertSame( $text, $this->saved_post()['post_title'] );
		$this->assertSame( $text, $data['title'] );
	}

	/**
	 * @dataProvider texts
	 */
	public function test_caption_is_saved_exactly_as_typed( string $text ): void {
		$data = $this->update( array( 'caption' => $text ) );

		$this->assertSame( $text, $this->saved_post()['post_excerpt'] );
		$this->assertSame( $text, $data['caption'] );
	}

	/**
	 * @dataProvider texts
	 */
	public function test_description_is_saved_exactly_as_typed( string $text ): void {
		$data = $this->update( array( 'description' => $text ) );

		$this->assertSame( $text, $this->saved_post()['post_content'] );
		$this->assertSame( $text, $data['description'] );
	}

	/**
	 * @dataProvider texts
	 */
	public function test_alt_text_is_saved_exactly_as_typed( string $text ): void {
		$data = $this->update( array( 'alt' => $text ) );

		$this->assertSame( $text, $this->saved_alt() );
		$this->assertSame( $text, $data['alt'] );
	}

	public function test_all_fields_together_round_trip(): void {
		$this->update(
			array(
				'title'       => 'T \\ "t"',
				'caption'     => 'C \\ "c"',
				'description' => 'D \\ "d"',
				'alt'         => 'A \\ "a"',
			)
		);

		$post = $this->saved_post();
		$this->assertSame( 'T \\ "t"', $post['post_title'] );
		$this->assertSame( 'C \\ "c"', $post['post_excerpt'] );
		$this->assertSame( 'D \\ "d"', $post['post_content'] );
		$this->assertSame( 'A \\ "a"', $this->saved_alt() );
	}

	public function test_only_the_sent_fields_are_updated(): void {
		$this->update( array( 'title' => 'New title' ) );

		$this->assertCount( 1, $GLOBALS['sd_test_update_post_calls'] );
		$this->assertSame(
			array(
				'post_title' => 'New title',
				'ID'         => self::ATTACHMENT_ID,
			),
			$GLOBALS['sd_test_update_post_calls'][0]
		);
		$post = $this->saved_post();
		$this->assertSame( 'Old caption', $post['post_excerpt'] );
		$this->assertSame( 'Old description', $post['post_content'] );
		$this->assertSame( 'Old alt', $this->saved_alt() );
		// The attachment ID stays an integer for wp_update_post().
		$this->assertSame( self::ATTACHMENT_ID, $GLOBALS['sd_test_update_post_calls'][0]['ID'] );
	}

	public function test_alt_only_update_does_not_touch_the_post(): void {
		$this->update( array( 'alt' => 'New alt' ) );

		$this->assertSame( array(), $GLOBALS['sd_test_update_post_calls'] );
		$this->assertSame( 'New alt', $this->saved_alt() );
	}
}
