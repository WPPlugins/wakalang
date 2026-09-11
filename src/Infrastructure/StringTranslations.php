<?php
/**
 * Per-language overrides for the core site "face" fields.
 *
 * @package WakaLang
 */

namespace WakaLang\Infrastructure;

defined( 'ABSPATH' ) || exit;

/**
 * Stores language-specific overrides for the core site "face" fields — the
 * site title (`blogname`), tagline (`blogdescription`), date/time display
 * format, week start day, logo (`custom_logo` theme mod) and site icon
 * (`site_icon` option) — in the autoloaded `wakalang_string_translations`
 * option (PRODUCT_SPEC §3.3, §4.1 "サイト表層設定の言語別上書き", Issue #709).
 *
 * Deliberately scoped to these fields only: arbitrary theme-string scanning
 * and full gettext translation are Pro concerns (§2.5 "all theme strings") and
 * live in a separate store, so this option never grows beyond the site's "face".
 * Logo/site icon store an existing attachment id only — never a duplicate
 * upload (§2.6 media non-goal).
 *
 * The shape is `['<lang>' => ['blogname' => ..., 'custom_logo' => '42', ...]]`,
 * keyed by language code; the default language is never stored here (its values
 * are the originals). {@see \WakaLang\Frontend\StringTranslationFilter} reads it.
 */
class StringTranslations {

	const OPTION = 'wakalang_string_translations';

	/**
	 * The core site fields this store may translate.
	 *
	 * `banner_message` is the per-language text of the visitor-side language
	 * suggestion banner (Issue #710) — not a core "face" field, but it shares
	 * this store's per-language shape (and its Tools screen form), and adding a
	 * second store for one string would duplicate the sanitise/save plumbing
	 * for no benefit.
	 */
	const FIELDS = array( 'blogname', 'blogdescription', 'date_format', 'time_format', 'start_of_week', 'custom_logo', 'site_icon', 'banner_message' );

	/**
	 * Fields holding an attachment id (media reference, not free text).
	 */
	const MEDIA_FIELDS = array( 'custom_logo', 'site_icon' );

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
	 * Keeps only known fields for allowed languages and drops empty/invalid
	 * values (and any language left empty). Text fields go through
	 * sanitize_text_field; {@see MEDIA_FIELDS} are validated as attachment ids;
	 * `start_of_week` is validated as an integer 0-6 (Sunday-Saturday, matching
	 * WordPress core's own convention).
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

				$value = $this->sanitize_field( $field, $fields[ $field ] );

				if ( null !== $value ) {
					$entry[ $field ] = $value;
				}
			}

			if ( ! empty( $entry ) ) {
				$clean[ $code ] = $entry;
			}
		}

		return $clean;
	}

	/**
	 * Sanitise one field's raw value per its type, or null when empty/invalid.
	 *
	 * @param string $field One of self::FIELDS.
	 * @param mixed  $value Untrusted raw value.
	 * @return string|null
	 */
	private function sanitize_field( $field, $value ) {
		// A well-formed POST never nests an array here; a hand-crafted one might
		// (e.g. `custom_logo[]=x`), and absint()/sanitize_text_field() coerce a
		// non-empty array into a plausible-looking scalar instead of rejecting it
		// (absint( array( 'x' ) ) === 1). Reject outright rather than coerce.
		if ( ! is_scalar( $value ) ) {
			return null;
		}

		if ( in_array( $field, self::MEDIA_FIELDS, true ) ) {
			$id = absint( $value );

			return $id > 0 ? (string) $id : null;
		}

		if ( 'start_of_week' === $field ) {
			if ( ! is_numeric( $value ) ) {
				return null;
			}

			$day = (int) $value;

			return ( $day >= 0 && $day <= 6 ) ? (string) $day : null;
		}

		$value = sanitize_text_field( $value );

		return ( '' !== $value ) ? $value : null;
	}
}
