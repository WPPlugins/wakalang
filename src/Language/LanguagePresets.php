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
			'code'        => 'ja',
			'locale'      => 'ja',
			'name'        => 'Japanese',
			'native_name' => '日本語',
		),
		array(
			'code'        => 'en',
			'locale'      => 'en_US',
			'name'        => 'English',
			'native_name' => 'English',
		),
		array(
			'code'        => 'ko',
			'locale'      => 'ko_KR',
			'name'        => 'Korean',
			'native_name' => '한국어',
		),
		array(
			'code'        => 'zh',
			'locale'      => 'zh_CN',
			'name'        => 'Chinese (Simplified)',
			'native_name' => '简体中文',
		),
		array(
			'code'        => 'de',
			'locale'      => 'de_DE',
			'name'        => 'German',
			'native_name' => 'Deutsch',
		),
		array(
			'code'        => 'fr',
			'locale'      => 'fr_FR',
			'name'        => 'French',
			'native_name' => 'Français',
		),
		array(
			'code'        => 'es',
			'locale'      => 'es_ES',
			'name'        => 'Spanish',
			'native_name' => 'Español',
		),
		array(
			'code'        => 'it',
			'locale'      => 'it_IT',
			'name'        => 'Italian',
			'native_name' => 'Italiano',
		),
		array(
			'code'        => 'pt',
			'locale'      => 'pt_PT',
			'name'        => 'Portuguese',
			'native_name' => 'Português',
		),
		array(
			'code'        => 'ru',
			'locale'      => 'ru_RU',
			'name'        => 'Russian',
			'native_name' => 'Русский',
		),
		array(
			'code'        => 'nl',
			'locale'      => 'nl_NL',
			'name'        => 'Dutch',
			'native_name' => 'Nederlands',
		),
		array(
			'code'        => 'sv',
			'locale'      => 'sv_SE',
			'name'        => 'Swedish',
			'native_name' => 'Svenska',
		),
		array(
			'code'        => 'pl',
			'locale'      => 'pl_PL',
			'name'        => 'Polish',
			'native_name' => 'Polski',
		),
		array(
			'code'        => 'tr',
			'locale'      => 'tr_TR',
			'name'        => 'Turkish',
			'native_name' => 'Türkçe',
		),
		array(
			'code'        => 'vi',
			'locale'      => 'vi',
			'name'        => 'Vietnamese',
			'native_name' => 'Tiếng Việt',
		),
		array(
			'code'        => 'th',
			'locale'      => 'th',
			'name'        => 'Thai',
			'native_name' => 'ไทย',
		),
		array(
			'code'        => 'id',
			'locale'      => 'id_ID',
			'name'        => 'Indonesian',
			'native_name' => 'Bahasa Indonesia',
		),
		array(
			'code'        => 'ar',
			'locale'      => 'ar',
			'name'        => 'Arabic',
			'native_name' => 'العربية',
		),
		array(
			'code'        => 'hi',
			'locale'      => 'hi_IN',
			'name'        => 'Hindi',
			'native_name' => 'हिन्दी',
		),
		array(
			'code'        => 'he',
			'locale'      => 'he_IL',
			'name'        => 'Hebrew',
			'native_name' => 'עברית',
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
}
