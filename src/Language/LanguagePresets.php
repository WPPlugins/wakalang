<?php
/**
 * Common-language autocomplete data for the Languages admin screen.
 *
 * @package WakaLang
 */

namespace WakaLang\Language;

defined( 'ABSPATH' ) || exit;

/**
 * A small, static list of code/locale/name/native_name presets rendered as
 * `<datalist>` options (PRODUCT_SPEC §9.2, Issue #440) so adding a common
 * language doesn't require hand-typing its WordPress locale.
 *
 * Deliberately mirrors {@see Flag}'s primary-subtag map: a preset added
 * as-is always resolves a flag emoji too, without a separate flag field.
 */
class LanguagePresets {

	/**
	 * The preset rows.
	 *
	 * @var array<int,array<string,string>>
	 */
	private static $presets = array(
		array(
			'code'           => 'ja',
			'locale'         => 'ja',
			'name'           => 'Japanese',
			'native_name'    => '日本語',
			'text_direction' => 'ltr',
		),
		array(
			'code'           => 'en',
			'locale'         => 'en_US',
			'name'           => 'English',
			'native_name'    => 'English',
			'text_direction' => 'ltr',
		),
		array(
			'code'           => 'ko',
			'locale'         => 'ko_KR',
			'name'           => 'Korean',
			'native_name'    => '한국어',
			'text_direction' => 'ltr',
		),
		array(
			'code'           => 'zh',
			'locale'         => 'zh_CN',
			'name'           => 'Chinese (Simplified)',
			'native_name'    => '简体中文',
			'text_direction' => 'ltr',
		),
		array(
			'code'           => 'zh-hans',
			'locale'         => 'zh_CN',
			'name'           => 'Chinese (Simplified, zh-hans prefix)',
			'native_name'    => '简体中文',
			'text_direction' => 'ltr',
		),
		array(
			'code'           => 'zh-hant',
			'locale'         => 'zh_TW',
			'name'           => 'Chinese (Traditional, zh-hant prefix)',
			'native_name'    => '繁體中文',
			'text_direction' => 'ltr',
		),
		array(
			'code'           => 'de',
			'locale'         => 'de_DE',
			'name'           => 'German',
			'native_name'    => 'Deutsch',
			'text_direction' => 'ltr',
		),
		array(
			'code'           => 'fr',
			'locale'         => 'fr_FR',
			'name'           => 'French',
			'native_name'    => 'Français',
			'text_direction' => 'ltr',
		),
		array(
			'code'           => 'es',
			'locale'         => 'es_ES',
			'name'           => 'Spanish',
			'native_name'    => 'Español',
			'text_direction' => 'ltr',
		),
		array(
			'code'           => 'it',
			'locale'         => 'it_IT',
			'name'           => 'Italian',
			'native_name'    => 'Italiano',
			'text_direction' => 'ltr',
		),
		array(
			'code'           => 'pt',
			'locale'         => 'pt_PT',
			'name'           => 'Portuguese',
			'native_name'    => 'Português',
			'text_direction' => 'ltr',
		),
		array(
			'code'           => 'ru',
			'locale'         => 'ru_RU',
			'name'           => 'Russian',
			'native_name'    => 'Русский',
			'text_direction' => 'ltr',
		),
		array(
			'code'           => 'nl',
			'locale'         => 'nl_NL',
			'name'           => 'Dutch',
			'native_name'    => 'Nederlands',
			'text_direction' => 'ltr',
		),
		array(
			'code'           => 'sv',
			'locale'         => 'sv_SE',
			'name'           => 'Swedish',
			'native_name'    => 'Svenska',
			'text_direction' => 'ltr',
		),
		array(
			'code'           => 'pl',
			'locale'         => 'pl_PL',
			'name'           => 'Polish',
			'native_name'    => 'Polski',
			'text_direction' => 'ltr',
		),
		array(
			'code'           => 'tr',
			'locale'         => 'tr_TR',
			'name'           => 'Turkish',
			'native_name'    => 'Türkçe',
			'text_direction' => 'ltr',
		),
		array(
			'code'           => 'vi',
			'locale'         => 'vi',
			'name'           => 'Vietnamese',
			'native_name'    => 'Tiếng Việt',
			'text_direction' => 'ltr',
		),
		array(
			'code'           => 'th',
			'locale'         => 'th',
			'name'           => 'Thai',
			'native_name'    => 'ไทย',
			'text_direction' => 'ltr',
		),
		array(
			'code'           => 'id',
			'locale'         => 'id_ID',
			'name'           => 'Indonesian',
			'native_name'    => 'Bahasa Indonesia',
			'text_direction' => 'ltr',
		),
		array(
			'code'           => 'ar',
			'locale'         => 'ar',
			'name'           => 'Arabic',
			'native_name'    => 'العربية',
			'text_direction' => 'rtl',
		),
		array(
			'code'           => 'hi',
			'locale'         => 'hi_IN',
			'name'           => 'Hindi',
			'native_name'    => 'हिन्दी',
			'text_direction' => 'ltr',
		),
		array(
			'code'           => 'he',
			'locale'         => 'he_IL',
			'name'           => 'Hebrew',
			'native_name'    => 'עברית',
			'text_direction' => 'rtl',
		),
	);

	/**
	 * The preset list.
	 *
	 * @return array<int,array<string,string>>
	 */
	public static function all() {
		return self::$presets;
	}

	/**
	 * The preset text direction for a language code (Issue #707), or '' when the
	 * code isn't a known preset. {@see TextDirection::default_for_code()} is the
	 * single caller: it derives the default `text_direction` a newly-created
	 * language is stored with when the caller didn't supply one explicitly,
	 * falling back to a broader RTL heuristic for codes outside this list.
	 *
	 * @param string $code Language code.
	 * @return string 'ltr', 'rtl', or '' when unknown.
	 */
	public static function text_direction_for_code( $code ) {
		foreach ( self::$presets as $preset ) {
			if ( $preset['code'] === (string) $code ) {
				return $preset['text_direction'];
			}
		}

		return '';
	}
}
