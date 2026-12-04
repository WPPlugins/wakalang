<?php
/**
 * "Import and export settings" section for the Tools screen.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin\Tools;

use WakaLang\Admin\ToolsPage;
use WakaLang\Infrastructure\SettingsTransfer;
use WakaLang\Infrastructure\SettingsImportPreview;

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
	 * Request-only preview.
	 *
	 * @var array{before: array<string,mixed>, after: array<string,mixed>, errors: string[], notes: string[]}|null
	 */
	private $preview;

	/**
	 * Pasted input, never persisted.
	 *
	 * @var string
	 */
	private $json = '';

	/**
	 * Confirmation error.
	 *
	 * @var string
	 */
	private $error = '';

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
		$action_url = add_query_arg(
			array(
				'page' => ToolsPage::PAGE_SLUG,
				'tab'  => $active_tab,
			),
			admin_url( 'admin.php' )
		);
		?>
		<h2><?php esc_html_e( 'Export settings', 'wakalang' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Copy this JSON to back up your languages and settings.', 'wakalang' ); ?>
		</p>
		<textarea class="large-text code" rows="8" readonly="readonly"><?php echo esc_textarea( $this->transfer->export_json() ); ?></textarea>

		<h2><?php esc_html_e( 'Import settings', 'wakalang' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Paste a previously exported JSON, preview the changes, then confirm to apply them. Preview does not save settings.', 'wakalang' ); ?>
		</p>
		<form method="post" action="<?php echo esc_url( $action_url ); ?>">
			<?php ToolsPage::render_form_action_fields( 'preview_settings' ); ?>
			<?php ToolsPage::render_tab_field( $active_tab ); ?>
			<label for="wakalang-import-json"><?php esc_html_e( 'Settings JSON', 'wakalang' ); ?></label>
			<textarea id="wakalang-import-json" class="large-text code" rows="8" name="wakalang_import_json"><?php echo esc_textarea( $this->json ); ?></textarea>
			<?php submit_button( __( 'Preview settings', 'wakalang' ), 'secondary', 'submit', true, array( 'formnovalidate' => 'formnovalidate' ) ); ?>
			<?php if ( null !== $this->preview ) : ?>
				<?php $can_apply = empty( $this->preview['errors'] ) && $this->preview['before'] !== $this->preview['after']; ?>
				<?php $this->render_preview(); ?>
				<?php if ( $can_apply ) : ?>
					<input type="hidden" name="wakalang_import_confirmation" value="<?php echo esc_attr( wp_create_nonce( $this->confirmation_action() ) ); ?>" />
					<p><label><input type="checkbox" name="wakalang_import_confirmed" value="1" required /> <?php esc_html_e( 'I have reviewed these changes and want to apply them.', 'wakalang' ); ?></label></p>
					<button class="button button-primary" type="submit" name="wakalang_tools_action" value="import_settings"><?php esc_html_e( 'Apply confirmed settings', 'wakalang' ); ?></button>
				<?php endif; ?>
			<?php endif; ?>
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
		// ToolsPage verifies capability and CSRF before dispatching either action.
		$this->json    = isset( $_POST['wakalang_import_json'] ) && is_string( $_POST['wakalang_import_json'] ) ? wp_unslash( $_POST['wakalang_import_json'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- Structured JSON is validated by the preview planner.
		$this->preview = ( new SettingsImportPreview() )->build( $this->json, $this->transfer );
		if ( ! empty( $this->preview['errors'] ) ) {
			return;
		}
		$action = isset( $_POST['wakalang_tools_action'] ) ? sanitize_key( wp_unslash( $_POST['wakalang_tools_action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by ToolsPage.
		if ( 'import_settings' !== $action ) {
			return;
		}
		$token = isset( $_POST['wakalang_import_confirmation'] ) && is_string( $_POST['wakalang_import_confirmation'] ) ? sanitize_text_field( wp_unslash( $_POST['wakalang_import_confirmation'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified below.
		if ( empty( $_POST['wakalang_import_confirmed'] ) || ! wp_verify_nonce( $token, $this->confirmation_action() ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Confirmation nonce verified here.
			$this->error = __( 'The input, current settings, or confirmation has changed or expired. Review this new preview and confirm again.', 'wakalang' );
			return;
		}
		if ( $this->preview['before'] === $this->preview['after'] ) {
			ToolsPage::redirect_with_args( array( 'wakalang_tools' => 'import_unchanged' ), $tab );
		}
		$this->transfer->import_json( $this->json );
		if ( $this->transfer->export() !== $this->preview['after'] ) {
			flush_rewrite_rules();
			ToolsPage::redirect_with_args( array( 'wakalang_tools' => 'import_failed' ), $tab );
		}
		flush_rewrite_rules();
		ToolsPage::redirect_with_args( array( 'wakalang_tools' => 'imported' ), $tab );
	}

	/**
	 * Bind confirmation to exact input, source state and sanitized target.
	 * WordPress nonces also bind user/session and expire automatically.
	 *
	 * @return string
	 */
	private function confirmation_action() {
		return 'wakalang_import_' . hash( 'sha256', $this->json . wp_json_encode( $this->preview ) );
	}

	/**
	 * Render read-only before/after and diagnostic tables.
	 *
	 * @return void
	 */
	private function render_preview() {
		if ( null === $this->preview ) {
			return;
		}
		echo '<h3>' . esc_html__( 'Settings import preview', 'wakalang' ) . '</h3>';
		if ( '' !== $this->error ) {
			echo '<div class="notice notice-error"><p>' . esc_html( $this->error ) . '</p></div>';
		}
		foreach ( $this->preview['errors'] as $error ) {
			echo '<div class="notice notice-error"><p>' . esc_html( $error ) . '</p></div>';
		}
		foreach ( $this->preview['notes'] as $note ) {
			echo '<p>' . esc_html( $note ) . '</p>';
		}
		if ( $this->preview['before'] === $this->preview['after'] && empty( $this->preview['errors'] ) ) {
			echo '<p role="status">' . esc_html__( 'No changes. Your settings and languages already match this import.', 'wakalang' ) . '</p>';
			return;
		}
		echo '<p>' . esc_html__( 'URL impact: changes to default language, URL mode, enabled languages or URL prefixes can change public URLs. Check existing links and redirects after applying. Removing a language does not delete its content or translation links.', 'wakalang' ) . '</p>';
		foreach ( array(
			'settings'  => __( 'Settings', 'wakalang' ),
			'languages' => __( 'Languages', 'wakalang' ),
		) as $section => $label ) {
			echo '<h4>' . esc_html( $label ) . '</h4><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Item / change', 'wakalang' ) . '</th><th>' . esc_html__( 'Before', 'wakalang' ) . '</th><th>' . esc_html__( 'After', 'wakalang' ) . '</th></tr></thead><tbody>';
			$before = $this->preview['before'][ $section ];
			$after  = $this->preview['after'][ $section ];
			if ( 'languages' === $section ) {
				$old_order = array_column( $before, 'code' );
				$new_order = array_column( $after, 'code' );
				if ( $old_order !== $new_order ) {
					echo '<tr><th scope="row">' . esc_html__( 'Language order', 'wakalang' ) . '</th><td>' . esc_html( implode( ', ', $old_order ) ) . '</td><td>' . esc_html( implode( ', ', $new_order ) ) . '</td></tr>';
				}
				$before = array_column( $before, null, 'code' );
				$after  = array_column( $after, null, 'code' );
			}
			foreach ( array_unique( array_merge( array_keys( $before ), array_keys( $after ) ) ) as $key ) {
				$old = $before[ $key ] ?? null;
				$new = $after[ $key ] ?? null;
				if ( $old === $new ) {
					continue;
				}
				$status = null === $old ? __( 'Added', 'wakalang' ) : ( null === $new ? __( 'Removed', 'wakalang' ) : __( 'Changed', 'wakalang' ) );
				echo '<tr><th scope="row">' . esc_html( $key . ' — ' . $status ) . '</th><td><code>' . esc_html( (string) wp_json_encode( $old, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) . '</code></td><td><code>' . esc_html( (string) wp_json_encode( $new, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) . '</code></td></tr>';
			}
			echo '</tbody></table>';
		}
	}
}
