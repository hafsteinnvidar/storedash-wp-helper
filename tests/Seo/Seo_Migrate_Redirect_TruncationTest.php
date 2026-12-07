<?php
/**
 * Seo_Migrate_Controller: the `redirects_truncated` flag of a RankMath import.
 *
 * The controller reads at most MAX_REDIRECTS + 1 rows from RankMath's table.
 * When that read came back full, later rows were never looked at — the
 * response must say so even when some of the rows that were read get
 * filtered out (non-exact match, unsupported status, no target, duplicate)
 * and the imported list ends up at or under the cap.
 *
 * @package StoreDash\Tests\Seo
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Seo\Controllers\Seo_Migrate_Controller;

require_once __DIR__ . '/seo-stubs.php';

/**
 * Controller whose RankMath table is an in-memory list; honours the read
 * limit like the real `… ORDER BY id ASC LIMIT %d` query.
 */
class Seo_Test_Redirect_Limit_Migrate_Controller extends Seo_Migrate_Controller {
	/** @var array|null */
	public $rankmath_rows = null;
	/** @var array */
	public $options = array();
	/** @var int[] */
	public $limits = array();

	protected function count_objects( string $object ): int {
		return 0;
	}

	protected function fetch_objects( string $object, int $offset, int $limit ): array {
		return array();
	}

	protected function option( string $name ) {
		return $this->options[ $name ] ?? null;
	}

	protected function rankmath_redirect_rows( int $limit ): ?array {
		$this->limits[] = $limit;
		return null === $this->rankmath_rows ? null : array_slice( $this->rankmath_rows, 0, $limit );
	}
}

/**
 * @covers \StoreDash\Seo\Controllers\Seo_Migrate_Controller::site_level
 */
class Seo_Migrate_Redirect_TruncationTest extends TestCase {

	const CAP = Seo_Migrate_Controller::MAX_REDIRECTS;

	private function controller( array $rows ): Seo_Test_Redirect_Limit_Migrate_Controller {
		$log              = array();
		$c                = new Seo_Test_Redirect_Limit_Migrate_Controller( seo_recording_writer( $log ) );
		$c->rankmath_rows = $rows;
		return $c;
	}

	private function row( int $i, string $comparison = 'exact' ): array {
		return array(
			'sources'     => serialize( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- RankMath stores it serialized.
				array(
					array(
						'pattern'    => 'old-' . $i,
						'comparison' => $comparison,
					),
				)
			),
			'url_to'      => '/new-' . $i,
			'header_code' => '301',
		);
	}

	/**
	 * $total active rows; the 1-based positions in $non_exact use a `contains` rule.
	 */
	private function rows( int $total, array $non_exact = array() ): array {
		$rows = array();
		for ( $i = 1; $i <= $total; $i++ ) {
			$rows[] = $this->row( $i, in_array( $i, $non_exact, true ) ? 'contains' : 'exact' );
		}
		return $rows;
	}

	private function run_import( Seo_Test_Redirect_Limit_Migrate_Controller $c ): array {
		return $c->run( Seo_Migrate_Controller::normalize_args( array( 'from' => 'rankmath' ) ) );
	}

	public function test_full_read_with_filtered_rows_is_reported_as_truncated(): void {
		// 6,000 active redirects; two of the rows that are read are not exact matches.
		$c   = $this->controller( $this->rows( 6000, array( 10, 20 ) ) );
		$out = $this->run_import( $c );

		$this->assertSame( array( self::CAP + 1 ), $c->limits, 'reads one row past the cap' );
		$this->assertCount( self::CAP - 1, $out['redirects'] );
		$this->assertTrue( $out['redirects_truncated'], 'rows past the read limit were never looked at' );
	}

	public function test_full_read_without_filtered_rows_is_still_truncated(): void {
		$out = $this->run_import( $this->controller( $this->rows( 6000 ) ) );

		$this->assertCount( self::CAP, $out['redirects'] );
		$this->assertTrue( $out['redirects_truncated'] );
		$this->assertSame( '/old-1', $out['redirects'][0]['source_path'] );
		$this->assertSame( '/old-' . self::CAP, $out['redirects'][ self::CAP - 1 ]['source_path'] );
	}

	public function test_exactly_the_cap_is_not_truncated(): void {
		$out = $this->run_import( $this->controller( $this->rows( self::CAP ) ) );

		$this->assertCount( self::CAP, $out['redirects'] );
		$this->assertFalse( $out['redirects_truncated'] );
	}

	public function test_under_the_cap_with_filtered_rows_is_not_truncated(): void {
		$out = $this->run_import( $this->controller( $this->rows( 50, array( 3, 4 ) ) ) );

		$this->assertCount( 48, $out['redirects'] );
		$this->assertFalse( $out['redirects_truncated'] );
		$this->assertContains( 'RankMath redirects with comparison "contains" skipped (only exact paths are imported)', $out['warnings'] );
	}

	public function test_missing_table_is_not_truncated(): void {
		$c                = $this->controller( array() );
		$c->rankmath_rows = null;
		$out              = $this->run_import( $c );

		$this->assertSame( array(), $out['redirects'] );
		$this->assertFalse( $out['redirects_truncated'] );
		$this->assertContains( 'RankMath redirections table not found', $out['warnings'] );
	}

	public function test_yoast_import_flag_is_unchanged(): void {
		$c          = $this->controller( array() );
		$c->options = array(
			'wpseo-premium-redirects-base' => array(
				array(
					'origin' => 'old',
					'url'    => '/new',
					'type'   => 301,
					'format' => 'plain',
				),
				array(
					'origin' => 'old-.*',
					'url'    => '/new',
					'type'   => 301,
					'format' => 'regex',
				),
			),
		);
		$out        = $c->run( Seo_Migrate_Controller::normalize_args( array( 'from' => 'yoast' ) ) );

		$this->assertCount( 1, $out['redirects'] );
		$this->assertFalse( $out['redirects_truncated'] );
		$this->assertSame( array(), $c->limits, 'the RankMath table is not read for Yoast' );
	}
}
