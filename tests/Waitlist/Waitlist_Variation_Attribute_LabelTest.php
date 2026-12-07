<?php
/**
 * Unit tests for the variation attribute labels a waitlist signup stores and
 * sends: the name the merchant typed, for global (taxonomy) attributes and
 * for custom per-product attributes alike — never the attribute slug.
 *
 * @package StoreDash\Tests
 */

use PHPUnit\Framework\TestCase;
use StoreDash\Services\Waitlist\Waitlist_Handler;

require_once __DIR__ . '/waitlist-stubs.php';
require_once __DIR__ . '/../../inc/services/waitlist/class-waitlist-config.php';
require_once __DIR__ . '/../../inc/services/waitlist/class-waitlist-handler.php';

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value ) {
		return $value;
	}
}
if ( ! function_exists( 'sanitize_title' ) ) {
	function sanitize_title( $title ) {
		$map = array(
			'æ' => 'ae',
			'Æ' => 'ae',
			'ð' => 'd',
			'Ð' => 'd',
			' ' => '-',
		);
		return strtolower( strtr( (string) $title, $map ) );
	}
}

// Labels of global attributes: `__test_attribute_labels[ 'pa_color' ] = 'Color'`.
if ( ! isset( $GLOBALS['__test_attribute_labels'] ) ) {
	$GLOBALS['__test_attribute_labels'] = array();
}
if ( ! function_exists( 'wc_attribute_label' ) ) {
	/**
	 * Same branches as WooCommerce's wc_attribute_label(): a global attribute
	 * reads its registered label; a custom one is only resolvable to the
	 * merchant's name through the product (a variation defers to its parent).
	 */
	function wc_attribute_label( $name, $product = '' ) {
		if ( 0 === strpos( (string) $name, 'pa_' ) ) {
			$label = $GLOBALS['__test_attribute_labels'][ $name ] ?? substr( $name, 3 );
		} elseif ( $product ) {
			if ( $product->is_type( 'variation' ) ) {
				$product = wc_get_product( $product->get_parent_id() );
			}
			$attributes = false !== $product ? $product->get_attributes() : array();
			$key        = sanitize_title( $name );
			$label      = ( $attributes && isset( $attributes[ $key ] ) ) ? $attributes[ $key ]->get_name() : $name;
		} else {
			$label = $name;
		}
		return apply_filters( 'woocommerce_attribute_label', $label, $name, $product );
	}
}

if ( ! class_exists( 'Waitlist_Test_Attribute' ) ) {
	/**
	 * WC_Product_Attribute double: just the merchant-typed name.
	 */
	class Waitlist_Test_Attribute {
		/** @var string */
		private $name;

		public function __construct( $name ) {
			$this->name = $name;
		}
		public function get_name() {
			return $this->name;
		}
	}

	/**
	 * Variable parent double with settable attributes.
	 */
	class Waitlist_Test_Variable_Product extends Waitlist_Test_Product {
		/** @var string */
		public $type = 'variable';
		/** @var array<string, Waitlist_Test_Attribute> Keyed by sanitised name, like WooCommerce. */
		public $attributes = array();

		public function get_attributes() {
			return $this->attributes;
		}
	}

	/**
	 * Out-of-stock variation double with settable variation attributes.
	 */
	class Waitlist_Test_Variation extends Waitlist_Test_Product {
		/** @var string */
		public $type = 'variation';
		/** @var array<string, string> e.g. `attribute_staerd => 42`. */
		public $variation_attributes = array();

		public function get_variation_attributes() {
			return $this->variation_attributes;
		}
	}
}

/**
 * @covers \StoreDash\Services\Waitlist\Waitlist_Handler
 */
class Waitlist_Variation_Attribute_LabelTest extends TestCase {

	const PARENT_ID    = 20;
	const VARIATION_ID = 21;

	/** @var Waitlist_Test_WPDB */
	private $db;

	/** @var mixed */
	private $previous_wpdb;

	/** @var Waitlist_Test_Variable_Product */
	private $parent;

	/** @var Waitlist_Test_Variation */
	private $variation;

	protected function setUp(): void {
		Optin_Test_WP::reset();
		$GLOBALS['__seo_options']['woodash_store_id']       = 77;
		$GLOBALS['__seo_options']['woodash_webhook_secret'] = 'secret';

		$this->parent               = new Waitlist_Test_Variable_Product( self::PARENT_ID );
		$this->variation            = new Waitlist_Test_Variation( self::VARIATION_ID );
		$this->variation->parent_id = self::PARENT_ID;

		$GLOBALS['__test_products'][ self::PARENT_ID ]    = $this->parent;
		$GLOBALS['__test_products'][ self::VARIATION_ID ] = $this->variation;

		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
		$this->db            = new Waitlist_Test_WPDB();
		$GLOBALS['wpdb']     = $this->db;
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->previous_wpdb;
		unset(
			$GLOBALS['__test_products'][ self::PARENT_ID ],
			$GLOBALS['__test_products'][ self::VARIATION_ID ],
			$GLOBALS['__test_attribute_labels']['pa_color']
		);
	}

	/** Sign up for the variation; return [ stored attributes, webhook attributes ]. */
	private function sign_up(): array {
		$result = Waitlist_Handler::create_entry(
			array(
				'product_id'     => self::PARENT_ID,
				'variation_id'   => self::VARIATION_ID,
				'customer_email' => 'shopper@example.com',
			)
		);
		$this->assertIsArray( $result );
		$this->assertCount( 1, $this->db->inserts );
		$this->assertNotEmpty( Optin_Test_WP::$posts, 'expected a waitlist.created webhook' );

		$post = end( Optin_Test_WP::$posts );
		$body = json_decode( (string) $post['args']['body'], true );

		return array(
			json_decode( (string) $this->db->inserts[0]['variation_attributes'], true ),
			$body['data']['variation_attributes'],
		);
	}

	public function test_custom_attribute_uses_the_merchant_typed_name_not_the_slug(): void {
		$this->parent->attributes              = array( 'staerd' => new Waitlist_Test_Attribute( 'Stærð' ) );
		$this->variation->variation_attributes = array( 'attribute_staerd' => '42' );

		list( $stored, $sent ) = $this->sign_up();

		$this->assertSame( array( 'Stærð' => '42' ), $stored );
		$this->assertSame( array( 'Stærð' => '42' ), $sent );
	}

	public function test_global_attribute_label_is_unchanged(): void {
		$GLOBALS['__test_attribute_labels']['pa_color'] = 'Color';
		$this->variation->variation_attributes          = array( 'attribute_pa_color' => 'red' );

		list( $stored, $sent ) = $this->sign_up();

		$this->assertSame( array( 'Color' => 'Red' ), $stored );
		$this->assertSame( array( 'Color' => 'Red' ), $sent );
	}

	/** An attribute the parent no longer lists keeps today's fallback: its key. */
	public function test_custom_attribute_missing_on_the_parent_falls_back_to_its_key(): void {
		$this->variation->variation_attributes = array( 'attribute_staerd' => '42' );

		list( $stored ) = $this->sign_up();

		$this->assertSame( array( 'staerd' => '42' ), $stored );
	}
}
