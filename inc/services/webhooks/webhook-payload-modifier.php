<?php

/**
 * Webhook Payload Modifier for Storedash
 * Modifies WooCommerce webhook payloads to include additional data like order notes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class StoreDash_Webhook_Payload_Modifier {

	/**
	 * Constructor
	 */
	public function __construct() {
		add_filter( 'woocommerce_webhook_payload', array( $this, 'modify_webhook_payload' ), 10, 4 );
	}

	/**
	 * Modify webhook payload to include additional data
	 *
	 * @param array  $payload The webhook payload
	 * @param string $resource The resource type (e.g., 'order', 'product')
	 * @param int    $resource_id The resource ID
	 * @param string $webhook_id The webhook ID
	 * @return array Modified payload
	 */
	public function modify_webhook_payload( $payload, $resource, $resource_id, $webhook_id ) {
		if ( 'product' === $resource ) {
			return $this->modify_product_payload( $payload, $resource_id, $webhook_id );
		}

		// Only modify order payloads
		if ( $resource !== 'order' ) {
			return $payload;
		}

		// Order notes can contain private, internal admin notes. Only enrich
		// StoreDash-bound webhooks — never leak internal notes to a merchant's other
		// (third-party) webhook destinations. Anchored host match: a host that
		// merely contains "storedash" (storedash.evil.example) is not StoreDash.
		if ( ! $this->is_storedash_destination( $webhook_id, true ) ) {
			return $payload;
		}

		// Add order notes to the payload
		$payload['notes'] = $this->get_order_notes( $resource_id );

		return $payload;
	}

	/**
	 * Variation-only fields copied from WooCommerce's own variations REST shape.
	 * `image` = the variation's main photo, `gallery_image_ids` = its native
	 * gallery (WooCommerce 10.x+, absent on older WooCommerce),
	 * `gallery_images` = this plugin's id → src/alt resolution of that gallery.
	 */
	const VARIATION_FIELDS = array( 'image', 'gallery_image_ids', 'gallery_images' );

	/**
	 * Product webhooks for a VARIATION are built by the products REST
	 * controller, which has no variation gallery and no singular `image`. The
	 * StoreDash sync stores that payload as the variation, so its gallery read
	 * as "unknown" — and a later dashboard edit could replace the real
	 * WooCommerce gallery. Add the variation fields from WooCommerce's own
	 * variations controller so the payload matches GET /variations/<id>.
	 *
	 * Additive only, StoreDash destinations only, variations only. Any failure
	 * leaves the payload exactly as WooCommerce built it.
	 *
	 * @param mixed      $payload     Webhook payload.
	 * @param int        $resource_id Product/variation ID.
	 * @param int|string $webhook_id  Webhook ID.
	 * @return mixed
	 */
	private function modify_product_payload( $payload, $resource_id, $webhook_id ) {
		if ( ! is_array( $payload ) || ( $payload['type'] ?? '' ) !== 'variation' ) {
			return $payload;
		}
		if ( ! $this->is_storedash_destination( $webhook_id ) ) {
			return $payload;
		}

		try {
			$variation_data = $this->variation_rest_data( $resource_id );
		} catch ( \Throwable $e ) {
			return $payload;
		}

		return self::merge_variation_fields( $payload, $variation_data );
	}

	/**
	 * The variation as GET /wc/v3/products/<parent>/variations/<id> returns it
	 * (filters included, so `gallery_images` is resolved by this plugin).
	 *
	 * @param int $variation_id Variation ID.
	 * @return array Empty when unavailable.
	 */
	private function variation_rest_data( $variation_id ) {
		if ( ! function_exists( 'wc_get_product' ) || ! class_exists( 'WC_REST_Product_Variations_Controller' ) ) {
			return array();
		}
		$variation = wc_get_product( $variation_id );
		if ( ! $variation || ! is_a( $variation, 'WC_Product_Variation' ) ) {
			return array();
		}

		$controller = new WC_REST_Product_Variations_Controller();
		$request    = new WP_REST_Request( 'GET' );
		$request->set_param( 'context', 'view' );
		$response = $controller->prepare_object_for_response( $variation, $request );
		$data     = is_a( $response, 'WP_REST_Response' ) ? $response->get_data() : $response;

		return is_array( $data ) ? $data : array();
	}

	/**
	 * Copy VARIATION_FIELDS that the variations REST shape actually has onto
	 * the payload. A field this WooCommerce does not return stays absent — on
	 * older WooCommerce there is no gallery, and "absent" correctly means
	 * "unknown" to StoreDash rather than a false "empty gallery".
	 *
	 * @param array $payload        Webhook payload.
	 * @param array $variation_data Variations REST data.
	 * @return array
	 */
	public static function merge_variation_fields( array $payload, array $variation_data ) {
		foreach ( self::VARIATION_FIELDS as $key ) {
			if ( array_key_exists( $key, $variation_data ) ) {
				$payload[ $key ] = $variation_data[ $key ];
			}
		}
		return $payload;
	}

	/**
	 * Domains StoreDash itself runs. A StoreDash order webhook delivers to the
	 * webhook gateway (webhooks.storedash.io) or, on older connections, to the
	 * app's own receiver (storedash.io / app.storedash.io).
	 */
	const STOREDASH_DOMAINS = array( 'storedash.io', 'storedash.app' );

	/**
	 * Whether a host is a StoreDash domain or a real subdomain of one.
	 *
	 * Anchored on purpose: "storedash.evil.example" and "notstoredash.io" are
	 * not StoreDash. Used for data that must never reach anyone else.
	 *
	 * @param mixed $host Host name, any case.
	 * @return bool
	 */
	public static function is_storedash_host( $host ) {
		if ( ! is_string( $host ) || '' === $host ) {
			return false;
		}
		// "storedash.io." is the same host written fully-qualified.
		$host = rtrim( strtolower( $host ), '.' );

		foreach ( self::STOREDASH_DOMAINS as $domain ) {
			$suffix = '.' . $domain;
			if ( $host === $domain || substr( $host, -strlen( $suffix ) ) === $suffix ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a webhook delivers to a StoreDash-controlled endpoint.
	 *
	 * @param int|string $webhook_id The webhook being delivered.
	 * @param bool       $anchored   True for private data (order notes): only a
	 *                               StoreDash domain or its subdomains count by
	 *                               default. False keeps the looser "host
	 *                               contains storedash" match (public catalog
	 *                               fields, where missing a receiver loses data).
	 * @return bool
	 */
	private function is_storedash_destination( $webhook_id, $anchored = false ) {
		if ( ! function_exists( 'wc_get_webhook' ) ) {
			return false;
		}

		$webhook = wc_get_webhook( $webhook_id );
		if ( ! $webhook ) {
			return false;
		}

		$host = wp_parse_url( $webhook->get_delivery_url(), PHP_URL_HOST );
		if ( empty( $host ) ) {
			return false;
		}
		$host = strtolower( $host );

		// Default: anchored → storedash.io / storedash.app and their subdomains
		// only; otherwise any host containing "storedash" (also covers
		// storedash-*.ondigitalocean.app). Filterable so a self-hosted, dev or
		// tunnel StoreDash receiver can opt in.
		$is_storedash = $anchored ? self::is_storedash_host( $host ) : ( false !== strpos( $host, 'storedash' ) );

		return (bool) apply_filters( 'storedash_webhook_is_storedash_destination', $is_storedash, $host, $webhook );
	}

	/**
	 * Get formatted order notes
	 *
	 * @param int $order_id The order ID
	 * @return array Formatted order notes
	 */
	private function get_order_notes( $order_id ) {
		$notes = wc_get_order_notes( array( 'order_id' => $order_id ) );

		return array_map(
			function ( $note ) {
				// System-generated notes are attributed to 'system' by WooCommerce
				// (wc_get_order_notes sets added_by === 'system'). Use that structural
				// signal rather than scanning note content, which mislabels manual
				// admin notes that happen to mention payment/status/order.
				$is_system_note = empty( $note->added_by ) || 'system' === $note->added_by;

				// For a staff note, added_by already IS the writer's display name
				// (WooCommerce saves it as the note author) — it is not a login, so
				// it must not be looked up as one. Same value /orders/notes/bulk sends.
				$author = $is_system_note ? 'WooCommerce' : (string) $note->added_by;

				return array(
					'id'             => $note->id,
					'date_created'   => $this->format_date( $note->date_created ),
					'note'           => $note->content,
					'customer_note'  => (bool) $note->customer_note,
					'author'         => $author,
					'is_system_note' => $is_system_note,
				);
			},
			$notes
		);
	}

	/**
	 * Format a date to ISO 8601
	 *
	 * @param mixed $date The date to format
	 * @return string|null Formatted date or null
	 */
	private function format_date( $date ) {
		if ( ! $date ) {
			return null;
		}
		if ( is_string( $date ) ) {
			return $date;
		}
		// Handle DateTime object
		if ( $date instanceof \DateTime || $date instanceof \WC_DateTime ) {
			return $date->format( 'c' ); // ISO 8601
		}
		// Handle timestamp
		if ( is_numeric( $date ) ) {
			return gmdate( 'c', $date );
		}
		// Handle array/object
		if ( is_array( $date ) || is_object( $date ) ) {
			$date = (array) $date;
			if ( isset( $date['date'] ) ) {
				return ( new \DateTime( $date['date'] ) )->format( 'c' );
			}
		}
		return null;
	}
}

// Initialize the webhook payload modifier
new StoreDash_Webhook_Payload_Modifier();
