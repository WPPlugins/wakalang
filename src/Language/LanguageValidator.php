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
	 * RFC-ish language code shape (e.g. "ja", "en", "pt-BR", "fil").
	 */
	const CODE_PATTERN = '/^[a-z]{2,3}(-[a-zA-Z]{2,4})?$/';

	/**
	 * Sanitize a language code.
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
			__( 'Language code must look like "ja", "en", or "pt-BR".', 'wakalang' ),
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
