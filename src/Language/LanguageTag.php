<?php
/**
 * BCP 47 display-casing for language tags.
 *
 * @package WakaLang
 */

namespace WakaLang\Language;

defined( 'ABSPATH' ) || exit;

/**
 * Renders a stored (always-lowercase, {@see LanguageValidator::sanitize_code()})
 * language code in BCP 47's recommended display casing, without changing what
 * is stored or how codes are matched/looked up.
 *
 * "pt-br" is a valid WakaLang code (URL prefixes and cache keys stay
 * lowercase for backward compatibility), but Google's hreflang guidance and
 * the BCP 47 spec itself recommend `language-Script-REGION` casing
 * (e.g. "pt-BR", "zh-Hant-TW") for anything shown to a reader or another
 * system. This is the single place that reformats a code for that kind of
 * output (`hreflang`, the switcher's `lang`/`hreflang` attributes); internal
 * matching (URL prefixes, `data-wakalang-language`, cookies) must keep using
 * the raw stored code.
 */
class LanguageTag {

	/**
	 * Language(-Script)(-Region) shape: 2-3 letter language, optional 4-letter
	 * script, optional 2-letter region or 3-digit UN M49 region code. Mirrors
	 * {@see LanguageValidator::CODE_PATTERN} (kept as a separate constant since
	 * the two classes serve different concerns: acceptance vs. display).
	 */
	const TAG_PATTERN = '/^([a-z]{2,3})(?:-([a-z]{4}))?(?:-([a-z]{2}|[0-9]{3}))?$/';

	/**
	 * Render a stored language code in canonical BCP 47 display casing.
	 *
	 * A code that does not match the expected shape is returned unchanged
	 * (defensive fallback; every code accepted by {@see LanguageValidator}
	 * matches, so this only matters for data that bypassed validation).
	 *
	 * @param string $code Stored (lowercase) language code, e.g. "pt-br".
	 * @return string e.g. "pt-BR", "zh-Hant-TW", "ja".
	 */
	public static function canonical( $code ) {
		$code = (string) $code;

		if ( ! preg_match( self::TAG_PATTERN, strtolower( $code ), $matches ) ) {
			return $code;
		}

		$out = $matches[1];

		if ( ! empty( $matches[2] ) ) {
			$out .= '-' . ucfirst( $matches[2] );
		}

		if ( ! empty( $matches[3] ) ) {
			$region = $matches[3];
			$out   .= '-' . ( ctype_digit( $region ) ? $region : strtoupper( $region ) );
		}

		return $out;
	}
}
