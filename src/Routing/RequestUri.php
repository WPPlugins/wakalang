<?php
/**
 * Reads the raw request URI without destroying percent-encoded octets.
 *
 * @package WakaLang
 */

namespace WakaLang\Routing;

defined( 'ABSPATH' ) || exit;

/**
 * `sanitize_text_field()` removes every `%XX` octet sequence, so running it over
 * `REQUEST_URI` turns `/gemini%e3%82%a8.../` into `/gemini/`. Sites with
 * non-ASCII (percent-encoded) slugs then emitted hreflang / switcher URLs that
 * 404 or redirect elsewhere (Issue #889). The request URI is a URL, not free
 * text: it only needs control characters and markup removed, and is always
 * emitted through `esc_url()` / parsed with `wp_parse_url()`.
 */
final class RequestUri {

	/**
	 * The request URI, unslashed and stripped of control characters and tags,
	 * with percent-encoded octets preserved.
	 *
	 * @param string $fallback Value used when REQUEST_URI is not set.
	 * @return string
	 */
	public static function current( $fallback = '/' ) {
		if ( ! isset( $_SERVER['REQUEST_URI'] ) ) {
			return $fallback;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized below; sanitize_text_field() would drop %XX octets.
		$uri = wp_unslash( $_SERVER['REQUEST_URI'] );
		$uri = is_string( $uri ) ? $uri : '';
		$uri = wp_strip_all_tags( $uri );

		return (string) preg_replace( '/[\x00-\x1F\x7F]/', '', $uri );
	}
}
