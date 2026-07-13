<?php
/**
 * Detects a third-party gettext string-translation plugin (Loco Translate).
 *
 * @package WakaLang
 */

namespace WakaLang\Diagnostics;

defined( 'ABSPATH' ) || exit;

/**
 * A tiny, injectable seam — mirroring {@see SeoEnvironment} — so the string
 * translation guidance can tell whether Loco Translate is active without hard
 * `defined()`/`function_exists()` calls scattered through the check, and stays
 * unit-testable without loading the real plugin. WakaLang never depends on Loco
 * Translate; this only shifts the guidance from "consider installing" to "these
 * two plugins share the work" when the user already has it.
 */
class StringTranslationEnvironment {

	/**
	 * Whether Loco Translate is active.
	 *
	 * Detected from its bootstrap symbols (`loco.php` defines the constant and
	 * the function), never by calling into the plugin.
	 *
	 * @return bool
	 */
	public function loco_translate_active() {
		return defined( 'LOCO_LANG_DIR' ) || function_exists( 'loco_plugin_version' );
	}

	/**
	 * The public WordPress.org page for Loco Translate.
	 *
	 * Used only as an explicit, neutral pointer in the guidance copy — WakaLang
	 * never installs or activates it.
	 *
	 * @return string
	 */
	public function loco_translate_url() {
		return 'https://wordpress.org/plugins/loco-translate/';
	}
}
