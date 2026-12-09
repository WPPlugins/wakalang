<?php
/**
 * Admin notice for migration preparation mode.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Explains, on every admin screen, that WakaLang is not changing any public
 * URL while WPML is active (W7) and points at the migration steps.
 *
 * Deliberately not dismissible: the mode lasts exactly as long as WPML stays
 * active, and an administrator who forgets it would otherwise wonder why the
 * language settings have no visible effect.
 */
class MigrationPrepModeNotice {

	/**
	 * Hook into the admin.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_notices', array( $this, 'render' ) );
	}

	/**
	 * Render the notice.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$tools_url = add_query_arg( 'tab', 'migrate', menu_page_url( ToolsPage::PAGE_SLUG, false ) );
		?>
		<div class="notice notice-warning wakalang-migration-prep-notice">
			<p>
				<strong><?php esc_html_e( 'WakaLang is in migration preparation mode because WPML is active.', 'wakalang' ); ?></strong>
				<?php esc_html_e( 'Language URL prefixes, redirects, hreflang and link localization are paused, so your public URLs stay exactly as WPML serves them. Import the WPML data, then deactivate WPML to switch over.', 'wakalang' ); ?>
			</p>
			<p>
				<a href="<?php echo esc_url( $tools_url ); ?>"><?php esc_html_e( 'Open the WPML migration steps', 'wakalang' ); ?></a>
			</p>
		</div>
		<?php
	}
}
