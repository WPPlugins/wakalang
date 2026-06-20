<?php
/**
 * Per-language translations for the core site "face" strings.
 *
 * @package WakaLang
 */

namespace WakaLang\Infrastructure;

defined( 'ABSPATH' ) || exit;

/**
 * Stores language-specific overrides for the two core site strings — the site
 * title (`blogname`) and tagline (`blogdescription`) — in the autoloaded
 * `wakalang_string_translations` option (PRODUCT_SPEC §3.3).
 *
 * Deliberately scoped to these two fields only: arbitrary theme-string scanning
 * and full gettext translation are Pro concerns (§2.5 "all theme strings") and
 * live in a separate store, so this option never grows beyond the site's "face".
 *
 * The shape is `['<lang>' => ['blogname' => ..., 'blogdescription' => ...]]`,
 * keyed by language code; the default language is never stored here (its strings
 * are the originals). {@see \WakaLang\Frontend\StringTranslationFilter} reads it.
 */
class StringTranslations {

	const OPTION = 'wakalang_string_translations';

	/**
	 * The core site fields this store may translate.
	 */
	const FIELDS = array( 'blogname', 'blogdescription' );

	/**
	 * Read the raw (already-sanitised on write) translation map.
	 *
	 * @return array<string,array<string,string>>
	 */
	public function get_all() {
		$saved = get_option( self::OPTION, array() );

		return is_array( $saved ) ? $saved : array();
	}

	/**
	 * Resolve one field's translation for a language, or null when absent.
	 *
	 * @param string $language_code Target language code.
	 * @param string $field         One of self::FIELDS.
	 * @return string|null Non-empty translation, or null.
	 */
	public function get( $language_code, $field ) {
		$all  = $this->get_all();
		$code = (string) $language_code;

		if ( isset( $all[ $code ][ $field ] ) && '' !== $all[ $code ][ $field ] ) {
			return (string) $all[ $code ][ $field ];
		}

		return null;
	}

	/**
	 * Persist the translation map after sanitising.
	 *
	 * @param array<string,mixed> $raw           Untrusted translation map.
	 * @param array<int,string>   $allowed_codes Language codes that may be stored
	 *                                           (typically the enabled, non-default
	 *                                           languages).
	 * @return void
	 */
	public function update( array $raw, array $allowed_codes ) {
		// Autoloaded: read on (almost) every front-end request via the
		// option_blogname / option_blogdescription filters.
		update_option( self::OPTION, $this->sanitize( $raw, $allowed_codes ), true );
	}

	/**
	 * Sanitise an untrusted translation map.
	 *
	 * Keeps only known fields for allowed languages, runs each value through
	 * sanitize_text_field, and drops empty values (and any language left empty).
	 *
	 * @param array<string,mixed> $raw           Untrusted translation map.
	 * @param array<int,string>   $allowed_codes Language codes that may be stored.
	 * @return array<string,array<string,string>>
	 */
	public function sanitize( array $raw, array $allowed_codes ) {
		$allowed = array();
		foreach ( $allowed_codes as $code ) {
			$allowed[ sanitize_key( $code ) ] = true;
		}

		$clean = array();

		foreach ( $raw as $code => $fields ) {
			$code = sanitize_key( $code );

			if ( '' === $code || ! isset( $allowed[ $code ] ) || ! is_array( $fields ) ) {
				continue;
			}

			$entry = array();

			foreach ( self::FIELDS as $field ) {
				if ( ! isset( $fields[ $field ] ) ) {
					continue;
				}

				$value = sanitize_text_field( $fields[ $field ] );

				if ( '' !== $value ) {
					$entry[ $field ] = $value;
				}
			}

			if ( ! empty( $entry ) ) {
				$clean[ $code ] = $entry;
			}
		}

		return $clean;
	}
}
