<?php
/**
 * Bundled flag images for the language switcher.
 *
 * @package WakaLang
 */

namespace WakaLang\Language;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves the URL of a bundled SVG flag for a country code.
 *
 * The images live in `assets/flags/4x3/<country>.svg` (flag-icons 7.8.0, MIT;
 * source and license in `assets/flags/LICENSE.txt`). They are served from the
 * plugin's own directory, so the image flag style makes no external request
 * (PRODUCT_SPEC §2.3). A country without a bundled file resolves to '' and the
 * caller keeps the emoji flag.
 */
class FlagImage {

	/**
	 * Directory of the images, relative to the plugin root.
	 */
	const DIR = 'assets/flags/4x3/';

	/**
	 * Per-request memo of file lookups, keyed by lowercase country code.
	 *
	 * @var array<string,bool>
	 */
	private static $exists = array();

	/**
	 * The URL of the bundled flag image for a country, or ''.
	 *
	 * @param string $country_code ISO 3166-1 alpha-2 code (any case).
	 * @return string
	 */
	public static function url( $country_code ) {
		$country = strtolower( (string) $country_code );
		if ( ! preg_match( '/^[a-z]{2}$/', $country ) || ! defined( 'WAKALANG_PATH' ) || ! defined( 'WAKALANG_PLUGIN_FILE' ) ) {
			return '';
		}

		if ( ! isset( self::$exists[ $country ] ) ) {
			self::$exists[ $country ] = is_readable( WAKALANG_PATH . self::DIR . $country . '.svg' );
		}

		return self::$exists[ $country ] ? plugins_url( self::DIR . $country . '.svg', WAKALANG_PLUGIN_FILE ) : '';
	}
}
