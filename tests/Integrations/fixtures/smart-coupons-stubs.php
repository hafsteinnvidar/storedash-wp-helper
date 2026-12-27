<?php
/**
 * Doubles for Smart_Coupons_CreditsTest. Loaded in its own PHP process.
 *
 * Seam: $GLOBALS['sd_test_coupons'][ id ] = amount, expires_in (seconds from
 * now), expiry_time (wc_sc_expiry_time meta), limit, used.
 *
 * @package StoreDash\Tests
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound

class WC_Smart_Coupons {}

class SD_Test_Coupon_Date extends DateTime {
	public function date( $format ) {
		return $this->format( $format );
	}
}

class WC_Coupon {
	private $id;
	private $data;
	public function __construct( $id ) {
		if ( isset( $GLOBALS['sd_test_coupons'][ $id ]['expires_in'] ) ) {
			$GLOBALS['sd_test_coupons'][ $id ]['expires_at'] = time() + $GLOBALS['sd_test_coupons'][ $id ]['expires_in'];
		}
		$this->id   = $id;
		$this->data = $GLOBALS['sd_test_coupons'][ $id ];
	}
	public function get_code() {
		return 'code-' . $this->id;
	}
	public function get_amount() {
		return (string) $this->data['amount'];
	}
	public function get_date_expires() {
		return isset( $this->data['expires_at'] ) ? new SD_Test_Coupon_Date( '@' . $this->data['expires_at'] ) : null;
	}
	public function get_usage_limit() {
		return $this->data['limit'] ?? null;
	}
	public function get_usage_count() {
		return $this->data['used'] ?? 0;
	}
	public function get_meta( $key ) {
		return 'wc_sc_expiry_time' === $key ? ( $this->data['expiry_time'] ?? '' ) : '';
	}
}

function add_action() {}
function sanitize_email( $email ) {
	return $email;
}
function get_woocommerce_currency() {
	return 'ISK';
}
function get_posts() {
	return array_keys( $GLOBALS['sd_test_coupons'] );
}
function rest_ensure_response( $data ) {
	return $data;
}
