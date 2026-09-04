<?php
/**
 * "Translation records" section for the Tools screen.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin\Tools;

use WakaLang\Admin\ToolsPage;
use WakaLang\Application\SourceLanguageBackfillService;
use WakaLang\Translation\OrphanScanner;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the orphaned-translation-record report and purge action
 * (PRODUCT_SPEC §9.6). Split out of {@see \WakaLang\Admin\ToolsPage}; the
 * `purge_orphans` POST action itself stays on the page (a single
 * `OrphanScanner::purge_orphans()` call).
 *
 * Issue #725 adds a second consistency check to the same section: a count of
 * translation links missing `source_language_code` that a group's
 * default-language member can determine, plus a one-click backfill action
 * (`backfill_source_language`) — the GUI counterpart to `wp wakalang
 * translation backfill-source`.
 */
class TranslationRecordsPanel {

	/**
	 * Orphaned-record scanner.
	 *
	 * @var OrphanScanner
	 */
	private $scanner;

	/**
	 * Source-language backfill service, or null to hide that sub-section.
	 *
	 * @var SourceLanguageBackfillService|null
	 */
	private $source_backfill;

	/**
	 * Constructor.
	 *
	 * @param OrphanScanner                      $scanner         Orphaned-record scanner.
	 * @param SourceLanguageBackfillService|null $source_backfill Source-language backfill service, or null to hide that sub-section.
	 */
	public function __construct( OrphanScanner $scanner, ?SourceLanguageBackfillService $source_backfill = null ) {
		$this->scanner         = $scanner;
		$this->source_backfill = $source_backfill;
	}

	/**
	 * Render the "Translation records" section.
	 *
	 * @param string $active_tab Active sidebar section id, for the hidden `tab` field.
	 * @return void
	 */
	public function render( $active_tab ) {
		$report = $this->scanner->report();
		?>
		<h2><?php esc_html_e( 'Translation records', 'wakalang' ); ?></h2>
		<p>
			<?php
			printf(
				/* translators: 1: total link count, 2: orphaned link count. */
				esc_html__( 'Translation links: %1$d total, %2$d orphaned.', 'wakalang' ),
				(int) $report['total'],
				(int) $report['orphans']
			);
			?>
		</p>
		<p class="description">
			<?php esc_html_e( 'Orphaned links point at posts that no longer exist. Removing them is safe.', 'wakalang' ); ?>
		</p>
		<?php
		ToolsPage::render_action_form(
			'purge_orphans',
			__( 'Delete orphaned records', 'wakalang' ),
			'delete',
			__( 'Delete all orphaned translation records? This cannot be undone.', 'wakalang' ),
			$active_tab
		);

		if ( null !== $this->source_backfill ) {
			$this->render_source_language_section( $active_tab );
		}
	}

	/**
	 * Render the "Source language" sub-section: a count of backfillable /
	 * undeterminable links, and a one-click backfill action.
	 *
	 * @param string $active_tab Active sidebar section id, for the hidden `tab` field.
	 * @return void
	 */
	private function render_source_language_section( $active_tab ) {
		$report = $this->source_backfill->preview();
		?>
		<h2><?php esc_html_e( 'Source language', 'wakalang' ); ?></h2>
		<p>
			<?php
			printf(
				/* translators: 1: backfillable link count, 2: undeterminable link count. */
				esc_html__( '%1$d translation link(s) are missing a recorded source language and can be filled in from their group\'s default-language member; %2$d cannot be determined automatically.', 'wakalang' ),
				(int) $report['backfillable'],
				(int) $report['undeterminable']
			);
			?>
		</p>
		<?php if ( $report['backfillable'] > 0 ) : ?>
			<?php
			ToolsPage::render_action_form(
				'backfill_source_language',
				__( 'Backfill source language', 'wakalang' ),
				'secondary',
				'',
				$active_tab
			);
			?>
		<?php endif; ?>
		<?php
	}
}
