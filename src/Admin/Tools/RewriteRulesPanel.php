<?php
/**
 * "Rewrite rules" section for the Tools screen.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin\Tools;

use WakaLang\Admin\ToolsPage;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the rewrite-rule flush section (PRODUCT_SPEC §9.6). Split out of
 * {@see \WakaLang\Admin\ToolsPage}; the `flush_rewrite` POST action itself
 * stays on the page (a single core `flush_rewrite_rules()` call).
 */
class RewriteRulesPanel {

	/**
	 * Render the "Rewrite rules" section.
	 *
	 * @param string $active_tab Active sidebar section id, for the hidden `tab` field.
	 * @return void
	 */
	public function render( $active_tab ) {
		?>
		<h2><?php esc_html_e( 'Rewrite rules', 'wakalang' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Rebuild the language URL rules if prefixed URLs stop resolving.', 'wakalang' ); ?>
		</p>
		<?php
		ToolsPage::render_action_form( 'flush_rewrite', __( 'Flush rewrite rules', 'wakalang' ), 'secondary', '', $active_tab );
	}
}
