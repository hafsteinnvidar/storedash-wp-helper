<?php
/**
 * Redirect_Manager: a product's slug-change redirect across trash + restore.
 *
 * Renaming a published product's slug a → b leaves the auto row
 * `/product/a → /product/b`. Trashing the product re-points that row to the
 * category (so the old link does not chain through the trashed URL). When
 * the product is restored and live again, the old slug must lead back to the
 * product — not stay on the category for good.
 *
 * Hook order is WordPress's own:
 *   trash:   wp_trash_post
 *   restore: post_updated → save_post (restored status, original slug back)
 *            → untrashed_post
 * WooCommerce restores a product to the status it had before the trash.
 *
 * @package StoreDash\Tests\Seo
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Seo\Engine\Redirect_Manager;

require_once __DIR__ . '/seo-stubs.php';

/**
 * Seo_Test_Redirects that counts table writes.
 */
class Seo_Test_Counting_Redirects extends Seo_Test_Redirects {
	/** @var int */
	public $saves = 0;

	protected function save_rows( array $rows ): void {
		++$this->saves;
		parent::save_rows( $rows );
	}
}

/**
 * @covers \StoreDash\Seo\Engine\Redirect_Manager
 */
class Redirect_Manager_Trash_RestoreTest extends TestCase {

	const ID       = 10;
	const CATEGORY = 'https://shop.test/product-category/shoes/';

	protected function setUp(): void {
		$GLOBALS['__seo_options']         = array();
		$GLOBALS['__seo_option_autoload'] = array();
		$GLOBALS['__seo_transients']      = array();
		unset( $_SERVER['REQUEST_URI'], $_SERVER['REQUEST_METHOD'], $_GET[ Redirect_Manager::BYPASS_ARG ] );
	}

	protected function tearDown(): void {
		$GLOBALS['__seo_options']         = array();
		$GLOBALS['__seo_option_autoload'] = array();
		$GLOBALS['__seo_transients']      = array();
		unset( $_SERVER['REQUEST_URI'], $_SERVER['REQUEST_METHOD'] );
	}

	private function manager(): Seo_Test_Counting_Redirects {
		$m                            = new Seo_Test_Counting_Redirects();
		$m->types[ self::ID ]         = 'product';
		$m->statuses[ self::ID ]      = 'publish';
		$m->trash_targets[ self::ID ] = self::CATEGORY;
		return $m;
	}

	private function post( string $name, string $status = 'publish', string $type = 'product' ): object {
		return (object) array(
			'post_type'   => $type,
			'post_name'   => $name,
			'post_status' => $status,
		);
	}

	/**
	 * Published product renames its slug $from → $to.
	 */
	private function rename( Seo_Test_Redirects $m, string $from, string $to, int $id = self::ID ): void {
		$m->permalinks[ $id ] = 'https://shop.test/product/' . $to . '/';
		$m->on_post_updated( $id, $this->post( $to ), $this->post( $from ) );
		$m->on_post_saved( $id, $this->post( $to ) );
	}

	private function trash( Seo_Test_Redirects $m, int $id = self::ID ): void {
		$m->on_trash_post( $id, 'publish' );
		$m->statuses[ $id ] = 'trash';
	}

	/**
	 * Restore from trash with slug $name, landing in $status.
	 */
	private function restore( Seo_Test_Redirects $m, string $name, string $status = 'publish', int $id = self::ID ): void {
		$m->statuses[ $id ] = $status;
		$m->on_post_updated( $id, $this->post( $name, $status ), $this->post( $name . '__trashed', 'trash' ) );
		$m->on_post_saved( $id, $this->post( $name, $status ) );
		$m->on_untrash_post( $id );
	}

	/**
	 * Where a visitor requesting $uri is sent: [ status, target ] or null.
	 */
	private function resolve( Seo_Test_Redirects $m, string $uri ): ?array {
		$m->responses              = array();
		$_SERVER['REQUEST_URI']    = $uri;
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$m->handle_request();
		return $m->responses ? $m->responses[0] : null;
	}

