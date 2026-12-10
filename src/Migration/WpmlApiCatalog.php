<?php
/**
 * The WPML APIs that site code commonly calls, and their WakaLang replacements.
 *
 * @package WakaLang
 */

namespace WakaLang\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * A fixed catalogue of WPML API symbols (W16).
 *
 * Shared by the usage scanner (which suggests a replacement for every usage it
 * reports) and the compatibility layer (whose supported symbols are exactly
 * the ones flagged `compat` here), so the two can never disagree about what
 * keeps working after WPML is deactivated.
 */
final class WpmlApiCatalog {

	const KIND_FILTER    = 'filter';
	const KIND_ACTION    = 'action';
	const KIND_HOOK      = 'hook';
	const KIND_FUNCTION  = 'function';
	const KIND_SHORTCODE = 'shortcode';
	const KIND_CONSTANT  = 'constant';
	const KIND_WIDGET    = 'widget';

	/**
	 * Widget setting: WPML's per-widget display language (W20).
	 */
	const WIDGET_LANGUAGE = 'wpml_language';

	/**
	 * Widget setting: a navigation menu widget, which WPML rendered with the
	 * current language's translated menu (W20).
	 */
	const WIDGET_NAV_MENU = 'nav_menu';

	/**
	 * A block attribute WPML reads, such as `"wpml_language":"en"` (W19).
	 */
	const KIND_BLOCK_ATTRIBUTE = 'block_attribute';

	/**
	 * The symbols the compatibility layer provides, keyed by symbol.
	 *
	 * @var array<string,true>
	 */
	const COMPAT_SYMBOLS = array(
		'wpml_current_language'         => true,
		'wpml_default_language'         => true,
		'wpml_object_id'                => true,
		'icl_object_id'                 => true,
		'wpml_element_language_code'    => true,
		'ICL_LANGUAGE_CODE'             => true,
		'wpml_language_selector_widget' => true,
		'wpml_language'                 => true,
	);

	/**
	 * The actions the compatibility layer answers when site code fires them
	 * with `do_action()` (W22).
	 *
	 * @var array<string,true>
	 */
	const COMPAT_ACTIONS = array(
		'wpml_add_language_selector' => true,
	);

	/**
	 * Whether the compatibility layer provides a symbol used as $kind.
	 *
	 * A filter is provided only where it is applied (`apply_filters`): a site
	 * callback added to a WPML hook (`add_filter( 'wpml_…' )`) never runs once
	 * WPML is gone, because WakaLang does not fire WPML's hooks.
	 *
	 * @param string $symbol Symbol as written in the code.
	 * @param string $kind   One of the KIND_* constants.
	 * @return bool
	 */
	public static function is_compat( $symbol, $kind ) {
		if ( self::KIND_WIDGET === $kind ) {
			return self::WIDGET_LANGUAGE === $symbol || self::WIDGET_NAV_MENU === $symbol;
		}

		if ( self::KIND_ACTION === $kind ) {
			return isset( self::COMPAT_ACTIONS[ (string) $symbol ] );
		}

		if ( self::KIND_HOOK === $kind ) {
			return false;
		}

		return isset( self::COMPAT_SYMBOLS[ (string) $symbol ] );
	}

	/**
	 * The WakaLang replacement to suggest for a symbol.
	 *
	 * @param string $symbol Symbol as written in the code.
	 * @param string $kind   One of the KIND_* constants.
	 * @return string
	 */
	public static function replacement( $symbol, $kind ) {
		$symbol = (string) $symbol;

		if ( self::KIND_WIDGET === $kind ) {
			if ( self::WIDGET_LANGUAGE === $symbol ) {
				return __( 'The WPML compatibility layer shows the widget only in its language; without it the widget shows in every language.', 'wakalang' );
			}
			if ( self::WIDGET_NAV_MENU === $symbol ) {
				return __( 'The WPML compatibility layer shows the menu\'s translation (linked menus, see Tools → Menu sync); without it every language shows this menu.', 'wakalang' );
			}
		}

		$map = self::replacements();

		if ( isset( $map[ $symbol ] ) ) {
			return $map[ $symbol ];
		}

		if ( self::KIND_HOOK === $kind ) {
			return __( 'WakaLang does not fire WPML hooks; move this callback to a WakaLang hook (docs/HOOKS.md).', 'wakalang' );
		}

		return __( 'No direct WakaLang equivalent; review this code manually.', 'wakalang' );
	}

	/**
	 * Known symbol => replacement text.
	 *
	 * @return array<string,string>
	 */
	private static function replacements() {
		$current  = 'wakalang_get_current_language()';
		$switcher = '[wakalang_switcher] / wakalang_language_switcher()';
		$list     = 'wakalang_get_supported_languages()';
		$compat   = __( 'Provided by the WPML compatibility layer; no public WakaLang function yet.', 'wakalang' );

		return array(
			'wpml_current_language'         => $current,
			'ICL_LANGUAGE_CODE'             => $current,
			'wpml_default_language'         => __( 'wakalang_get_supported_languages() (the entry with is_default)', 'wakalang' ),
			'wpml_object_id'                => $compat,
			'icl_object_id'                 => $compat,
			'wpml_element_language_code'    => $compat,
			'wpml_language_selector_widget' => '[wakalang_switcher]',
			'wpml_language'                 => __( 'Block shown in one language only: kept by the WPML compatibility layer; without it, keep one block per language page or template part.', 'wakalang' ),
			'wpml_language_switcher'        => $switcher,
			'wpml_add_language_selector'    => $switcher,
			'wpml_footer_language_selector' => $switcher,
			'icl_language_selector'         => $switcher,
			'wpml_active_languages'         => $list,
			'icl_get_languages'             => $list,
			'ICL_LANGUAGE_NAME'             => $list,
			'ICL_LANGUAGE_NAME_EN'          => $list,
			'wpml_permalink'                => __( 'get_permalink() of the translated post (WakaLang localizes permalinks)', 'wakalang' ),
			'icl_t'                         => __( 'gettext, or Tools → String translations for the site title and tagline', 'wakalang' ),
			'icl_register_string'           => __( 'gettext, or Tools → String translations for the site title and tagline', 'wakalang' ),
			'wpml_translate_single_string'  => __( 'gettext, or Tools → String translations for the site title and tagline', 'wakalang' ),
			'wpml_register_single_string'   => __( 'gettext, or Tools → String translations for the site title and tagline', 'wakalang' ),
		);
	}
}
