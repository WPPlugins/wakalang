<?php
/**
 * Post-action status notice for the Tools screen.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin\Tools;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the PRG-redirect status notice shared by every Tools-screen section
 * (rewrite/records/transfer/relations/assignment/migration/coverage). Split
 * out of {@see \WakaLang\Admin\ToolsPage}: a pure function of the read-only
 * `$_GET` status flags, with no section-panel dependency.
 */
class ToolsNoticeRenderer {

	/**
	 * Render the post-action status notice, if any.
	 *
	 * @return void
	 */
	public function render() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only status flag for a notice.
		$status = isset( $_GET['wakalang_tools'] ) ? sanitize_key( wp_unslash( $_GET['wakalang_tools'] ) ) : '';

		if ( '' === $status ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only count for a notice.
		$count    = isset( $_GET['count'] ) ? (int) $_GET['count'] : 0;
		$assigned = isset( $_GET['assigned'] ) ? (int) $_GET['assigned'] : 0;
		$skipped  = isset( $_GET['skipped'] ) ? (int) $_GET['skipped'] : 0;
		$failed   = isset( $_GET['failed'] ) ? (int) $_GET['failed'] : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only count for a notice.
		$remaining = isset( $_GET['remaining'] ) ? (int) $_GET['remaining'] : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only count for a notice.
		$resolved = isset( $_GET['resolved'] ) ? (int) $_GET['resolved'] : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only count for a notice.
		$updated = isset( $_GET['updated'] ) ? (int) $_GET['updated'] : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only count for a notice.
		$undeterminable = isset( $_GET['undeterminable'] ) ? (int) $_GET['undeterminable'] : 0;

		$messages = array(
			'flushed'                    => __( 'Rewrite rules flushed.', 'wakalang' ),
			'purged'                     => sprintf(
				/* translators: %d: number of orphaned records removed. */
				_n( '%d orphaned record removed.', '%d orphaned records removed.', $count, 'wakalang' ),
				$count
			),
			'import_unchanged'           => __( 'No changes. Settings were not modified.', 'wakalang' ),
			'imported'                   => __( 'Settings imported.', 'wakalang' ),
			'import_failed'              => __( 'Import failed: settings could not be saved completely. Review the current export and preview again.', 'wakalang' ),
			'strings_saved'              => __( 'String translations saved.', 'wakalang' ),
			'relations_previewed'        => __( 'Preview complete. Nothing was written.', 'wakalang' ),
			'relations_imported'         => __( 'Translation relationships imported.', 'wakalang' ),
			'relations_failed'           => __( 'Import failed: the pasted text is not a WakaLang translation relationship export.', 'wakalang' ),
			'migrated'                   => sprintf(
				/* translators: %d: number of translation links imported. */
				_n( 'Imported %d translation link.', 'Imported %d translation links.', $count, 'wakalang' ),
				$count
			),
			'migrate_failed'             => __( 'Migration failed: the source plugin was not detected.', 'wakalang' ),
			'migration_restored'         => __( 'Settings and the language registry were restored from the pre-cutover backup.', 'wakalang' ),
			'migration_restore_failed'   => __( 'Restore failed: no pre-cutover backup was found.', 'wakalang' ),
			'default_language_assigned'  => $remaining > 0
				? sprintf(
					/* translators: 1: assigned count, 2: skipped count, 3: failed count, 4: count left for a further run. */
					__( 'Default-language assignment: assigned %1$d, skipped %2$d, failed %3$d. %4$d item(s) remain — run the assignment again to continue.', 'wakalang' ),
					$assigned,
					$skipped,
					$failed,
					$remaining
				)
				: sprintf(
					/* translators: 1: assigned count, 2: skipped count, 3: failed count. */
					__( 'Default-language assignment complete: assigned %1$d, skipped %2$d, failed %3$d.', 'wakalang' ),
					$assigned,
					$skipped,
					$failed
				),
			'needs_update_resolved'      => sprintf(
				/* translators: 1: resolved count, 2: skipped count, 3: failed count. */
				__( 'Marked %1$d translation(s) as current (%2$d skipped, %3$d failed). Skipped items may have changed; review the current selection again.', 'wakalang' ),
				$resolved,
				$skipped,
				$failed
			),
			'source_language_backfilled' => $remaining > 0
				? sprintf(
					/* translators: 1: updated count, 2: undeterminable count, 3: count left for a further run. */
					__( 'Source language backfill: updated %1$d, %2$d could not be determined. %3$d item(s) remain — run it again to continue.', 'wakalang' ),
					$updated,
					$undeterminable,
					$remaining
				)
				: sprintf(
					/* translators: 1: updated count, 2: undeterminable count. */
					__( 'Source language backfill complete: updated %1$d, %2$d could not be determined.', 'wakalang' ),
					$updated,
					$undeterminable
				),
			'menu_sync_previewed'        => __( 'Menu sync preview complete. Nothing was written — the report is below.', 'wakalang' ),
			'menu_sync_applied'          => __( 'Menu sync complete. See the report below.', 'wakalang' ),
			'nav_sync_previewed'         => __( 'Navigation sync preview complete. Nothing was written — the report is below.', 'wakalang' ),
			'nav_sync_applied'           => __( 'Navigation sync complete. See the report below.', 'wakalang' ),
		);

		if ( ! isset( $messages[ $status ] ) ) {
			return;
		}

		$class = in_array( $status, array( 'import_failed', 'migrate_failed', 'migration_restore_failed', 'relations_failed' ), true ) || ( in_array( $status, array( 'default_language_assigned', 'needs_update_resolved' ), true ) && $failed > 0 ) ? 'notice-error' : 'notice-success';
		printf(
			'<div class="notice %s is-dismissible"><p>%s</p></div>',
			esc_attr( $class ),
			esc_html( $messages[ $status ] )
		);
	}
}
