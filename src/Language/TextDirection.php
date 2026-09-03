<?php
/**
 * Text-direction resolution for languages.
 *
 * @package WakaLang
 */

namespace WakaLang\Language;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves an effective 'ltr'/'rtl' direction for a configured language
 * without any external lookup or WordPress language-pack dependency (Issue
 * #707, PRODUCT_SPEC §2.3): `<html dir>` must be correct even when the
 * language's `.mo` file (which is what WordPress core's own `is_rtl()`
 * keys off) is not installed.
 *
 * Mirrors {@see Flag}: a small primary-subtag map covering well-known RTL
 * scripts, used both as the runtime fallback when a language is left on
 * 'auto' and as the heuristic the Multilingual Doctor compares a language's
 * *declared* direction against.
 */
class TextDirection {

	/**
	 * Primary-subtag heuristic for scripts written right-to-left.
	 *
	 * Deliberately broader than {@see LanguagePresets} (which only tags Arabic
	 * and Hebrew): a language added with a code/locale outside the preset list
	 * — e.g. Persian, Urdu, or Central Kurdish — still resolves correctly on
	 * 'auto' rather than silently defaulting to 'ltr'.
	 *
	 * @var array<string,bool>
	 */
	private static $rtl_primary_subtags = array(
		'ar'  => true, // Arabic.
		'he'  => true, // Hebrew.
		'fa'  => true, // Persian/Farsi.
		'ur'  => true, // Urdu.
		'ps'  => true, // Pashto.
		'sd'  => true, // Sindhi.
		'ckb' => true, // Central Kurdish (Sorani).
		'dv'  => true, // Divehi.
		'yi'  => true, // Yiddish.
		'ug'  => true, // Uyghur.
	);

	/**
	 * The primary language subtag of a locale (preferred) or code.
	 *
	 * @param string $locale WordPress locale (e.g. "ar", "he_IL").
	 * @param string $code   Language code fallback (e.g. "ar", "pt-BR").
	 * @return string Lowercase primary subtag, or '' when both are empty.
	 */
	public static function primary_subtag( $locale, $code = '' ) {
		$source   = '' !== (string) $locale ? $locale : $code;
		$segments = array_values( array_filter( preg_split( '/[_-]/', (string) $source ) ) );

		return isset( $segments[0] ) ? strtolower( $segments[0] ) : '';
	}

	/**
	 * Heuristic-only direction guess from a code/locale, ignoring any stored
	 * preference. Unresolvable languages default to 'ltr' (the vastly more
	 * common script).
	 *
	 * @param string $locale WordPress locale.
	 * @param string $code   Language code fallback.
	 * @return string 'ltr' or 'rtl'.
	 */
	public static function guess( $locale, $code = '' ) {
		$subtag = self::primary_subtag( $locale, $code );

		return isset( self::$rtl_primary_subtags[ $subtag ] ) ? 'rtl' : 'ltr';
	}

	/**
	 * The default `text_direction` to store for a newly-created language when
	 * the caller didn't supply one explicitly (Issue #707's "LanguagePresets
	 * から既定値を導出").
	 *
	 * Prefers the code's {@see LanguagePresets} entry (curated, so a known
	 * language is stored with an explicit, declared direction rather than
	 * 'auto') and falls back to {@see self::guess()} for a code outside the
	 * preset list.
	 *
	 * @param string $code Language code.
	 * @return string 'ltr' or 'rtl'.
	 */
	public static function default_for_code( $code ) {
		$preset = LanguagePresets::text_direction_for_code( $code );

		return '' !== $preset ? $preset : self::guess( '', $code );
	}

	/**
	 * The heuristic-only direction guess for a configured language, ignoring
	 * its stored `text_direction` preference. Used by the Multilingual Doctor
	 * to notice an RTL language whose direction was never explicitly declared.
	 *
	 * @param Language $language Language value object.
	 * @return string 'ltr' or 'rtl'.
	 */
	public static function for_language( Language $language ) {
		return self::guess( $language->locale(), $language->code() );
	}

	/**
	 * The effective direction to render for a configured language: the stored
	 * preference when it is an explicit 'ltr'/'rtl', otherwise the heuristic
	 * guess (covers 'auto' and any legacy/invalid stored value).
	 *
	 * @param Language $language Language value object.
	 * @return string 'ltr' or 'rtl'.
	 */
	public static function resolve( Language $language ) {
		$mode = $language->text_direction();

		if ( 'ltr' === $mode || 'rtl' === $mode ) {
			return $mode;
		}

		return self::for_language( $language );
	}
}
