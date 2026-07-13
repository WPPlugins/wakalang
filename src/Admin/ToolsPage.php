<?php
/**
 * "Tools" admin screen — maintenance utilities.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

use WakaLang\Application\DefaultLanguageAssignmentService;
use WakaLang\Diagnostics\MultilingualDoctor;
use WakaLang\Infrastructure\SettingsTransfer;
use WakaLang\Infrastructure\StringTranslations;
use WakaLang\Language\LanguageRepository;
use WakaLang\Migration\CutoverGuard;
use WakaLang\Migration\MigrationSource;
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
	 * "Translation coverage" panel.
	 *
	 * @var ToolsCoveragePanel
	 */
	private $coverage_panel;

	/**
	 * "Multilingual Doctor" panel, or null when no doctor is wired.
	 *
	 * @var ToolsDoctorPanel|null
	 */
	private $doctor_panel;

	/**
	 * Existing-content default-language assignment service.
	 *
	 * @var DefaultLanguageAssignmentService
	 */
	private $assignment;

	/**
	 * Migration cutover guard (Polylang / WPML), or null when unavailable.
	 *
	 * @var CutoverGuard|null
	 */
	private $cutover_guard;

	/**
	 * Candidate migration sources.
	 *
	 * @var array<int,MigrationSource>
	 */
	private $sources;

	/**
	 * Active sidebar section id during render(); empty outside a render pass.
	 *
	 * Set at the top of {@see render()} so the per-section form renderers can emit
	 * the hidden `tab` field that keeps a POST's PRG redirect on the same section.
	 *
	 * @var string
	 */
	private $current_tab = '';

	/**
	 * Constructor.
	 *
	 * @param OrphanScanner                    $scanner    Orphaned-record scanner.
	 * @param SettingsTransfer                 $transfer   Settings export/import service.
	 * @param LanguageRepository               $repository Language registry.
	 * @param StringTranslations               $strings    Site title / tagline translation store.
	 * @param CoverageReport                   $coverage   Untranslated-content coverage report.
	 * @param DefaultLanguageAssignmentService $assignment    Existing-content default-language assignment service.
	 * @param CutoverGuard|null                $cutover_guard Migration cutover guard, or null to hide the section.
	 * @param array<int,MigrationSource>       $sources       Candidate migration sources.
	 * @param MultilingualDoctor|null          $doctor        Multilingual doctor, or null to hide the Doctor section.
	 */
	public function __construct( OrphanScanner $scanner, SettingsTransfer $transfer, LanguageRepository $repository, StringTranslations $strings, CoverageReport $coverage, DefaultLanguageAssignmentService $assignment, CutoverGuard $cutover_guard = null, array $sources = array(), MultilingualDoctor $doctor = null ) {
		$this->scanner        = $scanner;
		$this->transfer       = $transfer;
		$this->repository     = $repository;
		$this->strings        = $strings;
		$this->coverage_panel = new ToolsCoveragePanel( $coverage );
		$this->doctor_panel   = null !== $doctor ? new ToolsDoctorPanel( $doctor ) : null;
		$this->assignment     = $assignment;
		$this->cutover_guard  = $cutover_guard;
		$this->sources        = $sources;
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
		$hook = add_submenu_page(
			LanguagesPage::MENU_SLUG,
			__( 'WakaLang Tools', 'wakalang' ),
			__( 'Tools', 'wakalang' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render' )
		);

		( new HelpTabs() )->register( $hook );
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
		} elseif ( 'assign_default_language' === $action ) {
			$this->handle_default_language_assignment();
		} elseif ( 'restore_migration_backup' === $action ) {
			$this->handle_restore_backup();
		} elseif ( 0 === strpos( $action, 'migrate_' ) ) {
			$this->handle_migrate( substr( $action, strlen( 'migrate_' ) ) );
		}
	}

	/**
	 * Assign the default language to published content with no language row.
	 *
	 * @return void
	 */
	private function handle_default_language_assignment() {
		$result = $this->assignment->assign();

		$args = array(
			'wakalang_tools' => 'default_language_assigned',
			'assigned'       => (int) $result['assigned'],
			'skipped'        => (int) $result['skipped'],
			'failed'         => (int) $result['failed'],
		);

		$tab = $this->posted_tab();
		if ( '' !== $tab ) {
			$args['tab'] = $tab;
		}

		wp_safe_redirect( add_query_arg( $args, menu_page_url( self::PAGE_SLUG, false ) ) );
		exit;
	}

	/**
	 * Cut over translation relationships from a detected source plugin.
	 *
	 * Nonce + capability are verified in handle_actions() before dispatching
	 * here. {@see CutoverGuard::cutover()} snapshots settings/languages first
	 * (see {@see handle_restore_backup()}), then imports exactly what
	 * {@see Migrator::migrate()} would. Imported languages may add URL
	 * prefixes, so rewrite rules are refreshed.
	 *
	 * @param string $source_id Source id (e.g. `polylang`).
	 * @return void
	 */
	private function handle_migrate( $source_id ) {
		$source = $this->available_source( (string) $source_id );

		if ( null === $this->cutover_guard || null === $source ) {
			$this->redirect( 'migrate_failed' );
		}

		$result = $this->cutover_guard->cutover( $source );

		// Newly registered languages introduce URL prefixes — refresh rewrite rules.
		flush_rewrite_rules();
		$this->redirect( 'migrated', (int) $result['links']['imported'] );
	}

	/**
	 * Restore settings + the language registry from the pre-cutover backup.
	 *
	 * Nonce + capability are verified in handle_actions() before dispatching
	 * here. Does not touch translation links (see CutoverGuard's rollback
	 * report — those are not tracked for automated rollback).
	 *
	 * @return void
	 */
	private function handle_restore_backup() {
		if ( null === $this->cutover_guard || ! $this->cutover_guard->restore_backup() ) {
			$this->redirect( 'migration_restore_failed' );
		}

		// The restored registry may reintroduce or drop URL prefixes.
		flush_rewrite_rules();
		$this->redirect( 'migration_restored' );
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

		$tab = $this->posted_tab();
		if ( '' !== $tab ) {
			$args['tab'] = $tab;
		}

		wp_safe_redirect( add_query_arg( $args, menu_page_url( self::PAGE_SLUG, false ) ) );
		exit;
	}

	/**
	 * The Tools sidebar sections: id => { label, icon, callback }.
	 *
	 * The `migrate` section is registered only when a cutover guard is wired and
	 * at least one source is detected, so a normal site never sees an empty
	 * migrate pane. The registry is the single source of truth for the sidebar, the
	 * `?tab=` allowlist ({@see active_tab()}) and the PRG tab allowlist
	 * ({@see posted_tab()}).
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function sections() {
		$sections = array(
			'rewrite'  => array(
				'label'    => __( 'Rewrite rules', 'wakalang' ),
				'icon'     => 'update',
				'callback' => array( $this, 'render_rewrite_section' ),
			),
			'records'  => array(
				'label'    => __( 'Translation records', 'wakalang' ),
				'icon'     => 'admin-links',
				'callback' => array( $this, 'render_records_section' ),
			),
			'assign'   => array(
				'label'    => __( 'Existing content language assignment', 'wakalang' ),
				'icon'     => 'tag',
				'callback' => array( $this, 'render_default_language_assignment' ),
			),
			'coverage' => array(
				'label'    => __( 'Translation coverage', 'wakalang' ),
				'icon'     => 'chart-bar',
				'callback' => array( $this->coverage_panel, 'render' ),
			),
			'strings'  => array(
				'label'    => __( 'String translations', 'wakalang' ),
				'icon'     => 'translation',
				'callback' => array( $this, 'render_string_translations' ),
			),
		);

		if ( null !== $this->doctor_panel ) {
			$sections['doctor'] = array(
				'label'    => __( 'Multilingual Doctor', 'wakalang' ),
				'icon'     => 'heart',
				'callback' => array( $this->doctor_panel, 'render' ),
			);
		}

		if ( null !== $this->cutover_guard && ! empty( $this->available_sources() ) ) {
			$sections['migrate'] = array(
				'label'    => __( 'Migrate from another plugin', 'wakalang' ),
				'icon'     => 'migrate',
				'callback' => array( $this, 'render_migration' ),
			);
		}

		$sections['transfer'] = array(
			'label'    => __( 'Import and export settings', 'wakalang' ),
			'icon'     => 'database',
			'callback' => array( $this, 'render_transfer_section' ),
		);

		return $sections;
	}

	/**
	 * The active sidebar section, allowlisted from the read-only `tab` query var.
	 *
	 * @return string
	 */
	private function active_tab() {
		$sections = $this->sections();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab selection for display; allowlisted below.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';

		return isset( $sections[ $tab ] ) ? $tab : 'rewrite';
	}

	/**
	 * The section id carried on a POST, allowlisted against the registry.
	 *
	 * Used to keep a PRG redirect on the same sidebar section. Nonce is verified
	 * in handle_actions() before any handler reads this.
	 *
	 * @return string
	 */
	private function posted_tab() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in handle_actions() before dispatch.
		$tab = isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : '';

		return isset( $this->sections()[ $tab ] ) ? $tab : '';
	}

	/**
	 * Emit the hidden `tab` field so a POST's PRG redirect keeps the section.
	 *
	 * @return void
	 */
	private function tab_field() {
		if ( '' === $this->current_tab ) {
			return;
		}

		printf( '<input type="hidden" name="tab" value="%s" />', esc_attr( $this->current_tab ) );
	}

	/**
	 * Render the Tools screen (shared shell: left sidebar + content card).
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$sections          = $this->sections();
		$active            = $this->active_tab();
		$this->current_tab = $active;
		$base              = menu_page_url( self::PAGE_SLUG, false );

		$nav_items = array();
		foreach ( $sections as $id => $section ) {
			$nav_items[] = array(
				'id'    => $id,
				'label' => $section['label'],
				'url'   => 'rewrite' === $id ? $base : add_query_arg( 'tab', $id, $base ),
				'icon'  => $section['icon'],
			);
		}
		?>
		<div class="wrap">
			<?php ( new AdminHeader() )->render( self::PAGE_SLUG ); ?>
			<h1><?php esc_html_e( 'Tools', 'wakalang' ); ?></h1>

			<?php $this->render_notice(); ?>

			<hr class="wp-header-end" />

			<?php
			AdminShell::render_layout(
				$nav_items,
				$active,
				__( 'WakaLang tools sections', 'wakalang' ),
				function () use ( $sections, $active ) {
					call_user_func( $sections[ $active ]['callback'] );
				}
			);
			?>
		</div>
		<?php
	}

	/**
	 * Render the "Rewrite rules" section.
	 *
	 * @return void
	 */
	private function render_rewrite_section() {
		?>
		<h2><?php esc_html_e( 'Rewrite rules', 'wakalang' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Rebuild the language URL rules if prefixed URLs stop resolving.', 'wakalang' ); ?>
		</p>
		<?php $this->render_action_form( 'flush_rewrite', __( 'Flush rewrite rules', 'wakalang' ), 'secondary' ); ?>
		<?php
	}

	/**
	 * Render the "Translation records" section.
	 *
	 * @return void
	 */
	private function render_records_section() {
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
		<?php $this->render_action_form( 'purge_orphans', __( 'Delete orphaned records', 'wakalang' ), 'delete' ); ?>
		<?php
	}

	/**
	 * Render the "Import and export settings" section.
	 *
	 * @return void
	 */
	private function render_transfer_section() {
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
			<?php wp_nonce_field( self::NONCE ); ?>
			<input type="hidden" name="<?php echo esc_attr( self::ACTION ); ?>" value="import_settings" />
			<?php $this->tab_field(); ?>
			<textarea class="large-text code" rows="8" name="wakalang_import_json"></textarea>
			<?php submit_button( __( 'Import settings', 'wakalang' ), 'secondary' ); ?>
		</form>
		<?php
	}

	/**
	 * Render the default-language assignment preview and action.
	 *
	 * @return void
	 */
	private function render_default_language_assignment() {
		$preview = $this->assignment->preview();
		?>
		<h2><?php esc_html_e( 'Existing content language assignment', 'wakalang' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Assign the default language to published content that has no WakaLang language row yet. This tags existing content; it does not translate content.', 'wakalang' ); ?>
		</p>
		<p>
			<?php
			printf(
				/* translators: 1: unassigned content count, 2: default language code. */
				esc_html__( '%1$d published item(s) are unassigned and can be tagged as %2$s.', 'wakalang' ),
				(int) $preview['total'],
				esc_html( $preview['default_language'] )
			);
			?>
		</p>
		<?php if ( ! empty( $preview['post_types'] ) ) : ?>
			<ul>
				<?php foreach ( $preview['post_types'] as $row ) : ?>
					<li>
						<?php
						printf(
							/* translators: 1: post type slug, 2: unassigned content count. */
							esc_html__( '%1$s: %2$d', 'wakalang' ),
							esc_html( $row['post_type'] ),
							(int) $row['count']
						);
						?>
					</li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>
		<?php $this->render_action_form( 'assign_default_language', __( 'Assign default language', 'wakalang' ), 'primary' ); ?>
		<?php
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
			<?php $this->tab_field(); ?>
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
	 * Render the "Migrate from another plugin" section.
	 *
	 * For each detected source (Polylang / WPML) it shows an import button and a
	 * "Preview" link. The preflight — which walks the whole source translation
	 * graph — runs only for the source the admin explicitly previews
	 * (`?wakalang_migrate=<id>`), so opening the Tools page never triggers it. The
	 * section is hidden entirely when no cutover guard is wired or no source is
	 * present. A "Restore last backup" action appears once a cutover has actually
	 * run (see {@see handle_migrate()}), for undoing the settings/language part of
	 * a cutover — {@see CutoverGuard}'s rollback report explains what that does
	 * and does not cover.
	 *
	 * @return void
	 */
	private function render_migration() {
		$sources = $this->available_sources();

		if ( null === $this->cutover_guard || empty( $sources ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only preview selector (GET).
		$selected = isset( $_GET['wakalang_migrate'] ) ? sanitize_key( wp_unslash( $_GET['wakalang_migrate'] ) ) : '';
		?>
		<h2><?php esc_html_e( 'Migrate from another plugin', 'wakalang' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Import existing language assignments and translation groups into WakaLang. Post content and slugs are never moved, and nothing is sent anywhere.', 'wakalang' ); ?>
		</p>
		<?php
		foreach ( $sources as $source ) {
			?>
			<h3><?php echo esc_html( $source->label() ); ?></h3>
			<?php
			if ( $source->id() === $selected ) {
				$this->render_migration_preview( $source );
			} else {
				printf(
					'<p><a href="%s">%s</a></p>',
					esc_url(
						add_query_arg(
							array(
								'tab'              => 'migrate',
								'wakalang_migrate' => $source->id(),
							),
							menu_page_url( self::PAGE_SLUG, false )
						)
					),
					esc_html__( 'Preview import', 'wakalang' )
				);
			}

			$this->render_action_form(
				'migrate_' . $source->id(),
				sprintf(
					/* translators: %s: source plugin name (e.g. Polylang). */
					__( 'Import from %s', 'wakalang' ),
					$source->label()
				),
				'primary'
			);
		}

		if ( $this->cutover_guard->has_backup() ) {
			?>
			<h3><?php esc_html_e( 'Undo a cutover', 'wakalang' ); ?></h3>
			<p class="description">
				<?php esc_html_e( 'Restores settings and the language registry from immediately before the last cutover. Translation links that were imported are not removed — review them on the Translation records tab.', 'wakalang' ); ?>
			</p>
			<?php $this->render_action_form( 'restore_migration_backup', __( 'Restore last backup', 'wakalang' ), 'secondary' ); ?>
			<?php
		}
	}

	/**
	 * Render the preflight report for one migration source: the base plan, a URL
	 * diff summary, integrity findings, a downloadable redirect CSV, and the
	 * rollback report — all from the single {@see CutoverGuard::preflight()} call
	 * WP-CLI's `wakalang cutover` command also uses.
	 *
	 * @param MigrationSource $source Source to preview.
	 * @return void
	 */
	private function render_migration_preview( MigrationSource $source ) {
		$plan = $this->cutover_guard->preflight( $source );
		?>
		<p>
			<?php
			printf(
				/* translators: 1: translation group count, 2: importable link count, 3: new language count. */
				esc_html__( 'Detected %1$d translation group(s), %2$d importable link(s), and %3$d new language(s).', 'wakalang' ),
				(int) $plan['groups']['total'],
				(int) $plan['links']['imported'],
				count( $plan['languages']['imported'] )
			);
			?>
		</p>
		<?php if ( (int) $plan['links']['already_linked'] > 0 || (int) $plan['links']['unknown_language'] > 0 ) : ?>
			<p class="description">
				<?php
				printf(
					/* translators: 1: already-linked link count, 2: unmapped-language link count. */
					esc_html__( '%1$d already linked in WakaLang, %2$d in a language not registered here.', 'wakalang' ),
					(int) $plan['links']['already_linked'],
					(int) $plan['links']['unknown_language']
				);
				?>
			</p>
			<?php
		endif;

		$this->render_integrity_findings( $plan['integrity'] );

		if ( (int) $plan['url_diffs_changed'] > 0 ) {
			?>
			<p>
				<?php
				printf(
					/* translators: %d: number of URLs that would change. */
					esc_html__( '%d URL(s) would change. Redirect CSV (old_url, new_url, status) for your redirect mechanism of choice:', 'wakalang' ),
					(int) $plan['url_diffs_changed']
				);
				?>
			</p>
			<textarea class="large-text code" rows="6" readonly="readonly"><?php echo esc_textarea( $plan['redirect_csv'] ); ?></textarea>
			<?php
		}
	}

	/**
	 * Render the duplicate / orphaned / incomplete-group findings of a preflight.
	 *
	 * @param array<string,array<int,array<string,mixed>>> $integrity CutoverGuard::preflight()'s `integrity` entry.
	 * @return void
	 */
	private function render_integrity_findings( array $integrity ) {
		$duplicates = count( $integrity['duplicates'] );
		$orphaned   = count( $integrity['orphaned'] );
		$incomplete = count( $integrity['incomplete_groups'] );

		if ( 0 === $duplicates && 0 === $orphaned && 0 === $incomplete ) {
			return;
		}
		?>
		<p class="description">
			<?php
			printf(
				/* translators: 1: duplicate reference count, 2: orphaned reference count, 3: incomplete group count. */
				esc_html__( 'Source data findings: %1$d duplicate reference(s), %2$d reference(s) to content that no longer exists, %3$d translation group(s) missing a language.', 'wakalang' ),
				$duplicates,
				$orphaned,
				$incomplete
			);
			?>
		</p>
		<?php
	}

	/**
	 * The detected (available) migration sources.
	 *
	 * @return array<int,MigrationSource>
	 */
	private function available_sources() {
		$available = array();

		foreach ( $this->sources as $source ) {
			if ( $source->is_available() ) {
				$available[] = $source;
			}
		}

		return $available;
	}

	/**
	 * The available migration source with a given id, or null.
	 *
	 * @param string $source_id Source id.
	 * @return MigrationSource|null
	 */
	private function available_source( $source_id ) {
		foreach ( $this->available_sources() as $source ) {
			if ( $source->id() === (string) $source_id ) {
				return $source;
			}
		}

		return null;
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
			<?php $this->tab_field(); ?>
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
		$count    = isset( $_GET['count'] ) ? (int) $_GET['count'] : 0;
		$assigned = isset( $_GET['assigned'] ) ? (int) $_GET['assigned'] : 0;
		$skipped  = isset( $_GET['skipped'] ) ? (int) $_GET['skipped'] : 0;
		$failed   = isset( $_GET['failed'] ) ? (int) $_GET['failed'] : 0;

		$messages = array(
			'flushed'                   => __( 'Rewrite rules flushed.', 'wakalang' ),
			'purged'                    => sprintf(
				/* translators: %d: number of orphaned records removed. */
				_n( '%d orphaned record removed.', '%d orphaned records removed.', $count, 'wakalang' ),
				$count
			),
			'imported'                  => __( 'Settings imported.', 'wakalang' ),
			'import_failed'             => __( 'Import failed: the pasted text is not a valid WakaLang export.', 'wakalang' ),
			'strings_saved'             => __( 'String translations saved.', 'wakalang' ),
			'migrated'                  => sprintf(
				/* translators: %d: number of translation links imported. */
				_n( 'Imported %d translation link.', 'Imported %d translation links.', $count, 'wakalang' ),
				$count
			),
			'migrate_failed'            => __( 'Migration failed: the source plugin was not detected.', 'wakalang' ),
			'migration_restored'        => __( 'Settings and the language registry were restored from the pre-cutover backup.', 'wakalang' ),
			'migration_restore_failed'  => __( 'Restore failed: no pre-cutover backup was found.', 'wakalang' ),
			'default_language_assigned' => sprintf(
				/* translators: 1: assigned count, 2: skipped count, 3: failed count. */
				__( 'Default-language assignment complete: assigned %1$d, skipped %2$d, failed %3$d.', 'wakalang' ),
				$assigned,
				$skipped,
				$failed
			),
		);

		if ( ! isset( $messages[ $status ] ) ) {
			return;
		}

		$class = in_array( $status, array( 'import_failed', 'migrate_failed', 'migration_restore_failed' ), true ) || ( 'default_language_assigned' === $status && $failed > 0 ) ? 'notice-error' : 'notice-success';
		printf(
			'<div class="notice %s is-dismissible"><p>%s</p></div>',
			esc_attr( $class ),
			esc_html( $messages[ $status ] )
		);
	}
}
