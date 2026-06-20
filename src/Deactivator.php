<?php
/**
 * Deactivation routine.
 *
 * @package WakaLang
 */

namespace WakaLang;

defined( 'ABSPATH' ) || exit;

/**
 * Runs on plugin deactivation. Removes rewrite rules but preserves all data.
 */
class Deactivator {

	/**
	 * Deactivate the plugin.
	 *
	 * @return void
	 */
	public static function deactivate() {
		flush_rewrite_rules();
	}
}
