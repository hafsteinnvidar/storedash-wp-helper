<?php
/**
 * Taxonomy / term stubs + variable-product doubles for
 * Product_Term_NamesTest and Schema_Output_VariationsTest.
 *
 * The term functions are declared INSIDE the `StoreDash\Seo\Engine`
 * namespace: PHP resolves an unqualified call from Head_Renderer /
 * Schema_Output to the namespaced function first, so these win over the
 * fixed global stubs (tests/bootstrap.php pins taxonomy_exists() to three
 * taxonomies) without redeclaring anything. Only require this file from
 * inside a test that runs in its own PHP process
 * (`@runTestsInSeparateProcesses`), before the classes make their first call.
 *
 * Everything reads `$GLOBALS['__terms']`:
 *   taxonomies    string[]  registered taxonomies
 *   object_terms  array     post ID => taxonomy => object[] ( slug, name ) — what get_the_terms() returns
 *   by_slug       array     taxonomy => slug => object ( slug, name )      — what get_term_by( 'slug' ) finds
 *   term_by_calls array[]   every get_term_by() call: [ field, value, taxonomy ]
 *
 * @package StoreDash\Tests\Seo
 */

namespace {
	$GLOBALS['__terms'] = array(
		'taxonomies'    => array(),
		'object_terms'  => array(),
		'by_slug'       => array(),
		'term_by_calls' => array(),
	);

	/**
	 * Term row as WordPress returns it (only the fields the SEO module reads).
	 */
	function seo_test_term( string $slug, string $name ): object {
		return (object) array(
			'slug' => $slug,
			'name' => $name,
		);
	}

	/**
	 * Variable parent: the getters Head_Renderer / Schema_Output call.
	 */
	class Seo_Test_Variable_Product { // phpcs:ignore
		public $id       = 0;
		public $name     = 'Shirt';
		public $children = array();

		public function get_id() {
			return $this->id;
		}
		public function get_name() {
			return $this->name;
		}
		public function get_price() {
			return '10';
		}
		public function get_short_description() {
			return 'A shirt.';
		}
		public function get_description() {
			return '';
		}
		public function get_sku() {
			return 'SHIRT';
		}
		public function get_image_id() {
			return 0;
		}
		public function get_gallery_image_ids() {
			return array();
		}
		public function get_stock_status() {
			return 'instock';
		}
		public function is_on_sale() {
			return false;
		}
		public function get_date_on_sale_to() {
			return null;
		}
		public function is_type( $type ) {
			return 'variable' === $type;
		}
		public function get_type() {
			return 'variable';
		}
		public function get_review_count() {
			return 0;
		}
		public function get_visible_children() {
			return $this->children;
		}
		public function get_variation_prices( $for_display = false ) {
			return array( 'price' => array() );
		}
	}

	/**
	 * Variation: the getters Schema_Output::variations() calls.
	 */
	class Seo_Test_Variation { // phpcs:ignore
		public $id         = 0;
		public $price      = '10';
		public $attributes = array();

		public function __construct( int $id, array $attributes, string $price = '10' ) {
			$this->id         = $id;
			$this->attributes = $attributes;
			$this->price      = $price;
		}

		public function get_price() {
			return $this->price;
		}
		public function get_attributes() {
			return $this->attributes;
		}
		public function is_on_sale() {
			return false;
		}
		public function get_date_on_sale_to() {
			return null;
		}
		public function get_image_id() {
			return 0;
		}
		public function get_sku() {
			return 'SHIRT-' . $this->id;
		}
		public function get_stock_status() {
			return 'instock';
		}
		public function get_permalink() {
			return 'https://shop.test/product/shirt/?variation=' . $this->id;
		}
	}
}

namespace StoreDash\Seo\Engine {
	function taxonomy_exists( $taxonomy ) {
		return in_array( $taxonomy, $GLOBALS['__terms']['taxonomies'], true );
	}

	function get_the_terms( $post, $taxonomy ) {
		$id = is_object( $post ) ? (int) $post->ID : (int) $post;
		return isset( $GLOBALS['__terms']['object_terms'][ $id ][ $taxonomy ] ) ? $GLOBALS['__terms']['object_terms'][ $id ][ $taxonomy ] : false;
	}

	function get_term_by( $field, $value, $taxonomy = '' ) {
		$GLOBALS['__terms']['term_by_calls'][] = array( $field, $value, $taxonomy );
		return isset( $GLOBALS['__terms']['by_slug'][ $taxonomy ][ $value ] ) ? $GLOBALS['__terms']['by_slug'][ $taxonomy ][ $value ] : false;
	}

	function _prime_post_caches( $ids, $update_term_cache = true, $update_meta_cache = true ) {} // phpcs:ignore
}
