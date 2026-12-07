<?php
/**
 * Custom product statuses and the wc/v3 products list enums — what really runs.
 *
 * StoreDash_Product_Status_Support::widen_product_status_params() is meant to
 * add the store's custom product statuses to the `status` / `include_status` /
 * `exclude_status` enums of the products list route, so
 * `GET /wc/v3/products?include_status=<custom>` passes validation.
 *
 * It does not run today (helper audit 2026-12-07, CI-146). WordPress applies
 * the `rest_endpoints` filter to the handlers exactly as register_rest_route()
 * stored them — WooCommerce registers the list with
 * `'methods' => WP_REST_Server::READABLE`, the STRING 'GET' — and only builds
 * the `array( 'GET' => true )` map afterwards (WP_REST_Server::get_routes()).
 * The GET-handler check reads `$handler['methods']['GET']`, which is empty on
 * a string, so every handler is skipped and WooCommerce keeps answering
 * 400 rest_invalid_param for custom slugs. storedash-sync then falls back to
 * its legacy `status=any` fetch.
 *
 * These tests pin that current behaviour on purpose. Making the widening run
 * changes which products every sync list fetch returns on stores with custom
 * statuses and a status override, so it must be a deliberate, reviewed change
 * (update the first test together with it), not a drive-by fix.
 *
 * Runs in a child PHP process: the class is a singleton with a per-request
 * memo, and `get_post_stati()` / `add_filter()` stubs are owned by other suites.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;

/**
 * @covers StoreDash_Product_Status_Support
 */
class Product_Status_Support_Rest_EnumTest extends TestCase {

	const CORE_ENUM = array( 'any', 'future', 'trash', 'draft', 'pending', 'private', 'publish' );

	/**
	 * Harness run in the child process.
	 */
	const HARNESS = <<<'PHP'
<?php
define( 'ABSPATH', '/' );

$GLOBALS['sd_filters'] = array();

function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
	$GLOBALS['sd_filters'][] = $hook;
}
function wc_get_order_statuses() {
	return array( 'wc-processing' => 'Processing' );
}
function get_post_stati( $args = array(), $output = 'names' ) {
	return array(
		'publish'       => (object) array( '_builtin' => true ),
		'draft'         => (object) array( '_builtin' => true ),
		'wc-processing' => (object) array( '_builtin' => false ),
		'request-done'  => (object) array(
			'_builtin' => false,
			'internal' => true,
		),
		'sold-out'      => (object) array(
			'_builtin'            => false,
			'internal'            => false,
			'exclude_from_search' => true,
		),
		'in-storage'    => (object) array(
			'_builtin' => false,
			'internal' => false,
		),
	);
}

require CLASS_FILE;

$support = StoreDash_Product_Status_Support::instance();

$results = array();
foreach ( CASES as $name => $endpoints ) {
	$results[ $name ] = $support->widen_product_status_params( $endpoints );
}

echo json_encode(
	array(
		'filters' => $GLOBALS['sd_filters'],
		'custom'  => StoreDash_Product_Status_Support::get_custom_status_slugs(),
		'results' => $results,
	)
);
PHP;

	/**
	 * Products list route as register_rest_route() stores it, with the given
	 * `methods` value on the readable (collection) handler.
	 *
	 * @param mixed $readable_methods `methods` of the GET handler.
	 * @param mixed $creatable_methods `methods` of the POST handler.
	 * @return array
	 */
	private function products_route( $readable_methods, $creatable_methods ): array {
		return array(
			'/wc/v3/products' => array(
				array(
					'methods' => $readable_methods,
					'args'    => array(
						'status'         => array(
							'type' => 'string',
							'enum' => self::CORE_ENUM,
						),
						'include_status' => array(
							'type'  => 'array',
							'items' => array(
								'type' => 'string',
								'enum' => self::CORE_ENUM,
							),
						),
						'exclude_status' => array(
							'type'  => 'array',
							'items' => array(
								'type' => 'string',
								'enum' => self::CORE_ENUM,
							),
						),
					),
				),
				array(
					'methods' => $creatable_methods,
					'args'    => array(
						// Product schema `status` (create): must never be widened.
						'status' => array(
							'type' => 'string',
							'enum' => array( 'draft', 'pending', 'private', 'publish' ),
						),
					),
				),
			),
		);
	}

	/**
	 * Run the real filter callback over the cases in a clean PHP process.
	 *
	 * @param array<string, array> $cases Endpoint arrays by case name.
	 * @return array<string, mixed>
	 */
	private function widen( array $cases ): array {
		$class_file = dirname( __DIR__, 2 ) . '/inc/services/class-product-status-support.php';
		$script     = str_replace(
			array( 'CLASS_FILE', 'CASES' ),
			array( var_export( $class_file, true ), var_export( $cases, true ) ),
			self::HARNESS
		);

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
		$this->assertSame( array( 'sold-out', 'in-storage' ), $result['custom'], 'the store has two custom product statuses' );
		$this->assertContains( 'rest_endpoints', $result['filters'] );

		return $result;
	}

	public function test_route_shape_wordpress_really_passes_is_not_widened_today(): void {
		// What `rest_endpoints` receives: WooCommerce's WP_REST_Server::READABLE / CREATABLE strings.
		$endpoints = $this->products_route( 'GET', 'POST' );

		$result = $this->widen( array( 'raw' => $endpoints ) );

		$this->assertSame(
			$endpoints,
			$result['results']['raw'],
			'CI-146: with the string `methods` WordPress passes, no enum gains the custom statuses — WooCommerce still rejects them with a 400'
		);
	}

	public function test_only_the_normalised_methods_map_is_recognised(): void {
		// The shape WordPress builds AFTER the filter has run — never seen by it.
		$endpoints = $this->products_route( array( 'GET' => true ), array( 'POST' => true ) );

		$result = $this->widen( array( 'normalised' => $endpoints ) );
		$route  = $result['results']['normalised']['/wc/v3/products'];

		$widened = array_merge( self::CORE_ENUM, array( 'sold-out', 'in-storage' ) );
		$this->assertSame( $widened, $route[0]['args']['status']['enum'] );
		$this->assertSame( $widened, $route[0]['args']['include_status']['items']['enum'] );
		$this->assertSame( $widened, $route[0]['args']['exclude_status']['items']['enum'] );
		$this->assertSame(
			array( 'draft', 'pending', 'private', 'publish' ),
			$route[1]['args']['status']['enum'],
			'the create handler\'s product-schema status enum is left alone'
		);
	}
}
