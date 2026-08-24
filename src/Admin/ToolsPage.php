<?php
/**
 * "Tools" admin screen — maintenance utilities.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

use WakaLang\Application\DefaultLanguageAssignmentService;
use WakaLang\Application\NeedsUpdateResolutionService;
use WakaLang\Diagnostics\MultilingualDoctor;
use WakaLang\Infrastructure\SettingsTransfer;
use WakaLang\Infrastructure\StringTranslations;
use WakaLang\Language\LanguageRepository;
use WakaLang\Migration\CutoverGuard;
use WakaLang\Migration\MigrationSource;
use WakaLang\Migration\RelationshipTransfer;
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
	 * The "Translation coverage" sidebar section id, also used as the `tab`
	 * value {@see ToolsCoveragePanel}'s own bulk-resolve form (#439) posts back —
	 * shared so that field can never drift from {@see sections()}'s own key.
	 */
	const COVERAGE_TAB = 'coverage';

	/**
	 * Above this many translation links the relationship export is offered as a
	 * download only: inlining a multi-megabyte payload into a readonly textarea
	 * (escaped, pretty-printed) helps nobody who could not click Download.
	 */
	const MAX_INLINE_RELATIONS = 500;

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
	 * Needs-update bulk resolution service (#439 coverage drill-down).
	 *
	 * @var NeedsUpdateResolutionService
	 */
	private $needs_update_resolver;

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
	 * Translation relationship export/import service, or null to hide the section.
	 *
	 * @var RelationshipTransfer|null
	 */
	private $relations;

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
	 * @param NeedsUpdateResolutionService     $needs_update_resolver Needs-update bulk resolution service.
	 * @param CutoverGuard|null                $cutover_guard Migration cutover guard, or null to hide the section.
	 * @param array<int,MigrationSource>       $sources       Candidate migration sources.
	 * @param MultilingualDoctor|null          $doctor        Multilingual doctor, or null to hide the Doctor section.
	 * @param RelationshipTransfer|null        $relations     Translation relationship transfer, or null to hide that section.
	 */
	public function __construct( OrphanScanner $scanner, SettingsTransfer $transfer, LanguageRepository $repository, StringTranslations $strings, CoverageReport $coverage, DefaultLanguageAssignmentService $assignment, NeedsUpdateResolutionService $needs_update_resolver, ?CutoverGuard $cutover_guard = null, array $sources = array(), ?MultilingualDoctor $doctor = null, ?RelationshipTransfer $relations = null ) {
		$this->scanner               = $scanner;
		$this->transfer              = $transfer;
		$this->repository            = $repository;
		$this->strings               = $strings;
		$this->coverage_panel        = new ToolsCoveragePanel( $coverage );
		$this->doctor_panel          = null !== $doctor ? new ToolsDoctorPanel( $doctor ) : null;
		$this->assignment            = $assignment;
		$this->needs_update_resolver = $needs_update_resolver;
		$this->cutover_guard         = $cutover_guard;
		$this->sources               = $sources;
		$this->relations             = $relations;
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
		} elseif ( null !== $this->relations && 'export_relations' === $action ) {
			$this->handle_relations_export( $this->relations );
		} elseif ( null !== $this->relations && ( 'preview_relations' === $action || 'import_relations' === $action ) ) {
			$this->handle_relations_import( $this->relations, 'import_relations' === $action );
		} elseif ( null !== $this->relations && 'continue_relations_import' === $action ) {
			$this->handle_relations_continue( $this->relations );
		} elseif ( 'save_string_translations' === $action ) {
			$this->handle_string_translations();
		} elseif ( 'assign_default_language' === $action ) {
			$this->handle_default_language_assignment();
		} elseif ( 'resolve_needs_update' === $action ) {
			$this->handle_resolve_needs_update();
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
			'remaining'      => (int) $result['remaining'],
		);

		$tab = $this->posted_tab();
		if ( '' !== $tab ) {
			$args['tab'] = $tab;
		}

		wp_safe_redirect( add_query_arg( $args, menu_page_url( self::PAGE_SLUG, false ) ) );
		exit;
	}

	/**
	 * Clear the needs-update marker on a bulk selection from the coverage
	 * drill-down (issue #439).
	 *
	 * @return void
	 */
	private function handle_resolve_needs_update() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the shared Tools nonce is verified in handle_actions() before dispatch.
		$raw = isset( $_POST['wakalang_resolve_ids'] ) && is_array( $_POST['wakalang_resolve_ids'] ) ? array_map(
			static function ( $id ) {
				return is_scalar( $id ) ? absint( $id ) : 0;
			},
			// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the shared Tools nonce is verified in handle_actions(); every scalar selection is normalized with absint and the service validates it again.
			wp_unslash( $_POST['wakalang_resolve_ids'] )
		) : array();

		// resolve_ids() already sanitizes/dedupes/int-casts internally (mirroring
		// DefaultLanguageAssignmentService::assign_ids()) — pass the raw selection
		// through rather than normalizing it twice.
		$result = $this->needs_update_resolver->resolve_ids( (array) $raw );

		$args = array(
			'wakalang_tools' => 'needs_update_resolved',
			'resolved'       => (int) $result['resolved'],
			'skipped'        => (int) $result['skipped'],
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in handle_actions() before dispatch.
		$stale_language = isset( $_POST['wakalang_coverage_stale'] ) ? sanitize_key( wp_unslash( $_POST['wakalang_coverage_stale'] ) ) : '';
		if ( '' !== $stale_language ) {
			$args['wakalang_coverage_stale'] = $stale_language;
		}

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
	 * Send the translation relationship export as a JSON download.
	 *
	 * Nonce + capability are verified in handle_actions() before dispatching here.
	 *
	 * @param RelationshipTransfer $relations Translation relationship transfer.
	 * @return void
	 */
	private function handle_relations_export( RelationshipTransfer $relations ) {
		$this->send_download( 'wakalang-translation-relations.json', $relations->export_json() );
	}

	/**
	 * Run a relationship import preview or a real import on the submitted payload.
	 *
	 * The payload comes from the pasted textarea, or from an uploaded file when one
	 * was chosen. The resulting report is stashed for the redirected-to render pass
	 * (PRG), keyed to the current user so two admins never read each other's report.
	 *
	 * Nonce + capability are verified in handle_actions() before dispatching here.
	 *
	 * @param RelationshipTransfer $relations Translation relationship transfer.
	 * @param bool                 $execute   Whether to write (true) or only report (false).
	 * @return void
	 */
	private function handle_relations_import( RelationshipTransfer $relations, $execute ) {
		$json = $this->read_uploaded_file( 'wakalang_relations_file' );

		if ( '' === $json ) {
			// Raw JSON: only unslash here — running sanitize_text_field over the whole
			// blob would corrupt it. Every decoded value is validated by the transfer.
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- see note above; nonce verified in handle_actions().
			$json = isset( $_POST['wakalang_relations_json'] ) ? (string) wp_unslash( $_POST['wakalang_relations_json'] ) : '';
		}

		$this->run_relations_import( $relations, $json, $execute );
	}

	/**
	 * Resubmit the payload stashed by a real import that hit the per-run link
	 * limit (issue #444), so continuing a large import never requires re-pasting
	 * or re-uploading the same file.
	 *
	 * Nonce + capability are verified in handle_actions() before dispatching here.
	 *
	 * @param RelationshipTransfer $relations Translation relationship transfer.
	 * @return void
	 */
	private function handle_relations_continue( RelationshipTransfer $relations ) {
		$json = get_transient( $this->relations_pending_json_key() );

		if ( ! is_string( $json ) || '' === $json ) {
			$this->redirect( 'relations_failed' );
		}

		$this->run_relations_import( $relations, $json, true );
	}

	/**
	 * Run a relationship import preview or a real import on a payload, whether it
	 * came from the upload/textarea or from the "continue importing" stash.
	 *
	 * A real import that still leaves work behind (the per-run link limit was
	 * reached) stashes the same payload again so "Continue importing" can resume
	 * it; otherwise any earlier stash is cleared.
	 *
	 * @param RelationshipTransfer $relations Translation relationship transfer.
	 * @param string               $json      Exported JSON payload.
	 * @param bool                 $execute   Whether to write (true) or only report (false).
	 * @return void
	 */
	private function run_relations_import( RelationshipTransfer $relations, $json, $execute ) {
		$report = $execute ? $relations->import( $json ) : $relations->preview( $json );

		if ( is_wp_error( $report ) ) {
			$this->redirect( 'relations_failed' );
		}

		if ( $execute ) {
			if ( ! empty( $report['reasons']['limit_reached'] ) ) {
				set_transient( $this->relations_pending_json_key(), $json, 5 * MINUTE_IN_SECONDS );
			} else {
				delete_transient( $this->relations_pending_json_key() );
			}
		}

		set_transient( $this->relations_report_key(), $report, 5 * MINUTE_IN_SECONDS );
		$this->redirect( $execute ? 'relations_imported' : 'relations_previewed' );
	}

	/**
	 * An uploaded file's contents, or '' when none was chosen.
	 *
	 * Overridable seam: reading a real upload needs `is_uploaded_file()` to be true,
	 * which it never is for a file a test writes — so the unit suite replaces this
	 * method wholesale and the body is excluded from coverage rather than faked.
	 *
	 * @codeCoverageIgnore
	 *
	 * @param string $field Upload field name.
	 * @return string
	 */
	protected function read_uploaded_file( $field ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in handle_actions() before dispatch.
		if ( ! isset( $_FILES[ $field ]['tmp_name'] ) || ! isset( $_FILES[ $field ]['error'] ) ) {
			return '';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- upload metadata; nonce verified in handle_actions().
		if ( UPLOAD_ERR_OK !== (int) $_FILES[ $field ]['error'] ) {
			return '';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated as a genuine upload below; nonce verified in handle_actions().
		$tmp_name = (string) $_FILES[ $field ]['tmp_name'];

		if ( ! is_uploaded_file( $tmp_name ) ) {
			return '';
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a local upload, not a remote request.
		$content = file_get_contents( $tmp_name );

		return false === $content ? '' : (string) $content;
	}

	/**
	 * Stream a generated file to the browser and stop.
	 *
	 * Overridable seam: sending real headers and ending the request can never run
	 * inside the test process, so the unit suite captures the download instead of
	 * executing this body.
	 *
	 * @codeCoverageIgnore
	 *
	 * @param string $filename Download filename.
	 * @param string $body     File contents.
	 * @return void
	 */
	protected function send_download( $filename, $body ) {
		nocache_headers();
		header( 'Content-Type: application/json; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- raw file download body, not HTML.
		exit;
	}

	/**
	 * Transient key holding the current user's last relationship import report.
	 *
	 * @return string
	 */
	private function relations_report_key() {
		return 'wakalang_relations_report_' . get_current_user_id();
	}

	/**
	 * Transient key holding the payload of a real import that hit the per-run
	 * link limit, so "Continue importing" (issue #444) can resubmit it without
	 * the admin re-pasting/re-uploading the file.
	 *
	 * @return string
	 */
	private function relations_pending_json_key() {
		return 'wakalang_relations_pending_json_' . get_current_user_id();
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
			'rewrite'          => array(
				'label'    => __( 'Rewrite rules', 'wakalang' ),
				'icon'     => 'update',
				'callback' => array( $this, 'render_rewrite_section' ),
			),
			'records'          => array(
				'label'    => __( 'Translation records', 'wakalang' ),
				'icon'     => 'admin-links',
				'callback' => array( $this, 'render_records_section' ),
			),
			'assign'           => array(
				'label'    => __( 'Existing content language assignment', 'wakalang' ),
				'icon'     => 'tag',
				'callback' => array( $this, 'render_default_language_assignment' ),
			),
			self::COVERAGE_TAB => array(
				'label'    => __( 'Translation coverage', 'wakalang' ),
				'icon'     => 'chart-bar',
				'callback' => array( $this->coverage_panel, 'render' ),
			),
			'strings'          => array(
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

		if ( null !== $this->relations ) {
			$sections['relations'] = array(
				'label'    => __( 'Import and export translation relationships', 'wakalang' ),
				'icon'     => 'share',
				'callback' => array( $this, 'render_relations_section' ),
			);
		}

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
		<?php
		$this->render_action_form(
			'purge_orphans',
			__( 'Delete orphaned records', 'wakalang' ),
			'delete',
			__( 'Delete all orphaned translation records? This cannot be undone.', 'wakalang' )
		);
		?>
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
	 * Render the "Import and export translation relationships" section.
	 *
	 * Language assignments and translation groups live in a WakaLang table, so a
	 * WordPress WXR export does not carry them (issue #347). This section moves
	 * them between sites: objects travel by post type + slug, never by id.
	 *
	 * @return void
	 */
	private function render_relations_section() {
		// Registered only when the transfer is wired (see sections()).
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
		<?php $this->render_action_form( 'export_relations', __( 'Download translation relationships', 'wakalang' ), 'primary' ); ?>
		<?php if ( $links <= self::MAX_INLINE_RELATIONS ) : ?>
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
			<?php wp_nonce_field( self::NONCE ); ?>
			<?php $this->tab_field(); ?>
			<p>
				<label for="wakalang-relations-file"><?php esc_html_e( 'Exported file', 'wakalang' ); ?></label><br />
				<input type="file" id="wakalang-relations-file" name="wakalang_relations_file" accept="application/json,.json" />
			</p>
			<p class="description"><?php esc_html_e( 'Or paste the exported JSON:', 'wakalang' ); ?></p>
			<textarea class="large-text code" rows="8" name="wakalang_relations_json"></textarea>
			<p class="submit">
				<button type="submit" class="button" name="<?php echo esc_attr( self::ACTION ); ?>" value="preview_relations">
					<?php esc_html_e( 'Preview import', 'wakalang' ); ?>
				</button>
				<button type="submit" class="button button-primary" name="<?php echo esc_attr( self::ACTION ); ?>" value="import_relations">
					<?php esc_html_e( 'Import translation relationships', 'wakalang' ); ?>
				</button>
			</p>
		</form>
		<?php
		$this->render_relations_report();
	}

	/**
	 * Render the report stashed by the last preview/import, then forget it.
	 *
	 * @return void
	 */
	private function render_relations_report() {
		$report = get_transient( $this->relations_report_key() );

		if ( ! is_array( $report ) || ! isset( $report['links'] ) ) {
			return;
		}

		delete_transient( $this->relations_report_key() );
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
		$this->render_relations_continue( $report );
	}

	/**
	 * Render the "Continue importing" action when a real import left work
	 * unprocessed (issue #444): the per-run link limit means a large payload can
	 * need more than one run to fully land. Hidden for a preview (nothing was
	 * stashed to resume) and once nothing remains.
	 *
	 * @param array<string,mixed> $report Last import/preview report.
	 * @return void
	 */
	private function render_relations_continue( array $report ) {
		$remaining = isset( $report['reasons']['limit_reached'] ) ? (int) $report['reasons']['limit_reached'] : 0;

		if ( empty( $report['executed'] ) || $remaining <= 0 ) {
			return;
		}

		if ( false === get_transient( $this->relations_pending_json_key() ) ) {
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
		$this->render_action_form( 'continue_relations_import', __( 'Continue importing', 'wakalang' ), 'primary' );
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
		<?php if ( (int) $preview['total'] > DefaultLanguageAssignmentService::DEFAULT_LIMIT ) : ?>
			<p class="description">
				<?php
				printf(
					/* translators: %d: maximum items assigned per click. */
					esc_html__( 'This assigns up to %d item(s) per click; run it again to work through the rest of a larger backlog.', 'wakalang' ),
					(int) DefaultLanguageAssignmentService::DEFAULT_LIMIT
				);
				?>
			</p>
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
				'primary',
				sprintf(
					/* translators: %s: source plugin name (e.g. Polylang). */
					__( 'Import translation relationships from %s? This writes language assignments and translation groups into WakaLang.', 'wakalang' ),
					$source->label()
				)
			);
		}

		if ( $this->cutover_guard->has_backup() ) {
			?>
			<h3><?php esc_html_e( 'Undo a cutover', 'wakalang' ); ?></h3>
			<p class="description">
				<?php esc_html_e( 'Restores settings and the language registry from immediately before the last cutover. Translation links that were imported are not removed — review them on the Translation records tab.', 'wakalang' ); ?>
			</p>
			<?php
			$this->render_action_form(
				'restore_migration_backup',
				__( 'Restore last backup', 'wakalang' ),
				'secondary',
				__( 'Restore settings and the language registry from the pre-cutover backup? Current settings will be overwritten.', 'wakalang' )
			);
			?>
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
				(int) $duplicates,
				(int) $orphaned,
				(int) $incomplete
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
	 * @param string $action  Action slug.
	 * @param string $label   Button label.
	 * @param string $type    Button type (primary/secondary/delete).
	 * @param string $confirm Confirmation message for a destructive action, or ''
	 *                        to submit without asking (issue #444). Read by
	 *                        assets/admin/admin-actions.js.
	 * @return void
	 */
	private function render_action_form( $action, $label, $type, $confirm = '' ) {
		?>
		<form method="post">
			<?php self::render_form_action_fields( $action ); ?>
			<?php $this->tab_field(); ?>
			<?php
			submit_button(
				$label,
				$type,
				'submit',
				false,
				'' !== $confirm ? array( 'data-wakalang-confirm' => $confirm ) : array()
			);
			?>
		</form>
		<?php
	}

	/**
	 * Render the nonce + action hidden field shared by every Tools-screen POST
	 * form. Public and static so a panel that builds its own form body around
	 * a Tools action — {@see ToolsCoveragePanel}'s bulk "Mark as current"
	 * selection (#439) — posts to the same {@see handle_actions()} dispatch
	 * without re-deriving the nonce/action wiring itself.
	 *
	 * @param string $action Action slug (matched in {@see handle_actions()}).
	 * @return void
	 */
	public static function render_form_action_fields( $action ) {
		wp_nonce_field( self::NONCE );
		printf( '<input type="hidden" name="%s" value="%s" />', esc_attr( self::ACTION ), esc_attr( $action ) );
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
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only count for a notice.
		$remaining = isset( $_GET['remaining'] ) ? (int) $_GET['remaining'] : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only count for a notice.
		$resolved = isset( $_GET['resolved'] ) ? (int) $_GET['resolved'] : 0;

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
			'relations_previewed'       => __( 'Preview complete. Nothing was written.', 'wakalang' ),
			'relations_imported'        => __( 'Translation relationships imported.', 'wakalang' ),
			'relations_failed'          => __( 'Import failed: the pasted text is not a WakaLang translation relationship export.', 'wakalang' ),
			'migrated'                  => sprintf(
				/* translators: %d: number of translation links imported. */
				_n( 'Imported %d translation link.', 'Imported %d translation links.', $count, 'wakalang' ),
				$count
			),
			'migrate_failed'            => __( 'Migration failed: the source plugin was not detected.', 'wakalang' ),
			'migration_restored'        => __( 'Settings and the language registry were restored from the pre-cutover backup.', 'wakalang' ),
			'migration_restore_failed'  => __( 'Restore failed: no pre-cutover backup was found.', 'wakalang' ),
			'default_language_assigned' => $remaining > 0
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
			'needs_update_resolved'     => sprintf(
				/* translators: 1: resolved count, 2: skipped count. */
				__( 'Marked %1$d translation(s) as current (%2$d skipped).', 'wakalang' ),
				$resolved,
				$skipped
			),
		);

		if ( ! isset( $messages[ $status ] ) ) {
			return;
		}

		$class = in_array( $status, array( 'import_failed', 'migrate_failed', 'migration_restore_failed', 'relations_failed' ), true ) || ( 'default_language_assigned' === $status && $failed > 0 ) ? 'notice-error' : 'notice-success';
		printf(
			'<div class="notice %s is-dismissible"><p>%s</p></div>',
			esc_attr( $class ),
			esc_html( $messages[ $status ] )
		);
	}
}
