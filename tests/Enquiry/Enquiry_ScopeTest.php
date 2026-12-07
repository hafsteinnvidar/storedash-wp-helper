<?php
/**
 * Enquiry_Scope — which products the enquiry form may render on.
 *
 * Every rule here is a merchant-facing decision, and getting one wrong shows
 * or hides the form across the whole storefront without any error:
 *  - "all" shows it everywhere; "only" shows it on matching products;
 *    "except" hides it on matching products.
 *  - a scope that names no usable term shows the form everywhere, in BOTH
 *    directions, so a half-finished save never takes the form off the store.
 *  - choosing a parent category covers everything filed underneath it.
 *  - a variation is judged by its parent's terms.
 *
 * @package StoreDash\Tests\Enquiry
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Services\Enquiry\Enquiry_Scope;

require_once __DIR__ . '/enquiry-stubs.php';

class Enquiry_ScopeTest extends TestCase {

	const KITCHEN = 12; // product_cat, parent of KNIVES.
	const KNIVES  = 13; // product_cat, child of KITCHEN.
	const GARDEN  = 20; // product_cat.
	const SALE    = 30; // product_tag.
	const BRAND   = 40; // product_brand.

	protected function setUp(): void {
		Enquiry_Test_Env::reset();

		$GLOBALS['__enquiry']['term_children'] = array(
			'product_cat' => array(
				self::KITCHEN => array( self::KNIVES ),
			),
		);
	}

	protected function tearDown(): void {
		Enquiry_Test_Env::restore();
	}

	/**
	 * @param string $mode  Scope mode.
	 * @param array  $terms List of array( taxonomy, id ) pairs.
	 */
	private function scope( string $mode, array $terms ): void {
		$stored = array();
		foreach ( $terms as $term ) {
			$stored[] = array(
				'taxonomy' => $term[0],
				'id'       => $term[1],
			);
		}

		Enquiry_Test_Env::set_config(
			array(
				'scope' => array(
					'mode'  => $mode,
					'terms' => $stored,
				),
			)
		);
	}

	/**
	 * @param int   $id    Product ID.
	 * @param array $terms Taxonomy => term IDs assigned to the product.
	 */
	private function product( int $id, array $terms = array() ): WC_Product {
		$GLOBALS['__enquiry']['product_terms'][ $id ] = $terms;

		return new WC_Product( $id );
	}

	// ---------------------------------------------------------- not a product.

	/**
	 * @dataProvider non_products
	 */
	public function test_anything_that_is_not_a_product_is_never_eligible( $not_a_product ): void {
		$this->scope( 'all', array() );

		$this->assertFalse( Enquiry_Scope::is_eligible( $not_a_product ) );
	}

	public function non_products(): array {
		return array(
			'null'       => array( null ),
			'false'      => array( false ),
			'product id' => array( 55 ),
			'post-like'  => array( (object) array( 'ID' => 55 ) ),
		);
	}

	public function test_a_product_without_an_id_is_never_eligible(): void {
		$this->scope( 'all', array() );

		$this->assertFalse( Enquiry_Scope::is_eligible( new WC_Product( 0 ) ) );
	}

	// -------------------------------------------------------------- mode all.

	public function test_all_mode_shows_the_form_on_every_product(): void {
		$this->scope( 'all', array( array( 'product_cat', self::KITCHEN ) ) );

		$this->assertTrue( Enquiry_Scope::is_eligible( $this->product( 1, array( 'product_cat' => array( self::KITCHEN ) ) ) ) );
		$this->assertTrue( Enquiry_Scope::is_eligible( $this->product( 2, array( 'product_cat' => array( self::GARDEN ) ) ) ) );
		$this->assertTrue( Enquiry_Scope::is_eligible( $this->product( 3 ) ) );

		$this->assertSame( array(), $GLOBALS['__enquiry']['has_term_calls'], 'all mode never looks at terms' );
	}

	public function test_a_store_with_no_saved_scope_shows_the_form_on_every_product(): void {
		$this->assertTrue( Enquiry_Scope::is_eligible( $this->product( 1 ) ) );
	}

	public function test_an_unknown_scope_mode_behaves_like_except(): void {
		// Enquiry_Config::sanitize() never stores one; this pins what the
		// resolver does with a hand-edited option: anything that is not
		// "all" or "only" takes the "except" branch.
		$this->scope( 'sometimes', array( array( 'product_cat', self::KITCHEN ) ) );

		$this->assertFalse( Enquiry_Scope::is_eligible( $this->product( 1, array( 'product_cat' => array( self::KITCHEN ) ) ) ) );
		$this->assertTrue( Enquiry_Scope::is_eligible( $this->product( 2, array( 'product_cat' => array( self::GARDEN ) ) ) ) );
	}

	// ------------------------------------------------------------- mode only.

	public function test_only_mode_shows_the_form_on_a_matching_product(): void {
		$this->scope( 'only', array( array( 'product_cat', self::GARDEN ) ) );

		$this->assertTrue( Enquiry_Scope::is_eligible( $this->product( 1, array( 'product_cat' => array( self::GARDEN ) ) ) ) );
	}

	public function test_only_mode_hides_the_form_on_a_product_that_does_not_match(): void {
		$this->scope( 'only', array( array( 'product_cat', self::GARDEN ) ) );

		$this->assertFalse( Enquiry_Scope::is_eligible( $this->product( 1, array( 'product_cat' => array( self::KITCHEN ) ) ) ) );
		$this->assertFalse( Enquiry_Scope::is_eligible( $this->product( 2 ) ) );
	}

	public function test_only_mode_matches_on_any_one_of_several_terms_across_taxonomies(): void {
		$this->scope(
			'only',
			array(
				array( 'product_cat', self::GARDEN ),
				array( 'product_tag', self::SALE ),
				array( 'product_brand', self::BRAND ),
			)
		);

		$this->assertTrue( Enquiry_Scope::is_eligible( $this->product( 1, array( 'product_tag' => array( self::SALE ) ) ) ) );
		$this->assertTrue( Enquiry_Scope::is_eligible( $this->product( 2, array( 'product_brand' => array( self::BRAND ) ) ) ) );
		$this->assertTrue( Enquiry_Scope::is_eligible( $this->product( 3, array( 'product_cat' => array( self::GARDEN ) ) ) ) );
		$this->assertFalse( Enquiry_Scope::is_eligible( $this->product( 4, array( 'product_cat' => array( self::KITCHEN ) ) ) ) );
	}

	public function test_a_term_id_only_matches_inside_its_own_taxonomy(): void {
		// Term 30 is selected as a TAG; a product filed under category 30 is
		// a different term and must not match.
		$this->scope( 'only', array( array( 'product_tag', self::SALE ) ) );

		$this->assertFalse( Enquiry_Scope::is_eligible( $this->product( 1, array( 'product_cat' => array( self::SALE ) ) ) ) );
	}

	// ----------------------------------------------------------- mode except.

	public function test_except_mode_hides_the_form_on_a_matching_product(): void {
		$this->scope( 'except', array( array( 'product_cat', self::GARDEN ) ) );

		$this->assertFalse( Enquiry_Scope::is_eligible( $this->product( 1, array( 'product_cat' => array( self::GARDEN ) ) ) ) );
	}

	public function test_except_mode_shows_the_form_on_a_product_that_does_not_match(): void {
		$this->scope( 'except', array( array( 'product_cat', self::GARDEN ) ) );

		$this->assertTrue( Enquiry_Scope::is_eligible( $this->product( 1, array( 'product_cat' => array( self::KITCHEN ) ) ) ) );
		$this->assertTrue( Enquiry_Scope::is_eligible( $this->product( 2 ) ) );
	}

	// ------------------------------------------- empty / unusable term lists.

	/**
	 * @dataProvider restricting_modes
	 */
	public function test_a_scope_with_no_terms_shows_the_form_everywhere( string $mode ): void {
		$this->scope( $mode, array() );

		$this->assertTrue( Enquiry_Scope::is_eligible( $this->product( 1, array( 'product_cat' => array( self::GARDEN ) ) ) ) );
		$this->assertTrue( Enquiry_Scope::is_eligible( $this->product( 2 ) ) );
		$this->assertSame( array(), $GLOBALS['__enquiry']['has_term_calls'] );
	}

	/**
	 * @dataProvider restricting_modes
	 */
	public function test_a_scope_whose_terms_are_all_unusable_shows_the_form_everywhere( string $mode ): void {
		Enquiry_Test_Env::set_config(
			array(
				'scope' => array(
					'mode'  => $mode,
					'terms' => array(
						// Taxonomy that is not offered.
						array(
							'taxonomy' => 'pa_color',
							'id'       => 5,
						),
						// No usable id.
						array(
							'taxonomy' => 'product_cat',
							'id'       => 0,
						),
						array(
							'taxonomy' => 'product_cat',
							'id'       => -4,
						),
						array( 'taxonomy' => 'product_cat' ),
						// No taxonomy.
						array( 'id' => self::GARDEN ),
						// Not a term.
						'product_cat:20',
					),
				),
			)
		);

		$this->assertTrue( Enquiry_Scope::is_eligible( $this->product( 1, array( 'product_cat' => array( self::GARDEN ) ) ) ) );
		$this->assertSame( array(), $GLOBALS['__enquiry']['has_term_calls'] );
	}

	/**
	 * @dataProvider restricting_modes
	 */
	public function test_scope_terms_that_are_not_a_list_show_the_form_everywhere( string $mode ): void {
		Enquiry_Test_Env::set_config(
			array(
				'scope' => array(
					'mode'  => $mode,
					'terms' => 'broken',
				),
			)
		);

		$this->assertTrue( Enquiry_Scope::is_eligible( $this->product( 1 ) ) );
	}

	public function restricting_modes(): array {
		return array(
			'only'   => array( 'only' ),
			'except' => array( 'except' ),
		);
	}

	// ----------------------------------------------------- missing taxonomy.

	public function test_a_term_in_a_taxonomy_the_store_does_not_have_is_skipped(): void {
		// product_brand only exists on WooCommerce 9.6+.
		$GLOBALS['__enquiry']['taxonomies'] = array( 'product_cat', 'product_tag' );

		$this->scope(
			'only',
			array(
				array( 'product_brand', self::BRAND ),
				array( 'product_cat', self::GARDEN ),
			)
		);

		$this->assertTrue( Enquiry_Scope::is_eligible( $this->product( 1, array( 'product_cat' => array( self::GARDEN ) ) ) ) );
		$this->assertFalse( Enquiry_Scope::is_eligible( $this->product( 2, array( 'product_brand' => array( self::BRAND ) ) ) ) );

		foreach ( $GLOBALS['__enquiry']['has_term_calls'] as $call ) {
			$this->assertNotSame( 'product_brand', $call[1], 'a missing taxonomy is never queried' );
		}
	}

	/**
	 * @dataProvider restricting_modes
	 */
	public function test_a_scope_naming_only_a_missing_taxonomy_shows_the_form_everywhere( string $mode ): void {
		$GLOBALS['__enquiry']['taxonomies'] = array( 'product_cat', 'product_tag' );

		$this->scope( $mode, array( array( 'product_brand', self::BRAND ) ) );

		$this->assertTrue( Enquiry_Scope::is_eligible( $this->product( 1 ) ) );
		$this->assertSame( array(), $GLOBALS['__enquiry']['has_term_calls'] );
	}

	// ------------------------------------------------- descendant expansion.

	public function test_a_selected_parent_category_covers_products_filed_only_under_its_child(): void {
		$this->scope( 'only', array( array( 'product_cat', self::KITCHEN ) ) );

		$this->assertTrue( Enquiry_Scope::is_eligible( $this->product( 1, array( 'product_cat' => array( self::KNIVES ) ) ) ) );
		$this->assertTrue( Enquiry_Scope::is_eligible( $this->product( 2, array( 'product_cat' => array( self::KITCHEN ) ) ) ) );
		$this->assertFalse( Enquiry_Scope::is_eligible( $this->product( 3, array( 'product_cat' => array( self::GARDEN ) ) ) ) );
	}

	public function test_an_excluded_parent_category_also_excludes_its_children(): void {
		$this->scope( 'except', array( array( 'product_cat', self::KITCHEN ) ) );

		$this->assertFalse( Enquiry_Scope::is_eligible( $this->product( 1, array( 'product_cat' => array( self::KNIVES ) ) ) ) );
		$this->assertTrue( Enquiry_Scope::is_eligible( $this->product( 2, array( 'product_cat' => array( self::GARDEN ) ) ) ) );
	}

	public function test_a_selected_child_category_does_not_cover_its_parent(): void {
		$this->scope( 'only', array( array( 'product_cat', self::KNIVES ) ) );

		$this->assertFalse( Enquiry_Scope::is_eligible( $this->product( 1, array( 'product_cat' => array( self::KITCHEN ) ) ) ) );
		$this->assertTrue( Enquiry_Scope::is_eligible( $this->product( 2, array( 'product_cat' => array( self::KNIVES ) ) ) ) );
	}

	public function test_only_hierarchical_taxonomies_are_expanded(): void {
		// Tags are flat: even if a children map existed it must not be used.
		$GLOBALS['__enquiry']['term_children']['product_tag'] = array(
			self::SALE => array( 31 ),
		);

		$this->scope( 'only', array( array( 'product_tag', self::SALE ) ) );

		$this->assertFalse( Enquiry_Scope::is_eligible( $this->product( 1, array( 'product_tag' => array( 31 ) ) ) ) );
	}

	public function test_the_term_list_handed_to_has_term_is_expanded_and_deduplicated(): void {
		// Parent and child both selected: the child arrives twice (once
		// directly, once as a descendant) and must be listed once.
		$this->scope(
			'only',
			array(
				array( 'product_cat', self::KITCHEN ),
				array( 'product_cat', self::KNIVES ),
				array( 'product_tag', self::SALE ),
			)
		);

		Enquiry_Scope::is_eligible( $this->product( 1 ) );

		$this->assertSame(
			array(
				array( array( self::KITCHEN, self::KNIVES ), 'product_cat', 1 ),
				array( array( self::SALE ), 'product_tag', 1 ),
			),
			$GLOBALS['__enquiry']['has_term_calls']
		);
	}

	// ------------------------------------------------------------ variations.

	public function test_a_variation_is_judged_by_its_parent_product(): void {
		$this->scope( 'only', array( array( 'product_cat', self::GARDEN ) ) );

		// Terms live on the parent (100); the variation post (101) has none.
		$this->product( 100, array( 'product_cat' => array( self::GARDEN ) ) );

		$variation            = new WC_Product( 101 );
		$variation->type      = 'variation';
		$variation->parent_id = 100;

		$this->assertTrue( Enquiry_Scope::is_eligible( $variation ) );
		$this->assertSame( 100, $GLOBALS['__enquiry']['has_term_calls'][0][2] );
	}

	public function test_a_variation_of_an_out_of_scope_parent_is_not_eligible(): void {
		$this->scope( 'only', array( array( 'product_cat', self::GARDEN ) ) );

		$this->product( 100, array( 'product_cat' => array( self::KITCHEN ) ) );
		// Terms on the variation post itself are never consulted.
		$this->product( 101, array( 'product_cat' => array( self::GARDEN ) ) );

		$variation            = new WC_Product( 101 );
		$variation->type      = 'variation';
		$variation->parent_id = 100;

		$this->assertFalse( Enquiry_Scope::is_eligible( $variation ) );
	}

	public function test_an_orphaned_variation_is_never_eligible(): void {
		$this->scope( 'all', array() );

		$variation            = new WC_Product( 101 );
		$variation->type      = 'variation';
		$variation->parent_id = 0;

		$this->assertFalse( Enquiry_Scope::is_eligible( $variation ) );
	}

	// --------------------------------------------------------- memoization.

	public function test_the_verdict_is_worked_out_once_per_product_per_request(): void {
		$this->scope( 'only', array( array( 'product_cat', self::GARDEN ) ) );

		$product = $this->product( 1, array( 'product_cat' => array( self::GARDEN ) ) );

		$this->assertTrue( Enquiry_Scope::is_eligible( $product ) );
		$this->assertTrue( Enquiry_Scope::is_eligible( $product ) );
		$this->assertCount( 1, $GLOBALS['__enquiry']['has_term_calls'] );

		// flush_cache() is the seam that starts a new request.
		$GLOBALS['__enquiry']['product_terms'][1] = array();
		Enquiry_Scope::flush_cache();

		$this->assertFalse( Enquiry_Scope::is_eligible( $product ) );
	}
}
