<?php
/**
 * "Import and export translation relationships" section for the Tools screen.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin\Tools;

use WakaLang\Admin\ToolsPage;
use WakaLang\Migration\RelationshipTransfer;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the translation-relationship export/import UI and its last
 * preview/import report (PRODUCT_SPEC §9.6, issue #347). Split out of
 * {@see \WakaLang\Admin\ToolsPage}: the `export_relations` /
 * `preview_relations` / `import_relations` / `continue_relations_import` POST
 * actions stay on the page itself, since they call the download/upload seams
 * ({@see \WakaLang\Admin\ToolsPage::send_download()},
 * {@see \WakaLang\Admin\ToolsPage::read_uploaded_file()}) a test double
 * overrides by subclassing the page — a render-only split keeps that contract
 * unchanged.
 */
class RelationshipTransferPanel {

	/**
	 * Translation relationship export/import service.
	 *
	 * @var RelationshipTransfer
	 */
	private $relations;

	/**
	 * Constructor.
	 *
	 * @param RelationshipTransfer $relations Translation relationship export/import service.
	 */
	public function __construct( RelationshipTransfer $relations ) {
		$this->relations = $relations;
	}

	/**
	 * Render the "Import and export translation relationships" section.
	 *
	 * Language assignments and translation groups live in a WakaLang table, so a
	 * WordPress WXR export does not carry them (issue #347). This section moves
	 * them between sites: objects travel by post type + slug, never by id.
	 *
	 * @param string $active_tab Active sidebar section id, for the hidden `tab` field.
	 * @return void
	 */
	public function render( $active_tab ) {
		$export = $this->relations->export();
		$links  = 0;
		foreach ( $export['groups'] as $group ) {
			$links += count( $group['members'] );
		}
		?>
		<h2><?php esc_html_e( 'Export translation relationships', 'wakalang' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Language assignments and translation groups are stored in a WakaLang database table, so a WordPress export (WXR) does not carry them. Move the content with WordPress first, then bring the relationships over with this file.', 'wakalang' ); ?>
		</p>
		<p>
			<?php
			printf(
				/* translators: 1: translation link count, 2: translation group count. */
				esc_html__( '%1$d translation link(s) in %2$d group(s) can be exported.', 'wakalang' ),
				(int) $links,
				count( $export['groups'] )
			);

			if ( (int) $export['skipped'] > 0 ) {
				echo ' ';
				printf(
					/* translators: %d: number of links whose post or term no longer exists. */
					esc_html__( '%d link(s) point at content that no longer exists and are left out.', 'wakalang' ),
					(int) $export['skipped']
				);
			}
			?>
		</p>
		<?php ToolsPage::render_action_form( 'export_relations', __( 'Download translation relationships', 'wakalang' ), 'primary', '', $active_tab ); ?>
		<?php if ( $links <= ToolsPage::MAX_INLINE_RELATIONS ) : ?>
			<textarea class="large-text code" rows="8" readonly="readonly"><?php echo esc_textarea( RelationshipTransfer::encode( $export ) ); ?></textarea>
		<?php else : ?>
			<p class="description">
				<?php esc_html_e( 'Too many links to show here — use the download button above.', 'wakalang' ); ?>
			</p>
		<?php endif; ?>

		<h2><?php esc_html_e( 'Import translation relationships', 'wakalang' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Posts and terms are matched by post type and slug, never by ID, so import the content on this site first. Preview reports what would happen without writing anything.', 'wakalang' ); ?>
		</p>
		<form method="post" enctype="multipart/form-data">
			<?php wp_nonce_field( ToolsPage::NONCE ); ?>
			<?php ToolsPage::render_tab_field( $active_tab ); ?>
			<p>
				<label for="wakalang-relations-file"><?php esc_html_e( 'Exported file', 'wakalang' ); ?></label><br />
				<input type="file" id="wakalang-relations-file" name="wakalang_relations_file" accept="application/json,.json" />
			</p>
			<p class="description"><?php esc_html_e( 'Or paste the exported JSON:', 'wakalang' ); ?></p>
			<textarea class="large-text code" rows="8" name="wakalang_relations_json"></textarea>
			<p class="submit">
				<button type="submit" class="button" name="<?php echo esc_attr( ToolsPage::ACTION ); ?>" value="preview_relations">
					<?php esc_html_e( 'Preview import', 'wakalang' ); ?>
				</button>
				<button type="submit" class="button button-primary" name="<?php echo esc_attr( ToolsPage::ACTION ); ?>" value="import_relations">
					<?php esc_html_e( 'Import translation relationships', 'wakalang' ); ?>
				</button>
			</p>
		</form>
		<?php
		$this->render_relations_report( $active_tab );
	}

	/**
	 * Render the report stashed by the last preview/import, then forget it.
	 *
	 * @param string $active_tab Active sidebar section id, for the "Continue importing" form.
	 * @return void
	 */
	private function render_relations_report( $active_tab ) {
		$report = get_transient( self::relations_report_key() );

		if ( ! is_array( $report ) || ! isset( $report['links'] ) ) {
			return;
		}

		delete_transient( self::relations_report_key() );
		?>
		<h3><?php esc_html_e( 'Last import report', 'wakalang' ); ?></h3>
		<p>
			<?php
			printf(
				empty( $report['executed'] )
					/* translators: 1: matched link count, 2: total link count, 3: group count. */
					? esc_html__( 'Preview only, nothing was written: %1$d of %2$d link(s) in the file match content on this site, across %3$d group(s).', 'wakalang' )
					/* translators: 1: matched link count, 2: total link count, 3: group count. */
					: esc_html__( 'Import complete: %1$d of %2$d link(s) matched content on this site, across %3$d group(s).', 'wakalang' ),
				(int) $report['links']['matched'],
				(int) $report['links']['total'],
				(int) $report['groups']['total']
			);
			?>
		</p>
		<p>
			<?php
			printf(
				empty( $report['executed'] )
					/* translators: %d: number of links that would be linked. */
					? esc_html__( '%d link(s) would be linked.', 'wakalang' )
					/* translators: %d: number of links that were linked. */
					: esc_html__( '%d link(s) were linked.', 'wakalang' ),
				(int) $report['links']['imported']
			);
			?>
		</p>
		<?php
		$this->render_relations_reasons( isset( $report['reasons'] ) ? (array) $report['reasons'] : array() );
		$this->render_relations_unmatched(
			isset( $report['unmatched'] ) ? (array) $report['unmatched'] : array(),
			! empty( $report['unmatched_truncated'] )
		);
		$this->render_relations_continue( $report, $active_tab );
	}

	/**
	 * Render the "Continue importing" action when a real import left work
	 * unprocessed (issue #444): the per-run link limit means a large payload can
	 * need more than one run to fully land. Hidden for a preview (nothing was
	 * stashed to resume) and once nothing remains.
	 *
	 * @param array<string,mixed> $report     Last import/preview report.
	 * @param string              $active_tab Active sidebar section id, for the hidden `tab` field.
	 * @return void
	 */
	private function render_relations_continue( array $report, $active_tab ) {
		$remaining = isset( $report['reasons']['limit_reached'] ) ? (int) $report['reasons']['limit_reached'] : 0;

		if ( empty( $report['executed'] ) || $remaining <= 0 ) {
			return;
		}

		if ( false === get_transient( self::relations_pending_json_key() ) ) {
			return;
		}
		?>
		<p>
			<?php
			printf(
				/* translators: %d: number of links not yet processed in this run. */
				esc_html__( '%d link(s) remain unprocessed in this run — the per-run limit was reached.', 'wakalang' ),
				(int) $remaining
			);
			?>
		</p>
		<?php
		ToolsPage::render_action_form( 'continue_relations_import', __( 'Continue importing', 'wakalang' ), 'primary', '', $active_tab );
	}

	/**
	 * Render the per-reason breakdown of everything that was not linked.
	 *
	 * @param array<string,int> $reasons Counts keyed by reason code.
	 * @return void
	 */
	private function render_relations_reasons( array $reasons ) {
		$reported = array_filter(
			$this->relations_reason_labels(),
			static function ( $reason ) use ( $reasons ) {
				return isset( $reasons[ $reason ] ) && (int) $reasons[ $reason ] > 0;
			},
			ARRAY_FILTER_USE_KEY
		);

		if ( empty( $reported ) ) {
			return;
		}
		?>
		<ul>
			<?php foreach ( $reported as $reason => $label ) : ?>
				<li>
					<?php
					printf(
						/* translators: 1: reason description, 2: number of links. */
						esc_html__( '%1$s: %2$d', 'wakalang' ),
						esc_html( $label ),
						(int) $reasons[ $reason ]
					);
					?>
				</li>
			<?php endforeach; ?>
		</ul>
		<?php
	}

	/**
	 * Render the individual rows that could not be matched to local content.
	 *
	 * @param array<int,array<string,string>> $unmatched Unmatched detail rows.
	 * @param bool                            $truncated Whether the list was capped.
	 * @return void
	 */
	private function render_relations_unmatched( array $unmatched, $truncated ) {
		if ( empty( $unmatched ) ) {
			return;
		}

		$labels = $this->relations_reason_labels();
		?>
		<table class="widefat striped">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Type', 'wakalang' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Slug', 'wakalang' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Language', 'wakalang' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Reason', 'wakalang' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $unmatched as $row ) : ?>
					<?php $reason = isset( $row['reason'] ) ? (string) $row['reason'] : ''; ?>
					<tr>
						<td><?php echo esc_html( isset( $row['object_subtype'] ) ? (string) $row['object_subtype'] : '' ); ?></td>
						<td><?php echo esc_html( isset( $row['slug'] ) ? (string) $row['slug'] : '' ); ?></td>
						<td><?php echo esc_html( isset( $row['language_code'] ) ? (string) $row['language_code'] : '' ); ?></td>
						<td><?php echo esc_html( isset( $labels[ $reason ] ) ? $labels[ $reason ] : $reason ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php if ( $truncated ) : ?>
			<p class="description"><?php esc_html_e( 'Only the first rows are listed; the counts above cover every row.', 'wakalang' ); ?></p>
			<?php
		endif;
	}

	/**
	 * Human-readable labels for the relationship import reason codes.
	 *
	 * @return array<string,string>
	 */
	private function relations_reason_labels() {
		return array(
			'not_found'        => __( 'No post or term with that type and slug on this site', 'wakalang' ),
			'unknown_language' => __( 'Language is not registered on this site', 'wakalang' ),
			'unsupported'      => __( 'The record in the file is incomplete', 'wakalang' ),
			'already_linked'   => __( 'Already linked here and left unchanged', 'wakalang' ),
			'failed'           => __( 'Could not be linked: another object already holds that language', 'wakalang' ),
			'limit_reached'    => __( 'Not processed in this run; import again to continue', 'wakalang' ),
		);
	}

	/**
	 * Transient key holding the current user's last relationship import report.
	 *
	 * Public and static so {@see \WakaLang\Admin\ToolsPage}'s import/preview/continue
	 * handlers (the writer side) share this one format with the reader here,
	 * instead of each side hand-duplicating the same string.
	 *
	 * @return string
	 */
	public static function relations_report_key() {
		return 'wakalang_relations_report_' . get_current_user_id();
	}

	/**
	 * Transient key holding the payload of a real import that hit the per-run
	 * link limit (issue #444 "Continue importing").
	 *
	 * @return string
	 */
	public static function relations_pending_json_key() {
		return 'wakalang_relations_pending_json_' . get_current_user_id();
	}
}
