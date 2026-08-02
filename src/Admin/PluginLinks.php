<?php
/**
 * Plugin-list action links and row meta.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Adds a "Settings" action link and a "View details" row-meta link to the
 * WakaLang entry on the Plugins screen.
 *
 * For a plugin it recognises on WordPress.org, core renders the "View details"
 * modal itself, so WakaLang leaves it alone (see add_row_meta()). The own-link
 * is a fallback for cases where core adds neither: a manual ZIP install, or a
 * slug not yet mirrored by the wp.org API.
 */
class PluginLinks {

	/**
	 * Hook into the admin.
	 *
	 * @return void
	 */
	public function init() {
		// Basename-specific filter: no in-callback file check needed.
		add_filter( 'plugin_action_links_' . $this->plugin_basename(), array( $this, 'add_action_links' ) );
		// Shared filter across all plugins: the callback must check the file.
		// Request the third arg ($plugin_data) so we can tell when core already
		// added its own "View details" link for a wp.org-recognised plugin.
		add_filter( 'plugin_row_meta', array( $this, 'add_row_meta' ), 10, 3 );
		// thickbox powers the details modal; enqueue it only on the Plugins screen.
		add_action( 'admin_enqueue_scripts', array( $this, 'maybe_enqueue_thickbox' ) );
	}

	/**
	 * Prepend a "Settings" link to the plugin's action links.
	 *
	 * @param array<int,string> $links Existing action links.
	 * @return array<int,string>
	 */
	public function add_action_links( $links ) {
		$settings = sprintf(
			'<a href="%s">%s</a>',
			esc_url( menu_page_url( SettingsPage::PAGE_SLUG, false ) ),
			esc_html__( 'Settings', 'wakalang' )
		);
		array_unshift( $links, $settings );

		return $links;
	}

	/**
	 * Append a "View details" modal link to the plugin's row meta.
	 *
	 * Once WakaLang is recognised on WordPress.org, core adds its own "View
	 * details" modal link (before this filter runs) using the API-provided slug.
	 * Adding ours on top would duplicate the link, so defer to core whenever it
	 * has already produced one — detected via the slug in $plugin_data or an
	 * existing modal link in $meta. We still add it ourselves for manual ZIP
	 * installs (or slugs not yet mirrored by the wp.org API), where core adds
	 * neither.
	 *
	 * @param array<int,mixed>    $meta Existing row-meta links.
	 * @param string              $plugin_file Plugin file the row meta is rendered for.
	 * @param array<string,mixed> $plugin_data Plugin data, including the wp.org `slug` when known.
	 * @return array<int,mixed>
	 */
	public function add_row_meta( $meta, $plugin_file, $plugin_data = array() ) {
		if ( $this->plugin_basename() !== $plugin_file ) {
			return $meta;
		}

		if ( ! empty( $plugin_data['slug'] ) ) {
			return $meta;
		}

		foreach ( $meta as $entry ) {
			if ( is_string( $entry ) && false !== strpos( $entry, 'open-plugin-details-modal' ) ) {
				return $meta;
			}
		}

		$url = admin_url(
			'plugin-install.php?tab=plugin-information&plugin=' . WAKALANG_SLUG
			. '&TB_iframe=true&width=772&height=550'
		);

		$meta[] = sprintf(
			// data-title is the proper noun "WakaLang" — not a translatable string.
			'<a href="%s" class="thickbox open-plugin-details-modal" aria-label="%s" data-title="WakaLang">%s</a>',
			esc_url( $url ),
			esc_attr__( 'View WakaLang details', 'wakalang' ),
			esc_html__( 'View details', 'wakalang' )
		);

		return $meta;
	}

	/**
	 * Load thickbox on the Plugins screen so the details modal can open.
	 *
	 * @param string $hook Current admin page hook suffix.
	 * @return void
	 */
	public function maybe_enqueue_thickbox( $hook ) {
		if ( 'plugins.php' === $hook ) {
			add_thickbox();
		}
	}

	/**
	 * The plugin basename (e.g. `wakalang/wakalang.php`).
	 *
	 * WAKALANG_BASENAME holds a runtime value (`plugin_basename( __FILE__ )`), so
	 * PHPStan cannot resolve it from the `define()` and reports `constant.notFound`
	 * on a direct reference. The `defined()` guard gives the analyser a resolvable
	 * type; the fallback branch is never taken at runtime (wakalang.php always
	 * defines it before boot). Unlike WAKALANG_SLUG, which is a literal PHPStan
	 * resolves and so is referenced directly.
	 *
	 * @return string
	 */
	private function plugin_basename() {
		return defined( 'WAKALANG_BASENAME' ) ? WAKALANG_BASENAME : '';
	}
}
