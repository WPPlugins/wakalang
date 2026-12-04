<?php
/**
 * Enqueues the shared WakaLang admin-shell stylesheet.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Loads `assets/admin/admin-header.css` on every WakaLang admin screen so the
 * shared app bar (see {@see AdminHeader}) and the shared sidebar/card shell
 * (`.wakalang-shell__*`, used by the Settings/Guide/Tools/Languages renderers) are
 * styled consistently. Scoped by the requested `page` slug so it never loads
 * elsewhere in wp-admin.
 */
class AdminAssets {

	const HANDLE = 'wakalang-admin';

	/**
	 * Handle for the shared confirm-before-destructive-action + notice-dismiss
	 * script (assets/admin/admin-actions.js). Loaded on every admin screen — it
	 * backs the post/term "Unlink" action and admin notices that appear outside
	 * WakaLang's own screens, so it is not scoped like the shell stylesheet below.
	 */
	const ACTIONS_HANDLE = 'wakalang-admin-actions';

	/**
	 * Hook into the admin.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Admin page slugs that receive the shared shell stylesheet.
	 *
	 * WakaLang's own four screens ({@see AdminHeader::PAGE_SLUGS}) plus any an
	 * add-on registers through the `wakalang_admin_shell_pages` filter (its own
	 * submenu page), so an add-on screen built with {@see AdminShell} gets the
	 * same styling. Sanitised and de-duplicated so a misbehaving filter cannot
	 * inject an unexpected value.
	 *
	 * @return array<int,string>
	 */
	public static function shell_page_slugs() {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- literal 'wakalang_admin_shell_pages'.
		$pages = apply_filters( 'wakalang_admin_shell_pages', AdminHeader::PAGE_SLUGS );

		$out = array();
		foreach ( (array) $pages as $slug ) {
			$slug = sanitize_key( (string) $slug );
			if ( '' !== $slug ) {
				$out[] = $slug;
			}
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * Enqueue the shell stylesheet on WakaLang screens only.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue( $hook_suffix ) {
		unset( $hook_suffix );

		wp_enqueue_script(
			self::ACTIONS_HANDLE,
			plugins_url( 'assets/admin/admin-actions.js', WAKALANG_PLUGIN_FILE ),
			array(),
			self::asset_version( 'assets/admin/admin-actions.js' ),
			true
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page detection to scope a stylesheet; no state changes.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( ! in_array( $page, self::shell_page_slugs(), true ) ) {
			return;
		}

		if ( LanguagesPage::MENU_SLUG === $page ) {
			wp_enqueue_script( 'wakalang-language-presets', plugins_url( 'assets/admin/language-presets.js', WAKALANG_PLUGIN_FILE ), array(), self::asset_version( 'assets/admin/language-presets.js' ), true );
		}

		wp_enqueue_style(
			self::HANDLE,
			plugins_url( 'assets/admin/admin-header.css', WAKALANG_PLUGIN_FILE ),
			array( 'dashicons' ),
			self::asset_version( 'assets/admin/admin-header.css' )
		);
		// No 'rtl'/'replace' data: the stylesheet uses CSS logical properties and
		// mirrors under RTL from this single file. Registering 'replace' would make
		// WordPress request a non-existent admin-header-rtl.css (404) on RTL admin
		// locales and drop the sheet entirely.
	}

	/**
	 * Cache-busting version for a bundled admin asset.
	 *
	 * Production (WP_DEBUG off) uses the stable plugin version, which changes on
	 * each release. In a debug environment it uses the file's modification time so
	 * an edit to the CSS/JS shows up on the next reload without a manual
	 * hard-refresh (the version query only changes when the asset is bumped, so an
	 * unchanged plugin version otherwise serves a stale browser-cached copy).
	 *
	 * @param string $relative_path Asset path relative to the plugin root.
	 * @return string|false
	 */
	public static function asset_version( $relative_path ) {
		$version = defined( 'WAKALANG_VERSION' ) ? WAKALANG_VERSION : false;

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG && defined( 'WAKALANG_PLUGIN_FILE' ) ) {
			$path = dirname( WAKALANG_PLUGIN_FILE ) . '/' . ltrim( $relative_path, '/' );
			if ( is_readable( $path ) ) {
				$mtime = filemtime( $path );
				if ( false !== $mtime ) {
					return (string) $mtime;
				}
			}
		}

		return $version;
	}
}
