<?php
/**
 * WPML's per-language display setting ("Display on language").
 *
 * @package WakaLang
 */

namespace WakaLang\Integrations;

defined( 'ABSPATH' ) || exit;

/**
 * Decides whether content limited to languages by WPML is shown (W19 / W20).
 *
 * WPML stores the language a block or a legacy widget is displayed on as
 * `wpml_language`: a block keeps it in its comment attributes
 * (`<!-- wp:group {"wpml_language":"en"} -->`), a widget in its instance
 * settings. The value is a WPML language code, or `all` for every language.
 * WakaLang keeps WPML's language codes when it migrates a site, so the value is
 * compared with the current language code as is (case aside).
 *
 * Shared by {@see WpmlBlockLanguageFilter} (blocks) and the legacy navigation
 * menu widget support, so the two follow the same rule:
 *
 * - no value, an empty value or `all`: shown in every language;
 * - a language code: shown only when it is the current language;
 * - several codes (an array, or a comma-separated string, accepted defensively):
 *   shown when the current language is one of them.
 */
final class WpmlLanguageVisibility {

	/**
	 * WPML's attribute / instance key.
	 */
	const KEY = 'wpml_language';

	/**
	 * WPML's value for "every language".
	 */
	const ALL = 'all';

	/**
	 * Whether content with this `wpml_language` value is shown in $current_language.
	 *
	 * @param mixed  $value            The stored `wpml_language` value (null when absent).
	 * @param string $current_language The current language code.
	 * @return bool
	 */
	public static function is_visible( $value, string $current_language ): bool {
		$codes = self::codes( $value );

		if ( array() === $codes || in_array( self::ALL, $codes, true ) ) {
			return true;
		}

		return in_array( strtolower( trim( $current_language ) ), $codes, true );
	}

	/**
	 * Whether a value limits the content to some languages (not every language).
	 *
	 * @param mixed $value The stored `wpml_language` value.
	 * @return bool
	 */
	public static function is_restricted( $value ): bool {
		$codes = self::codes( $value );

		return array() !== $codes && ! in_array( self::ALL, $codes, true );
	}

	/**
	 * The lower-cased language codes named by a value.
	 *
	 * @param mixed $value The stored `wpml_language` value.
	 * @return array<int,string>
	 */
	private static function codes( $value ): array {
		if ( is_string( $value ) ) {
			$value = explode( ',', $value );
		} elseif ( ! is_array( $value ) ) {
			return array();
		}

		$codes = array();
		foreach ( $value as $code ) {
			if ( ! is_string( $code ) ) {
				continue;
			}
			$code = strtolower( trim( $code ) );
			if ( '' !== $code ) {
				$codes[] = $code;
			}
		}

		return $codes;
	}
}
