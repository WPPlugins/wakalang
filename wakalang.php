<?php
/**
 * WakaLang — a lightweight multilingual plugin for WordPress.
 *
 * @package WakaLang
 *
 * @wordpress-plugin
 * Plugin Name:       WakaLang
 * Description:       Keep visitors in their language. URL-prefix language routing, hreflang, and a language switcher for WordPress.
 * Version:           0.6.14
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            Wakalab
 * Author URI:        https://wakalab.dev
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wakalang
 * Domain Path:       /languages
 */

defined( 'ABSPATH' ) || exit;

define( 'WAKALANG_VERSION', '0.6.14' );
// Schema version for the custom translations table; bump only on schema changes
// (independent of the plugin version, and not part of the version-sync check).
define( 'WAKALANG_DB_VERSION', '2' );
define( 'WAKALANG_PLUGIN_FILE', __FILE__ );
define( 'WAKALANG_PATH', plugin_dir_path( __FILE__ ) );
define( 'WAKALANG_URL', plugin_dir_url( __FILE__ ) );
define( 'WAKALANG_BASENAME', plugin_basename( __FILE__ ) );
define( 'WAKALANG_SLUG', 'wakalang' );

// Runtime autoloading: the distributed plugin ships its own PSR-4 autoloader
// and does NOT depend on the Composer vendor/ tree (dev-only).
require_once WAKALANG_PATH . 'src/autoload.php';
require_once WAKALANG_PATH . 'src/Api/functions.php';

/*
 * Load translations. WordPress.org-hosted translations under WP_LANG_DIR are
 * loaded just-in-time, but the .mo files WakaLang bundles in /languages live in
 * the plugin's own directory, which JIT does NOT scan — WP_Textdomain_Registry
 * only looks there once load_plugin_textdomain() registers it as a custom path.
 * Hooked on 'init' (after 'after_setup_theme') to avoid WP 6.7+'s early-load
 * notice. Block-editor JS strings are loaded separately via
 * wp_set_script_translations() in src/Blocks/LanguageSwitcherBlock.php.
 */
add_action(
	'init',
	static function () {
		// phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- bundled .mo files in the plugin's own /languages dir are not JIT-scanned by WP; explicit registration is required (see comment above).
		load_plugin_textdomain(
			'wakalang',
			false,
			dirname( WAKALANG_BASENAME ) . '/languages'
		);
	}
);

register_activation_hook( __FILE__, array( '\WakaLang\Activator', 'activate' ) );
register_deactivation_hook( __FILE__, array( '\WakaLang\Deactivator', 'deactivate' ) );

// Refresh rewrite rules after the plugin is updated in place.
add_action(
	'upgrader_process_complete',
	static function ( $upgrader, $data ) {
		if ( isset( $data['action'], $data['type'] ) && 'update' === $data['action'] && 'plugin' === $data['type'] ) {
			$plugins = isset( $data['plugins'] ) ? (array) $data['plugins'] : array();
			if ( in_array( WAKALANG_BASENAME, $plugins, true ) ) {
				flush_rewrite_rules();
			}
		}
	},
	10,
	2
);

( new \WakaLang\Plugin() )->boot();
