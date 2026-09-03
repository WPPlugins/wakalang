<?php
/**
 * Language code / URL-prefix sanitisation and validation.
 *
 * @package WakaLang
 */

namespace WakaLang\Language;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Neutral, transport-agnostic validators for language codes and URL prefixes.
 *
 * The single home for these rules so every surface — the REST controller, the
 * `wakalang/*` abilities and the `wp wakalang` CLI — depends on this domain layer
 * rather than on each other (previously they reused statics on the REST
 * controller, which inverted the dependency direction).
 */
class LanguageValidator {

	/**
	 * BCP 47-ish language code shape: a 2-3 letter language subtag, an
	 * optional 4-letter script subtag, and an optional 2-letter or 3-digit
	 * region subtag (e.g. "ja", "fil", "pt-BR", "zh-Hant-TW", "sr-Latn-RS").
	 *
	 * `sanitize_code()` always lowercases the stored value ({@see
	 * self::sanitize_code()}), so this pattern's per-subtag case tolerance
	 * only matters when `validate_code()` is called directly on unsanitized
	 * input; every real call site sanitizes first. Use {@see LanguageTag}
	 * to render a stored code back in its recommended display casing.
	 */
	const CODE_PATTERN = '/^[a-z]{2,3}(-[A-Za-z]{4})?(-([A-Za-z]{2}|[0-9]{3}))?$/';

	/**
	 * Sanitize a language code.
	 *
	 * Always lowercases the result (via `sanitize_key()`): WakaLang stores
	 * and matches codes as lowercase for backward compatibility (URL
	 * prefixes, cache keys, existing installs), even when the code carries
	 * a script/region subtag (e.g. "zh-Hant-TW" is stored as "zh-hant-tw").
	 * Use {@see LanguageTag::canonical()} to display it.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function sanitize_code( $value ) {
		return sanitize_key( (string) $value );
	}

	/**
	 * Sanitize a URL prefix into a URL-safe slug.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function sanitize_prefix( $value ) {
		return sanitize_title( (string) $value );
	}

	/**
	 * Sanitize a `text_direction` preference (Issue #707) to one of 'ltr',
	 * 'rtl', or 'auto'. Any other input (including empty) becomes 'auto' —
	 * the safe default that keeps resolving dynamically rather than silently
	 * storing an unrecognised value.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function sanitize_text_direction( $value ) {
		$value = sanitize_key( (string) $value );

		return in_array( $value, array( 'ltr', 'rtl', 'auto' ), true ) ? $value : 'auto';
	}

	/**
	 * Validate a language code.
	 *
	 * @param mixed $value Candidate code.
	 * @return true|WP_Error
	 */
	public static function validate_code( $value ) {
		if ( is_string( $value ) && preg_match( self::CODE_PATTERN, $value ) ) {
			return true;
		}

		return new WP_Error(
			'wakalang_invalid_code',
			__( 'Language code must look like "ja", "pt-br", or "zh-hant-tw" (language, optional 4-letter script, optional 2-letter/3-digit region; always stored lowercase).', 'wakalang' ),
			array( 'status' => 400 )
		);
	}

	/**
	 * Validate a URL prefix.
	 *
	 * @param mixed $value Candidate prefix.
	 * @return true|WP_Error
	 */
	public static function validate_prefix( $value ) {
		if ( is_string( $value ) && '' !== self::sanitize_prefix( $value ) ) {
			return true;
		}

		return new WP_Error(
			'wakalang_invalid_prefix',
			__( 'URL prefix must be a non-empty URL-safe slug.', 'wakalang' ),
			array( 'status' => 400 )
		);
	}
}
