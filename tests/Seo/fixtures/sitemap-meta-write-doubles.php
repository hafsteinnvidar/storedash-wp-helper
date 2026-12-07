<?php
/**
 * Doubles for Sitemap_Cache_Meta_WritesTest: a sitemap over three fixture
 * products that counts cache clears, and bulk / migrate controllers over
 * in-memory objects. Require after seo-stubs.php (it loads the classes).
 *
 * @package StoreDash\Tests\Seo
 */

use StoreDash\Seo\Controllers\Seo_Bulk_Controller;
use StoreDash\Seo\Controllers\Seo_Migrate_Controller;
use StoreDash\Seo\Engine\Sitemap_Generator;

/**
 * Sitemap over fixture products 1–3.
 */
class Seo_Test_Counting_Sitemap extends Sitemap_Generator { // phpcs:ignore
	/** @var int */
	public $busts = 0;

	public function bust_cache(): void {
		++$this->busts;
		parent::bust_cache();
	}

	protected function home( string $path = '' ): string {
		return 'https://shop.test' . $path;
	}

	protected function taxonomy_exists( string $taxonomy ): bool {
		return false;
	}

	protected function count_posts( string $post_type ): int {
		return 'product' === $post_type ? 3 : 0;
	}

	protected function fetch_post_ids( string $post_type, int $offset, int $limit ): array {
		return 'product' === $post_type ? array_slice( array( 1, 2, 3 ), $offset, $limit ) : array();
	}

	protected function post_records( array $ids ): array {
		$out = array();
		foreach ( $ids as $id ) {
			$out[] = array(
				'loc'       => 'https://shop.test/product/item-' . $id . '/',
				'lastmod'   => '2026-10-19 12:00:00',
				'password'  => false,
				'hidden'    => false,
				'index'     => true,
				'canonical' => '',
				'images'    => array(),
			);
		}
		return $out;
	}

	protected function count_terms( string $taxonomy ): int {
		return 0;
	}

	protected function term_records( string $taxonomy, int $offset, int $limit ): array {
		return array();
	}

	protected function noindex_page_ids(): array {
		return array();
	}
}

/**
 * Bulk controller: posts 1–3 are products, term 5 is a product category.
 */
class Seo_Test_Sitemap_Bulk_Controller extends Seo_Bulk_Controller { // phpcs:ignore
	protected function post_type( int $id ): ?string {
		return in_array( $id, array( 1, 2, 3 ), true ) ? 'product' : null;
	}

	protected function term_exists_in( int $id, string $taxonomy ): bool {
		return 5 === $id && 'product_cat' === $taxonomy;
	}
}

/**
 * Migrate controller over in-memory products ( id => raw meta ).
 */
class Seo_Test_Sitemap_Migrate_Controller extends Seo_Migrate_Controller { // phpcs:ignore
	/** @var array<int,array> */
	public $products = array();

	protected function count_objects( string $object ): int {
		return 'product' === $object ? count( $this->products ) : 0;
	}

	protected function fetch_objects( string $object, int $offset, int $limit ): array {
		if ( 'product' !== $object ) {
			return array();
		}
		$out = array();
		foreach ( array_slice( array_keys( $this->products ), $offset, $limit ) as $id ) {
			$out[] = array( 'id' => $id );
		}
		return $out;
	}

	protected function post_meta( int $id ): array {
		return isset( $this->products[ $id ] ) ? $this->products[ $id ] : array();
	}

	protected function term_meta( int $id ): array {
		return array();
	}

	protected function option( string $name ) {
		return null;
	}

	protected function rankmath_redirect_rows( int $limit ): ?array {
		return array();
	}
}
