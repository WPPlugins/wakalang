<?php
/**
 * "Translation records" section for the Tools screen.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin\Tools;

use WakaLang\Admin\ToolsPage;
use WakaLang\Translation\OrphanScanner;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the orphaned-translation-record report and purge action
 * (PRODUCT_SPEC §9.6). Split out of {@see \WakaLang\Admin\ToolsPage}; the
 * `purge_orphans` POST action itself stays on the page (a single
 * `OrphanScanner::purge_orphans()` call).
 */
class TranslationRecordsPanel {

	/**
	 * Orphaned-record scanner.
	 *
	 * @var OrphanScanner
	 */
	private $scanner;

	/**
	 * Constructor.
	 *
	 * @param OrphanScanner $scanner Orphaned-record scanner.
	 */
	public function __construct( OrphanScanner $scanner ) {
		$this->scanner = $scanner;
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
	}
}
