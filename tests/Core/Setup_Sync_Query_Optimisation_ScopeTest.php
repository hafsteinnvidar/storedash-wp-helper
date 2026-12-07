<?php
/**
 * Scope of StoreDash_Setup's "sync memory optimisation".
 *
 * The optimisation turns off meta/term cache priming on the
 * `woocommerce_product_data_store_cpt_get_products_query` filter. WooCommerce
 * applies that filter only in WC_Product_Data_Store_CPT::get_wp_query_args(),
 * i.e. for wc_get_products() / WC_Product_Query. The sync's product lists are
 * `GET /wc/v3/products`, which WC_REST_CRUD_Controller::get_objects() serves
 * with its own `new WP_Query()` (filter: `woocommerce_rest_product_object_query`)
 * — so the optimisation does not reach them.
 *
 * This pins that real scope (helper audit 2026-12-07, CI-82): what the class
 * hooks and what the callback changes. Whether to extend it to the REST list
 * is an open decision that needs a memory measurement first; a change here
 * must be deliberate.
 *
 * Runs in a child PHP process: hooks are registered at file load / in the
 * constructor, and inside the suite `add_filter()` is a stub owned by
 * whichever test file loaded first.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

/**
 * @covers StoreDash_Setup
 */
class Setup_Sync_Query_Optimisation_ScopeTest extends TestCase {

	/**
	 * Harness run in the child process.
	 */
	const HARNESS = <<<'PHP'
<?php
define( 'ABSPATH', '/' );

$GLOBALS['sd_hooks'] = array();

function add_action( $hook, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['sd_hooks'][] = array(
		'hook'     => $hook,
		'callback' => is_array( $callback ) ? $callback[1] : ( is_string( $callback ) ? $callback : 'closure' ),
		'priority' => $priority,
		'args'     => $args,
	);
}
function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
	add_action( $hook, $callback, $priority, $args );
}

require SETUP_FILE;

$file_scope_hooks    = $GLOBALS['sd_hooks'];
$GLOBALS['sd_hooks'] = array();

$setup = new StoreDash_Setup();

$query = array(
	'post_type'      => 'product',
	'posts_per_page' => 50,
);

unset( $GLOBALS['storedash_request_active'] );
$plain = $setup->optimize_sync_product_queries( $query, array() );

$GLOBALS['storedash_request_active'] = true;
$flagged = $setup->optimize_sync_product_queries( $query, array() );

echo json_encode(
	array(
		'file_scope_hooks'  => $file_scope_hooks,
		'constructor_hooks' => $GLOBALS['sd_hooks'],
		'plain'             => $plain,
		'flagged'           => $flagged,
	)
);
PHP;

	/**
	 * Load the real file in a clean PHP process.
	 *
	 * @return array<string, mixed>
	 */
	private function run_in_child_process(): array {
		$setup_file = dirname( __DIR__, 2 ) . '/inc/utilities/setup.php';
		$script     = str_replace( 'SETUP_FILE', var_export( $setup_file, true ), self::HARNESS );

		$process = proc_open(
			array( PHP_BINARY ),
			array(
				0 => array( 'pipe', 'r' ),
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes
		);
		$this->assertIsResource( $process, 'could not start the child PHP process' );

		fwrite( $pipes[0], $script );
		fclose( $pipes[0] );
		$stdout = stream_get_contents( $pipes[1] );
		$stderr = stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$exit_code = proc_close( $process );

		$this->assertSame( 0, $exit_code, "child process failed:\n$stdout\n$stderr" );

		$result = json_decode( $stdout, true );
		$this->assertIsArray( $result, "child process printed no JSON:\n$stdout\n$stderr" );

		return $result;
	}

	public function test_optimisation_is_hooked_on_the_wc_get_products_filter_only(): void {
		$result = $this->run_in_child_process();

		$this->assertSame(
			array(
				array(
					'hook'     => 'woocommerce_product_data_store_cpt_get_products_query',
					'callback' => 'optimize_sync_product_queries',
					'priority' => 10,
					'args'     => 2,
				),
			),
			$result['constructor_hooks'],
			'without WP_DEBUG the constructor registers the wc_get_products() filter and nothing else'
		);

		$all_hooks = array_merge(
			array_column( $result['file_scope_hooks'], 'hook' ),
			array_column( $result['constructor_hooks'], 'hook' )
		);
		$this->assertNotContains(
			'woocommerce_rest_product_object_query',
			$all_hooks,
			'the GET /wc/v3/products list query is not touched — enabling that needs a measured, deliberate change'
		);
	}

	public function test_callback_only_turns_off_cache_priming_on_storedash_requests(): void {
		$result = $this->run_in_child_process();

		$this->assertSame(
			array(
				'post_type'      => 'product',
				'posts_per_page' => 50,
			),
			$result['plain'],
			'no StoreDash request flag → query args untouched'
		);

		$this->assertSame(
			array(
				'post_type'              => 'product',
				'posts_per_page'         => 50,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			),
			$result['flagged']
		);
	}
}
