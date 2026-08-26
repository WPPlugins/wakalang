<?php
/**
 * "Import and export settings" section for the Tools screen.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin\Tools;

use WakaLang\Admin\ToolsPage;
use WakaLang\Infrastructure\SettingsTransfer;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the settings export/import section and handles the `import_settings`
 * POST action (PRODUCT_SPEC §9.6). Split out of {@see \WakaLang\Admin\ToolsPage}.
 */
class SettingsTransferPanel {

	/**
	 * Settings export/import service.
	 *
	 * @var SettingsTransfer
	 */
	private $transfer;

	/**
	 * Constructor.
	 *
	 * @param SettingsTransfer $transfer Settings export/import service.
	 */
	public function __construct( SettingsTransfer $transfer ) {
		$this->transfer = $transfer;
	}

	/**
	 * Render the "Import and export settings" section.
	 *
	 * @param string $active_tab Active sidebar section id, for the hidden `tab` field.
	 * @return void
	 */
	public function render( $active_tab ) {
		?>
		<h2><?php esc_html_e( 'Export settings', 'wakalang' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Copy this JSON to back up your languages and settings.', 'wakalang' ); ?>
		</p>
		<textarea class="large-text code" rows="8" readonly="readonly"><?php echo esc_textarea( $this->transfer->export_json() ); ?></textarea>

		<h2><?php esc_html_e( 'Import settings', 'wakalang' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Paste a previously exported JSON to restore languages and settings.', 'wakalang' ); ?>
		</p>
		<form method="post">
			<?php ToolsPage::render_form_action_fields( 'import_settings' ); ?>
			<?php ToolsPage::render_tab_field( $active_tab ); ?>
			<textarea class="large-text code" rows="8" name="wakalang_import_json"></textarea>
			<?php submit_button( __( 'Import settings', 'wakalang' ), 'secondary' ); ?>
		</form>
		<?php
	}

	/**
	 * Apply a pasted settings export, refreshing rewrite rules on success, and
	 * redirect back to the Tools screen with a status notice.
	 *
	 * Nonce + capability are verified in {@see \WakaLang\Admin\ToolsPage::handle_actions()}
	 * before dispatching here.
	 *
	 * @param string $tab Allowlisted `tab` value to carry through the redirect.
	 * @return void
	 */
	public function handle( $tab ) {
		// Raw JSON: only unslash here, then sanitise per-value inside the importer
		// (running sanitize_text_field over the whole blob would corrupt it).
		$json = isset( $_POST['wakalang_import_json'] ) ? wp_unslash( $_POST['wakalang_import_json'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- see note above; JSON sanitised per-value after json_decode by SettingsTransfer.

		if ( ! $this->transfer->import_json( (string) $json ) ) {
			ToolsPage::redirect_with_args( array( 'wakalang_tools' => 'import_failed' ), $tab );
		}

		// Imported languages may change URL prefixes — refresh rewrite rules.
		flush_rewrite_rules();
		ToolsPage::redirect_with_args( array( 'wakalang_tools' => 'imported' ), $tab );
	}
}