	public function test_restored_product_gets_its_old_slug_redirect_back(): void {
		$m = $this->manager();
		$this->rename( $m, 'a', 'b' );
		$this->trash( $m );
		$this->restore( $m, 'b' );

		$this->assertSame(
			array(
				'/product/a' => array(
					'target_url'  => 'https://shop.test/product/b/',
					'status_code' => 301,
					'auto'        => true,
					'reason'      => 'slug',
					'post_id'     => self::ID,
				),
			),
			$m->rows(),
			'same table as before the trash'
		);
		$this->assertSame( array( 301, 'https://shop.test/product/b/' ), $this->resolve( $m, '/product/a/' ) );
		$this->assertNull( $this->resolve( $m, '/product/b/' ), 'the live product is not redirected' );
	}

	public function test_restore_leaves_the_table_exactly_as_before_the_trash(): void {
		$m = $this->manager();
		$this->rename( $m, 'a', 'b' );
		$before = $m->rows();

		$this->trash( $m );
		$this->restore( $m, 'b' );

		$this->assertSame( $before, $m->rows() );
	}

	public function test_while_trashed_the_old_slug_goes_straight_to_the_category(): void {
		$m = $this->manager();
		$this->rename( $m, 'a', 'b' );
		$this->trash( $m );

		$this->assertSame( array( 301, self::CATEGORY ), $this->resolve( $m, '/product/a/' ), 'no hop through the trashed URL' );
		$this->assertSame( array( 301, self::CATEGORY ), $this->resolve( $m, '/product/b/' ) );
	}

	public function test_every_old_slug_of_a_chain_comes_back(): void {
		$m = $this->manager();
		$this->rename( $m, 'a', 'b' );
		$this->rename( $m, 'b', 'c' );
		$this->trash( $m );
		$this->restore( $m, 'c' );

		$this->assertSame( array( 301, 'https://shop.test/product/c/' ), $this->resolve( $m, '/product/a/' ) );
		$this->assertSame( array( 301, 'https://shop.test/product/c/' ), $this->resolve( $m, '/product/b/' ) );
		$this->assertNull( $this->resolve( $m, '/product/c/' ) );
		$this->assertCount( 2, $m->rows() );
	}

	public function test_slug_change_chain_without_trash_is_unchanged(): void {
		$m = $this->manager();
		$this->rename( $m, 'a', 'b' );
		$this->rename( $m, 'b', 'c' );

		$this->assertSame( 'https://shop.test/product/c/', $m->rows()['/product/a']['target_url'] );
		$this->assertSame( 'https://shop.test/product/c/', $m->rows()['/product/b']['target_url'] );
		$this->assertCount( 2, $m->rows() );
	}

	public function test_restored_as_draft_keeps_the_category_until_published(): void {
		$m = $this->manager();
		$this->rename( $m, 'a', 'b' );
		$this->trash( $m );
		$this->restore( $m, 'b', 'draft' );

		$this->assertSame( self::CATEGORY, $m->rows()['/product/a']['target_url'], 'a draft has no public URL to send visitors to' );

		// Published later.
		$m->statuses[ self::ID ] = 'publish';
		$m->on_post_saved( self::ID, $this->post( 'b' ) );
		$this->assertSame( array( 301, 'https://shop.test/product/b/' ), $this->resolve( $m, '/product/a/' ) );
	}

	public function test_permanently_deleted_product_keeps_the_category_redirects(): void {
		$m = $this->manager();
		$this->rename( $m, 'a', 'b' );
		$this->trash( $m );
		// No restore: nothing else fires for the redirect table.

		$this->assertSame( self::CATEGORY, $m->rows()['/product/a']['target_url'] );
		$this->assertSame( self::CATEGORY, $m->rows()['/product/b']['target_url'] );
	}

