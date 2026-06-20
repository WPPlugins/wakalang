<?php
/**
 * "Tools" admin screen — maintenance utilities.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

use WakaLang\Infrastructure\SettingsTransfer;
use WakaLang\Infrastructure\StringTranslations;
use WakaLang\Language\LanguageRepository;
use WakaLang\Translation\CoverageReport;
use WakaLang\Translation\OrphanScanner;

defined( 'ABSPATH' ) || exit;

/**
 * Hosts the free-edition maintenance tools (PRODUCT_SPEC §9.5):
 * rewrite-rule flush, orphaned-record check + cleanup, and settings JSON
 * export/import. Every state-changing action is a nonce-protected POST handled
 * on admin_init, then redirects back with a status notice (PRG).
 */
class ToolsPage {

	const PAGE_SLUG = 'wakalang-tools';
	const NONCE     = 'wakalang_tools';
	const ACTION    = 'wakalang_tools_action';

	/**
	 * Orphaned-record scanner.
	 *
	 * @var OrphanScanner
	 */
	private $scanner;

	/**
	 * Settings export/import service.
	 *
	 * @var SettingsTransfer
	 */
	private $transfer;

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $repository;

	/**
	 * Site title / tagline translation store.
	 *
	 * @var StringTranslations
	 */
	private $strings;

	/**
	 * Untranslated-content coverage report.
	 *
	 * @var CoverageReport
	 */
	private $coverage;

	/**
	 * Constructor.
	 *
	 * @param OrphanScanner      $scanner    Orphaned-record scanner.
	 * @param SettingsTransfer   $transfer   Settings export/import service.
	 * @param LanguageRepository $repository Language registry.
	 * @param StringTranslations $strings    Site title / tagline translation store.
	 * @param CoverageReport     $coverage   Untranslated-content coverage report.
	 */
	public function __construct( OrphanScanner $scanner, SettingsTransfer $transfer, LanguageRepository $repository, StringTranslations $strings, CoverageReport $coverage ) {
		$this->scanner    = $scanner;
		$this->transfer   = $transfer;
		$this->repository = $repository;
		$this->strings    = $strings;
		$this->coverage   = $coverage;
	}

