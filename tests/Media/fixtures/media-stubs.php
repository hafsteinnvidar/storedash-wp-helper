<?php
/**
 * WordPress doubles for the media controller tests (inc/api/media.php).
 *
 * Loaded from setUp() of tests that run in their own PHP process, so these
 * global functions never leak into the other suites.
 *
 * The file-type doubles follow WordPress core:
 * - wp_check_filetype() maps a type from the file NAME's extension only;
 * - wp_get_image_mime() reads the real BYTES of the file (core uses
 *   exif_imagetype()/getimagesize(); the double uses getimagesize()).
 *
 * @package StoreDash\Tests
 */

if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( $url, $component ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
	}
}

if ( ! function_exists( 'get_allowed_mime_types' ) ) {
	function get_allowed_mime_types() {
		return $GLOBALS['sd_test_allowed_mimes'] ?? array(
			'jpg|jpeg|jpe' => 'image/jpeg',
			'gif'          => 'image/gif',
			'png'          => 'image/png',
			'webp'         => 'image/webp',
			'pdf'          => 'application/pdf',
		);
	}
}

if ( ! function_exists( 'wp_check_filetype' ) ) {
	function wp_check_filetype( $filename, $mimes = null ) {
		$mimes = null === $mimes ? get_allowed_mime_types() : $mimes;
		foreach ( $mimes as $ext_preg => $mime ) {
			if ( preg_match( '!\.(' . $ext_preg . ')$!i', (string) $filename, $matches ) ) {
				return array(
					'ext'  => $matches[1],
					'type' => $mime,
				);
			}
		}
		return array(
			'ext'  => false,
			'type' => false,
		);
	}
}

if ( ! function_exists( 'wp_get_image_mime' ) ) {
	function wp_get_image_mime( $file ) {
		$GLOBALS['sd_test_image_mime_calls'][] = $file;
		$info                                  = is_readable( $file ) ? @getimagesize( $file ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		return ( is_array( $info ) && ! empty( $info['mime'] ) ) ? $info['mime'] : false;
	}
}

/*
 * Attachment store for the metadata tests.
 *
 * Seams:
 * - $GLOBALS['sd_test_posts'][ <id> ]     = attachment row (array)
 * - $GLOBALS['sd_test_post_meta'][ <id> ] = array( key => value )
 *
 * wp_update_post() and update_post_meta() follow WordPress core: both expect
 * SLASHED input and strip one level of slashes before saving
 * (wp_insert_post(): `$data = wp_unslash( $data )`; update_metadata():
 * `$meta_value = wp_unslash( $meta_value )`).
 */

if ( ! function_exists( 'wp_slash' ) ) {
	function wp_slash( $value ) {
		if ( is_array( $value ) ) {
			return array_map( 'wp_slash', $value );
		}
		return is_string( $value ) ? addslashes( $value ) : $value;
	}
}
if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( $value ) {
		if ( is_array( $value ) ) {
			return array_map( 'wp_unslash', $value );
		}
		return is_string( $value ) ? stripslashes( $value ) : $value;
	}
}
if ( ! function_exists( 'absint' ) ) {
	function absint( $value ) {
		return abs( (int) $value );
	}
}
if ( ! function_exists( 'sanitize_text_field' ) ) {
	// Core keeps backslashes and quotes; it strips tags and squeezes whitespace.
	function sanitize_text_field( $value ) {
		return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $value ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags
	}
}
if ( ! function_exists( 'wp_kses_post' ) ) {
	// Core keeps backslashes and quotes in allowed post HTML.
	function wp_kses_post( $value ) {
		return (string) $value;
	}
}
if ( ! function_exists( 'get_post' ) ) {
	function get_post( $id ) {
		$row = $GLOBALS['sd_test_posts'][ $id ] ?? null;
		return $row ? (object) $row : null;
	}
}
if ( ! function_exists( 'wp_update_post' ) ) {
	function wp_update_post( $postarr = array(), $wp_error = false ) {
		$GLOBALS['sd_test_update_post_calls'][] = $postarr;
		$id                                     = $postarr['ID'];
		if ( ! isset( $GLOBALS['sd_test_posts'][ $id ] ) ) {
			return 0;
		}
		$GLOBALS['sd_test_posts'][ $id ] = array_merge( $GLOBALS['sd_test_posts'][ $id ], wp_unslash( $postarr ) );
		return $id;
	}
}
if ( ! function_exists( 'update_post_meta' ) ) {
	function update_post_meta( $id, $key, $value ) {
		$GLOBALS['sd_test_post_meta'][ $id ][ $key ] = wp_unslash( $value );
		return true;
	}
}
if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( $id, $key = '', $single = false ) {
		return $GLOBALS['sd_test_post_meta'][ $id ][ $key ] ?? '';
	}
}
if ( ! function_exists( 'wp_get_attachment_url' ) ) {
	function wp_get_attachment_url( $id ) {
		return 'https://shop.test/wp-content/uploads/photo.jpg';
	}
}
if ( ! function_exists( 'wp_get_attachment_image_url' ) ) {
	function wp_get_attachment_image_url( $id, $size = 'thumbnail' ) {
		return 'https://shop.test/wp-content/uploads/photo-' . $size . '.jpg';
	}
}
if ( ! function_exists( 'wp_get_attachment_metadata' ) ) {
	function wp_get_attachment_metadata( $id ) {
		return array(
			'filesize' => 2048,
			'width'    => 800,
			'height'   => 600,
		);
	}
}
if ( ! function_exists( 'size_format' ) ) {
	function size_format( $bytes ) {
		return $bytes . ' B';
	}
}
if ( ! function_exists( 'get_attached_file' ) ) {
	function get_attached_file( $id ) {
		return '/var/www/wp-content/uploads/photo.jpg';
	}
}
if ( ! function_exists( 'rest_ensure_response' ) ) {
	function rest_ensure_response( $data ) {
		return $data;
	}
}

if ( ! class_exists( 'SD_Test_Media_Request' ) ) {
	/** Minimal WP_REST_Request double: params are UNSLASHED, as in WordPress. */
	class SD_Test_Media_Request {
		private $params;

		public function __construct( array $params ) {
			$this->params = $params;
		}

		public function get_param( $key ) {
			return $this->params[ $key ] ?? null;
		}

		public function has_param( $key ) {
			return array_key_exists( $key, $this->params );
		}
	}
}