	public function test_other_rows_are_left_alone_when_a_product_is_saved(): void {
		$m                    = $this->manager();
		$m->types[20]         = 'product';
		$m->statuses[20]      = 'publish';
		$m->trash_targets[20] = self::CATEGORY;
		$this->rename( $m, 'a', 'b' );
		$this->rename( $m, 'x', 'y', 20 );
		$this->trash( $m, 20 );
		$this->assertTrue(
			$m->replace_merchant_rows(
				array(
					'/promo' => array(
						'target_url'  => self::CATEGORY,
						'status_code' => 302,
					),
				),
				'h1'
			)
		);
		$before = $m->rows();

		// Product 10 is saved again (still published, nothing renamed).
		$m->on_post_saved( self::ID, $this->post( 'b' ) );

		$this->assertSame( $before, $m->rows() );
		$this->assertSame( self::CATEGORY, $m->rows()['/product/x']['target_url'], "another product's re-pointed slug row" );
		$this->assertSame( self::CATEGORY, $m->rows()['/product/y']['target_url'], "another product's trash row" );
		$this->assertSame( self::CATEGORY, $m->rows()['/promo']['target_url'], 'merchant row' );
	}

	public function test_a_merchant_row_for_the_old_slug_is_never_re_pointed(): void {
		$m = $this->manager();
		$this->assertTrue(
			$m->replace_merchant_rows(
				array(
					'/product/a' => array(
						'target_url'  => '/sale/',
						'status_code' => 301,
					),
				),
				'h1'
			)
		);
		$this->rename( $m, 'a', 'b' );
		$this->trash( $m );
		$this->restore( $m, 'b' );

		$this->assertSame( '/sale/', $m->rows()['/product/a']['target_url'] );
	}

	public function test_merchant_redirect_of_the_live_url_blocks_the_re_point(): void {
		// The merchant redirects the product's live URL back to its old slug. Pointing
		// the old slug at the live URL again would bounce visitors between the two.
		$m = $this->manager();
		$this->rename( $m, 'a', 'b' );
		$this->trash( $m );
		$this->assertTrue(
			$m->replace_merchant_rows(
				array(
					'/product/b' => array(
						'target_url'  => '/product/a/',
						'status_code' => 301,
					),
				),
				'h1'
			)
		);
		$this->restore( $m, 'b' );

		$this->assertSame( self::CATEGORY, $m->rows()['/product/a']['target_url'] );
		$this->assertSame( array( 301, self::CATEGORY ), $this->resolve( $m, '/product/a/' ) );
	}

	public function test_saving_a_product_whose_rows_are_already_right_writes_nothing(): void {
		$m = $this->manager();
		$this->rename( $m, 'a', 'b' );
		$saves = $m->saves;

		$m->on_post_saved( self::ID, $this->post( 'b' ) );
		$m->on_post_saved( self::ID, $this->post( 'b' ) );

		$this->assertSame( $saves, $m->saves );
	}

	public function test_restore_writes_the_table_once_per_hook(): void {
		$m = $this->manager();
		$this->rename( $m, 'a', 'b' );
		$this->trash( $m );
		$saves = $m->saves;

		$this->restore( $m, 'b' );

		// save_post drops the trash row and re-points the slug row in ONE write;
		// untrashed_post then finds nothing left to remove.
		$this->assertSame( $saves + 1, $m->saves );
	}

	public function test_no_row_ever_points_at_its_own_source(): void {
		$m = $this->manager();
		$this->rename( $m, 'a', 'b' );
		$this->rename( $m, 'b', 'a' ); // Back to the first slug.
		$this->trash( $m );
		$this->restore( $m, 'a' );

		foreach ( $m->rows() as $source => $row ) {
			$this->assertNotSame( $source, Redirect_Manager::normalize_path( (string) $row['target_url'] ), $source . ' loops' );
		}
		$this->assertNull( $this->resolve( $m, '/product/a/' ), 'the live product is not redirected' );
		$this->assertSame( array( 301, 'https://shop.test/product/a/' ), $this->resolve( $m, '/product/b/' ) );
	}
}