	/**
	 * Hook into the admin.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_init', array( $this, 'handle_actions' ) );
	}

	/**
	 * Add the Tools submenu under the WakaLang menu.
	 *
	 * @return void
	 */
	public function register_menu() {
		add_submenu_page(
			LanguagesPage::MENU_SLUG,
			__( 'WakaLang Tools', 'wakalang' ),
			__( 'Tools', 'wakalang' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Dispatch a POSTed maintenance action.
	 *
	 * @return void
	 */
	public function handle_actions() {
		if ( ! isset( $_POST[ self::ACTION ] ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		check_admin_referer( self::NONCE );

		$action = sanitize_key( wp_unslash( $_POST[ self::ACTION ] ) );

		if ( 'flush_rewrite' === $action ) {
			flush_rewrite_rules();
			$this->redirect( 'flushed' );
		} elseif ( 'purge_orphans' === $action ) {
			$this->redirect( 'purged', $this->scanner->purge_orphans() );
		} elseif ( 'import_settings' === $action ) {
			$this->handle_import();
		} elseif ( 'save_string_translations' === $action ) {
			$this->handle_string_translations();
		}
	}

	/**
	 * Persist the submitted site title / tagline translations.
	 *
	 * Only enabled, non-default languages are accepted; every value is sanitised
	 * by {@see StringTranslations::sanitize()}. Nonce is verified in
	 * handle_actions() before dispatching here.
	 *
	 * @return void
	 */
	private function handle_string_translations() {
		// Per-value sanitisation happens inside StringTranslations::update(); only
		// unslash the raw nested array here.
		$raw = isset( $_POST['wakalang_string_translations'] ) && is_array( $_POST['wakalang_string_translations'] )
			? wp_unslash( $_POST['wakalang_string_translations'] ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised per-value by StringTranslations::sanitize().
			: array();

		$allowed = array();
		foreach ( $this->translatable_languages() as $language ) {
			$allowed[] = $language->code();
		}

		$this->strings->update( (array) $raw, $allowed );
		$this->redirect( 'strings_saved' );
	}

	/**
	 * Apply a pasted settings export, refreshing rewrite rules on success.
	 *
	 * @return void
	 */
	private function handle_import() {
		// Raw JSON: only unslash here, then sanitise per-value inside the importer
		// (running sanitize_text_field over the whole blob would corrupt it). Nonce
		// is verified in handle_actions() before dispatching here.
		$json = isset( $_POST['wakalang_import_json'] ) ? wp_unslash( $_POST['wakalang_import_json'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- see note above; JSON sanitised per-value after json_decode by SettingsTransfer.

		if ( ! $this->transfer->import_json( (string) $json ) ) {
			$this->redirect( 'import_failed' );
		}

		// Imported languages may change URL prefixes — refresh rewrite rules.
		flush_rewrite_rules();
		$this->redirect( 'imported' );
	}

	/**
	 * Redirect back to the Tools screen with a status notice (and exit).
	 *
	 * @param string   $status Status slug for the notice.
	 * @param int|null $count  Optional count to surface in the notice.
	 * @return void
	 */
	private function redirect( $status, $count = null ) {
		$args = array( 'wakalang_tools' => $status );

		if ( null !== $count ) {
			$args['count'] = (int) $count;
		}

		wp_safe_redirect( add_query_arg( $args, menu_page_url( self::PAGE_SLUG, false ) ) );
		exit;
	}

	/**
	 * Render the Tools screen.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$report = $this->scanner->report();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'WakaLang — Tools', 'wakalang' ); ?></h1>

			<?php $this->render_notice(); ?>

			<h2><?php esc_html_e( 'Rewrite rules', 'wakalang' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'Rebuild the language URL rules if prefixed URLs stop resolving.', 'wakalang' ); ?>
			</p>
			<?php $this->render_action_form( 'flush_rewrite', __( 'Flush rewrite rules', 'wakalang' ), 'secondary' ); ?>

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
			<?php $this->render_action_form( 'purge_orphans', __( 'Delete orphaned records', 'wakalang' ), 'delete' ); ?>

			<?php $this->render_coverage(); ?>

			<?php $this->render_string_translations(); ?>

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
				<?php wp_nonce_field( self::NONCE ); ?>
				<input type="hidden" name="<?php echo esc_attr( self::ACTION ); ?>" value="import_settings" />
				<textarea class="large-text code" rows="8" name="wakalang_import_json"></textarea>
				<?php submit_button( __( 'Import settings', 'wakalang' ), 'secondary' ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Render the "Translation coverage" section (PRODUCT_SPEC §9.6 / §2.2).
	 *
	 * A per-language summary of how many published, default-language posts still
	 * lack a translation into each language, each with a drill-down link. The
	 * summary runs only cheap COUNT queries; the bounded, paged row enumeration
	 * runs only when an admin drills into a single language.
	 *
	 * @return void
	 */
	private function render_coverage() {
		$summary = $this->coverage->summary();

		?>
		<h2><?php esc_html_e( 'Translation coverage', 'wakalang' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Published posts and pages in the default language that have no translation yet. Use this to track manual translation progress.', 'wakalang' ); ?>
		</p>
		<?php

		if ( empty( $summary ) ) {
			?>
			<p class="description">
				<?php esc_html_e( 'Add an enabled, non-default language to see its translation coverage.', 'wakalang' ); ?>
			</p>
			<?php
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only report filter (GET).
		$selected = isset( $_GET['wakalang_coverage'] ) ? sanitize_key( wp_unslash( $_GET['wakalang_coverage'] ) ) : '';
		?>
		<table class="widefat striped" style="max-width:40em;">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Language', 'wakalang' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Untranslated', 'wakalang' ); ?></th>
					<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'wakalang' ); ?></span></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $summary as $row ) : ?>
					<?php $code = $row['language']->code(); ?>
					<tr>
						<th scope="row"><?php echo esc_html( $row['language']->display_name() ); ?></th>
						<td><?php echo esc_html( number_format_i18n( (int) $row['count'] ) ); ?></td>
						<td>
							<?php if ( (int) $row['count'] > 0 ) : ?>
								<a href="<?php echo esc_url( $this->coverage_url( $code ) ); ?>"><?php esc_html_e( 'View untranslated', 'wakalang' ); ?></a>
							<?php else : ?>
								<span class="description"><?php esc_html_e( 'All translated', 'wakalang' ); ?></span>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php

		// Drive the drill-down off the summary already in hand: it carries each
		// reportable Language and its count, so the detail view re-derives neither
		// (no second COUNT query, no re-scan of the language registry). An unknown
		// or default-language $selected simply matches no row.
		foreach ( $summary as $row ) {
			if ( '' !== $selected && $row['language']->code() === $selected ) {
				$this->render_coverage_detail( $row['language'], (int) $row['count'] );
				break;
			}
		}
	}

	/**
	 * Render the paged list of untranslated posts for one language.
	 *
	 * @param \WakaLang\Language\Language $language Reportable target language (from the summary).
	 * @param int                         $total    Untranslated count (already computed by the summary).
	 * @return void
	 */
	private function render_coverage_detail( $language, $total ) {
		$code  = $language->code();
		$pages = (int) max( 1, (int) ceil( $total / CoverageReport::PER_PAGE ) );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only paging value (GET); coerced to a bounded integer.
		$current = isset( $_GET['coverage_paged'] ) ? max( 1, (int) $_GET['coverage_paged'] ) : 1;
		$current = min( $current, $pages );
		$offset  = ( $current - 1 ) * CoverageReport::PER_PAGE;

		$rows = $this->coverage->list_for( $code, CoverageReport::PER_PAGE, $offset );
		?>
		<h3>
			<?php
			printf(
				/* translators: %s: language name. */
				esc_html__( 'Untranslated into %s', 'wakalang' ),
				esc_html( $language->display_name() )
			);
			?>
		</h3>
		<?php if ( empty( $rows ) ) : ?>
			<p class="description"><?php esc_html_e( 'Nothing to translate.', 'wakalang' ); ?></p>
			<?php
			return;
		endif;
		?>
		<ul class="ul-disc">
			<?php foreach ( $rows as $row ) : ?>
				<?php
				$post_id = isset( $row['ID'] ) ? (int) $row['ID'] : 0;
				$title   = isset( $row['post_title'] ) && '' !== $row['post_title']
					? (string) $row['post_title']
					: __( '(no title)', 'wakalang' );
				$edit    = get_edit_post_link( $post_id );
				?>
				<li>
					<?php if ( $edit ) : ?>
						<a href="<?php echo esc_url( $edit ); ?>"><?php echo esc_html( $title ); ?></a>
					<?php else : ?>
						<?php echo esc_html( $title ); ?>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ul>
		<?php
		$this->render_coverage_pagination( $code, $current, $pages );
	}

	/**
	 * Render simple Prev/Next pagination for the drill-down list.
	 *
	 * @param string $code    Target language code.
	 * @param int    $current Current page (1-based).
	 * @param int    $pages   Total page count.
	 * @return void
	 */
	private function render_coverage_pagination( $code, $current, $pages ) {
		if ( $pages < 2 ) {
			return;
		}

		echo '<p>';
		if ( $current > 1 ) {
			printf(
				'<a class="button" href="%s">%s</a> ',
				esc_url( $this->coverage_url( $code, $current - 1 ) ),
				esc_html__( '&larr; Previous', 'wakalang' )
			);
		}
		printf(
			/* translators: 1: current page number, 2: total page count. */
			esc_html__( 'Page %1$d of %2$d', 'wakalang' ),
			(int) $current,
			(int) $pages
		);
		echo ' ';
		if ( $current < $pages ) {
			printf(
				'<a class="button" href="%s">%s</a>',
				esc_url( $this->coverage_url( $code, $current + 1 ) ),
				esc_html__( 'Next &rarr;', 'wakalang' )
			);
		}
		echo '</p>';
	}

	/**
	 * The Tools-screen URL for a language's coverage drill-down (and page).
	 *
	 * @param string $code Target language code.
	 * @param int    $page Page number (omitted when 1).
	 * @return string
	 */
	private function coverage_url( $code, $page = 1 ) {
		$args = array( 'wakalang_coverage' => $code );

		if ( $page > 1 ) {
			$args['coverage_paged'] = (int) $page;
		}

		return add_query_arg( $args, menu_page_url( self::PAGE_SLUG, false ) );
	}

	/**
	 * Render the "String translations" section (site title / tagline per language).
	 *
	 * Lists each enabled, non-default language with two inputs (title + tagline).
	 * Arbitrary theme-string translation is a Pro concern (PRODUCT_SPEC §3.3); the
	 * free edition covers only the site's "face".
	 *
	 * @return void
	 */
	private function render_string_translations() {
		$languages = $this->translatable_languages();

		?>
		<h2><?php esc_html_e( 'String translations', 'wakalang' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Translate the site title and tagline for each language. The default language keeps the values from Settings → General.', 'wakalang' ); ?>
		</p>
		<?php

		if ( empty( $languages ) ) {
			?>
			<p class="description">
				<?php esc_html_e( 'Add an enabled, non-default language to translate these strings.', 'wakalang' ); ?>
			</p>
			<?php
			return;
		}

		$stored = $this->strings->get_all();
		?>
		<form method="post">
			<?php wp_nonce_field( self::NONCE ); ?>
			<input type="hidden" name="<?php echo esc_attr( self::ACTION ); ?>" value="save_string_translations" />
			<table class="form-table" role="presentation">
				<tbody>
					<?php foreach ( $languages as $language ) : ?>
						<?php
						$code     = $language->code();
						$blogname = isset( $stored[ $code ]['blogname'] ) ? $stored[ $code ]['blogname'] : '';
						$tagline  = isset( $stored[ $code ]['blogdescription'] ) ? $stored[ $code ]['blogdescription'] : '';
						$name_id  = 'wakalang-string-' . $code . '-blogname';
						$desc_id  = 'wakalang-string-' . $code . '-blogdescription';
						?>
						<tr>
							<th scope="row"><?php echo esc_html( $language->display_name() ); ?></th>
							<td>
								<p>
									<label for="<?php echo esc_attr( $name_id ); ?>"><?php esc_html_e( 'Site title', 'wakalang' ); ?></label><br />
									<input
										type="text"
										class="regular-text"
										id="<?php echo esc_attr( $name_id ); ?>"
										name="wakalang_string_translations[<?php echo esc_attr( $code ); ?>][blogname]"
										value="<?php echo esc_attr( $blogname ); ?>" />
								</p>
								<p>
									<label for="<?php echo esc_attr( $desc_id ); ?>"><?php esc_html_e( 'Tagline', 'wakalang' ); ?></label><br />
									<input
										type="text"
										class="regular-text"
										id="<?php echo esc_attr( $desc_id ); ?>"
										name="wakalang_string_translations[<?php echo esc_attr( $code ); ?>][blogdescription]"
										value="<?php echo esc_attr( $tagline ); ?>" />
								</p>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<?php submit_button( __( 'Save string translations', 'wakalang' ), 'primary' ); ?>
		</form>
		<?php
	}

	/**
	 * The enabled, non-default {@see \WakaLang\Language\Language} objects.
	 *
	 * @return array<int,\WakaLang\Language\Language>
	 */
	private function translatable_languages() {
		$default   = $this->repository->default_code();
		$languages = array();

		foreach ( $this->repository->enabled() as $language ) {
			if ( $language->code() !== $default ) {
				$languages[] = $language;
			}
		}

		return $languages;
	}

	/**
	 * Render a single nonce-protected action form with a submit button.
	 *
	 * @param string $action Action slug.
	 * @param string $label  Button label.
	 * @param string $type   Button type (primary/secondary/delete).
	 * @return void
	 */
	private function render_action_form( $action, $label, $type ) {
		?>
		<form method="post">
			<?php wp_nonce_field( self::NONCE ); ?>
			<input type="hidden" name="<?php echo esc_attr( self::ACTION ); ?>" value="<?php echo esc_attr( $action ); ?>" />
			<?php submit_button( $label, $type, 'submit', false ); ?>
		</form>
		<?php
	}

	/**
	 * Render the post-action status notice, if any.
	 *
	 * @return void
	 */
	private function render_notice() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only status flag for a notice.
		$status = isset( $_GET['wakalang_tools'] ) ? sanitize_key( wp_unslash( $_GET['wakalang_tools'] ) ) : '';

		if ( '' === $status ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only count for a notice.
		$count = isset( $_GET['count'] ) ? (int) $_GET['count'] : 0;

		$messages = array(
			'flushed'       => __( 'Rewrite rules flushed.', 'wakalang' ),
			'purged'        => sprintf(
				/* translators: %d: number of orphaned records removed. */
				_n( '%d orphaned record removed.', '%d orphaned records removed.', $count, 'wakalang' ),
				$count
			),
			'imported'      => __( 'Settings imported.', 'wakalang' ),
			'import_failed' => __( 'Import failed: the pasted text is not a valid WakaLang export.', 'wakalang' ),
			'strings_saved' => __( 'String translations saved.', 'wakalang' ),
		);

		if ( ! isset( $messages[ $status ] ) ) {
			return;
		}

		$class = 'import_failed' === $status ? 'notice-error' : 'notice-success';
		printf(
			'<div class="notice %s is-dismissible"><p>%s</p></div>',
			esc_attr( $class ),
			esc_html( $messages[ $status ] )
		);
	}
}
