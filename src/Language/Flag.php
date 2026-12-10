<?php
/**
 * Flag emoji resolution for languages.
 *
 * @package WakaLang
 */

namespace WakaLang\Language;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves a country/region flag emoji for a configured language without
 * external requests (PRODUCT_SPEC §2.3). The bundled flag images used by the
 * switcher's image flag style are resolved by {@see FlagImage} from the same
 * country code.
 *
 * A flag is a pair of Unicode "regional indicator symbols" derived from the
 * language's ISO 3166-1 alpha-2 country code. The country is taken from the
 * locale's region subtag when present (e.g. `en_US` → US); otherwise it falls
 * back to a small primary-language → country map. When neither resolves, an
 * empty string is returned and the switcher degrades to a text label.
 */
class Flag {

	/**
	 * Primary-subtag fallback when a locale carries no region (e.g. `ja` → JP).
	 *
	 * Intentionally small: common languages only. Unknown languages resolve to
	 * an empty flag and the switcher shows the text label instead.
	 *
	 * @var array<string,string>
	 */
	private static $language_country = array(
		'ja' => 'JP',
		'en' => 'US',
		'ko' => 'KR',
		'zh' => 'CN',
		'de' => 'DE',
		'fr' => 'FR',
		'es' => 'ES',
		'it' => 'IT',
		'pt' => 'PT',
		'ru' => 'RU',
		'nl' => 'NL',
		'sv' => 'SE',
		'pl' => 'PL',
		'tr' => 'TR',
		'vi' => 'VN',
		'th' => 'TH',
		'id' => 'ID',
		'ar' => 'SA',
		'hi' => 'IN',
		'he' => 'IL',
		'el' => 'GR',
		'cs' => 'CZ',
		'da' => 'DK',
		'fi' => 'FI',
		'nb' => 'NO',
		'no' => 'NO',
		'uk' => 'UA',
		'ro' => 'RO',
		'hu' => 'HU',
	);

	/**
	 * The flag emoji for a configured language, or '' when unresolvable.
	 *
	 * @param Language $language Language value object.
	 * @return string
	 */
	public static function for_language( Language $language ) {
		return self::emoji( self::country_code( $language->locale(), $language->code() ) );
	}

	/**
	 * The country code of a language's flag, with the English flag choice
	 * applied.
	 *
	 * `$english` is the `switcher_flag_english` setting: `locale` (default)
	 * keeps the country from the locale (`en_US` → US), `us` and `gb` show
	 * that flag for the language whose code is `en`. Regional English codes
	 * (`en-gb`, `en-au`) always keep their own region.
	 *
	 * @param Language $language Language value object.
	 * @param string   $english  `locale`, `us` or `gb`.
	 * @return string Uppercase ISO 3166-1 alpha-2 code, or '' when unresolvable.
	 */
	public static function country_for_language( Language $language, $english = 'locale' ) {
		if ( 'en' === strtolower( $language->code() ) && in_array( $english, array( 'us', 'gb' ), true ) ) {
			return strtoupper( $english );
		}

		return self::country_code( $language->locale(), $language->code() );
	}

	/**
	 * The flag emoji for a language, or its display name when the flag can't
	 * be resolved (an unmapped language, or a hyphenated code with no locale
	 * to carry the region).
	 *
	 * The single fallback shared by every screen that shows a per-language
	 * marker (post list, term list, post-editor meta box) so a language never
	 * disappears merely because it has no flag (#441).
	 *
	 * @param Language $language Language value object.
	 * @return string Never ''; a language always has at least a code to fall back to.
	 */
	public static function for_language_or_label( Language $language ) {
		$flag = self::for_language( $language );

		return '' !== $flag ? $flag : $language->display_name();
	}

	/**
	 * Resolve a 2-letter country code from a locale (preferred) or language code.
	 *
	 * @param string $locale WordPress locale (e.g. "en_US", "pt-BR", "ja").
	 * @param string $code   Language code fallback (e.g. "ja").
	 * @return string Uppercase ISO 3166-1 alpha-2 code, or '' when unresolvable.
	 */
	public static function country_code( $locale, $code = '' ) {
		$segments = array_values( array_filter( preg_split( '/[_-]/', (string) $locale ) ) );

		$has_script = false;

		// A region subtag is a 2-letter segment after the primary language
		// subtag; it always wins over a script subtag (4 letters, e.g.
		// "Hant"), which is only noted here to gate the fallback below.
		foreach ( array_slice( $segments, 1 ) as $segment ) {
			if ( preg_match( '/^[A-Za-z]{2}$/', $segment ) ) {
				return strtoupper( $segment );
			}

			if ( preg_match( '/^[A-Za-z]{4}$/', $segment ) ) {
				$has_script = true;
			}
		}

		// A script subtag without a region (e.g. "zh-Hant") names a real
		// language variant, not necessarily the primary language's usual
		// country (Traditional Chinese is not Mainland China), so guessing a
		// flag from the bare primary subtag here would be misleading; the
		// caller falls back to a text label instead (Issue #708).
		if ( $has_script ) {
			return '';
		}

		// No region or script in the locale: fall back to the primary subtag, then the code.
		$primary = isset( $segments[0] ) ? strtolower( $segments[0] ) : strtolower( (string) $code );

		if ( isset( self::$language_country[ $primary ] ) ) {
			return self::$language_country[ $primary ];
		}

		$code = strtolower( (string) $code );

		return isset( self::$language_country[ $code ] ) ? self::$language_country[ $code ] : '';
	}

	/**
	 * Build a flag emoji from a 2-letter country code.
	 *
	 * @param string $country_code ISO 3166-1 alpha-2 code.
	 * @return string Two regional indicator symbols, or '' for invalid input.
	 */
	public static function emoji( $country_code ) {
		$country_code = strtoupper( (string) $country_code );

		if ( ! preg_match( '/^[A-Z]{2}$/', $country_code ) ) {
			return '';
		}

		$emoji = '';

		for ( $i = 0; $i < 2; $i++ ) {
			// Regional indicator A (U+1F1E6) maps to ASCII 'A'.
			$codepoint = 0x1F1E6 + ( ord( $country_code[ $i ] ) - ord( 'A' ) );
			$emoji    .= self::codepoint_to_utf8( $codepoint );
		}

		return $emoji;
	}

	/**
	 * Encode a Unicode code point as a UTF-8 byte sequence.
	 *
	 * Avoids depending on the mbstring extension (mb_chr) so the unit suite and
	 * lean WordPress installs behave identically.
	 *
	 * @param int $codepoint Unicode code point.
	 * @return string
	 */
	private static function codepoint_to_utf8( $codepoint ) {
		if ( $codepoint < 0x80 ) {
			return chr( $codepoint );
		}

		if ( $codepoint < 0x800 ) {
			return chr( 0xC0 | ( $codepoint >> 6 ) )
				. chr( 0x80 | ( $codepoint & 0x3F ) );
		}

		if ( $codepoint < 0x10000 ) {
			return chr( 0xE0 | ( $codepoint >> 12 ) )
				. chr( 0x80 | ( ( $codepoint >> 6 ) & 0x3F ) )
				. chr( 0x80 | ( $codepoint & 0x3F ) );
		}

		return chr( 0xF0 | ( $codepoint >> 18 ) )
			. chr( 0x80 | ( ( $codepoint >> 12 ) & 0x3F ) )
			. chr( 0x80 | ( ( $codepoint >> 6 ) & 0x3F ) )
			. chr( 0x80 | ( $codepoint & 0x3F ) );
	}
}
