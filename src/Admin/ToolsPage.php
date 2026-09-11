<?php
/**
 * "Tools" admin screen — maintenance utilities.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

use WakaLang\Application\DefaultLanguageAssignmentService;
use WakaLang\Application\NeedsUpdateResolutionService;
use WakaLang\Application\SourceLanguageBackfillService;
use WakaLang\Admin\Tools\DefaultLanguageAssignmentPanel;
use WakaLang\Admin\Tools\MenuSyncPanel;
use WakaLang\Admin\Tools\MigrationPanel;
use WakaLang\Admin\Tools\RelationshipTransferPanel;
use WakaLang\Admin\Tools\RewriteRulesPanel;
use WakaLang\Admin\Tools\SettingsTransferPanel;
use WakaLang\Admin\Tools\StringTranslationsPanel;
use WakaLang\Admin\Tools\ToolsNoticeRenderer;
use WakaLang\Admin\Tools\TranslationRecordsPanel;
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
	 * Needs-update bulk resolution service (#439 coverage drill-down).
	 *
	 * @var NeedsUpdateResolutionService
	 */
	private $needs_update_resolver;

	/**
	 * Migration cutover guard (Polylang / WPML), or null when unavailable.
	 *
	 * Kept as its own property (in addition to being handed to
	 * {@see $migration_panel}) because tests/Unit/PluginTest.php reflects on it
	 * directly to assert boot() wiring.
	 *
	 * @var CutoverGuard|null
	 */
	private $cutover_guard;

	/**
	 * Translation relationship export/import service, or null to hide the section.
	 *
	 * @var RelationshipTransfer|null
	 */
	private $relations;

	/**
	 * "Rewrite rules" section.
	 *
	 * @var RewriteRulesPanel
	 */
	private $rewrite_panel;

	/**
	 * "Translation records" section.
	 *
	 * @var TranslationRecordsPanel
	 */
	private $records_panel;

	/**
	 * "Import and export settings" section.
	 *
	 * @var SettingsTransferPanel
	 */
	private $transfer_panel;

	/**
	 * "Existing content language assignment" section.
	 *
	 * @var DefaultLanguageAssignmentPanel
	 */
	private $assignment_panel;

	/**
	 * "String translations" section.
	 *
	 * @var StringTranslationsPanel
	 */
	private $string_translations_panel;

	/**
	 * "Migrate from another plugin" section.
	 *
	 * @var MigrationPanel
	 */
	private $migration_panel;

	/**
	 * "Import and export translation relationships" section, or null to hide it.
	 *
	 * @var RelationshipTransferPanel|null
	 */
	private $relations_panel;

	/**
	 * Source-language backfill service (issue #725), or null to hide that
	 * sub-section of "Translation records".
	 *
	 * @var SourceLanguageBackfillService|null
	 */
	private $source_backfill;

	/**
	 * "Menu sync" section (issue #716), or null to hide it.
	 *
	 * @var MenuSyncPanel|null
	 */
	private $menu_sync_panel;

	/**
	 * Post-action status notice.
	 *
	 * @var ToolsNoticeRenderer
	 */
	private $notice;

	/**
	 * Tools submenu hook suffix, captured so asset enqueues can be scoped to
	 * this page (see {@see SettingsPage::$hook_suffix} for the same pattern).
	 *
	 * @var string
	 */
	private $hook_suffix;

	/**
	 * Constructor.
	 *
	 * @param OrphanScanner                      $scanner    Orphaned-record scanner.
	 * @param SettingsTransfer                   $transfer   Settings export/import service.
	 * @param LanguageRepository                 $repository Language registry.
	 * @param StringTranslations                 $strings    Site title / tagline translation store.
	 * @param CoverageReport                     $coverage   Untranslated-content coverage report.
	 * @param DefaultLanguageAssignmentService   $assignment    Existing-content default-language assignment service.
	 * @param NeedsUpdateResolutionService       $needs_update_resolver Needs-update bulk resolution service.
	 * @param CutoverGuard|null                  $cutover_guard Migration cutover guard, or null to hide the section.
	 * @param array<int,MigrationSource>         $sources       Candidate migration sources.
	 * @param MultilingualDoctor|null            $doctor        Multilingual doctor, or null to hide the Doctor section.
	 * @param RelationshipTransfer|null          $relations     Translation relationship transfer, or null to hide that section.
	 * @param SourceLanguageBackfillService|null $source_backfill Source-language backfill service, or null to hide that sub-section.
	 * @param MenuSyncPanel|null                 $menu_sync_panel "Menu sync" section panel, or null to hide it.
	 */
	public function __construct( OrphanScanner $scanner, SettingsTransfer $transfer, LanguageRepository $repository, StringTranslations $strings, CoverageReport $coverage, DefaultLanguageAssignmentService $assignment, NeedsUpdateResolutionService $needs_update_resolver, ?CutoverGuard $cutover_guard = null, array $sources = array(), ?MultilingualDoctor $doctor = null, ?RelationshipTransfer $relations = null, ?SourceLanguageBackfillService $source_backfill = null, ?MenuSyncPanel $menu_sync_panel = null ) {
		$this->scanner               = $scanner;
		$this->coverage_panel        = new ToolsCoveragePanel( $coverage );
		$this->doctor_panel          = null !== $doctor ? new ToolsDoctorPanel( $doctor ) : null;
		$this->needs_update_resolver = $needs_update_resolver;
		$this->cutover_guard         = $cutover_guard;
		$this->relations             = $relations;
		$this->source_backfill       = $source_backfill;
		$this->menu_sync_panel       = $menu_sync_panel;

		$this->rewrite_panel             = new RewriteRulesPanel();
		$this->records_panel             = new TranslationRecordsPanel( $scanner, $source_backfill );
		$this->transfer_panel            = new SettingsTransferPanel( $transfer );
		$this->assignment_panel          = new DefaultLanguageAssignmentPanel( $assignment );
		$this->string_translations_panel = new StringTranslationsPanel( $strings, $repository );
		$this->migration_panel           = new MigrationPanel( $cutover_guard, $sources );
		$this->relations_panel           = null !== $relations ? new RelationshipTransferPanel( $relations ) : null;
		$this->notice                    = new ToolsNoticeRenderer();
	}

	/**
	 * Hook into the admin.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_init', array( $this, 'handle_actions' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * Add the Tools submenu under the WakaLang menu.
	 *
	 * @return void
	 */
	public function register_menu() {
		$this->hook_suffix = add_submenu_page(
			LanguagesPage::MENU_SLUG,
			__( 'WakaLang Tools', 'wakalang' ),
			__( 'Tools', 'wakalang' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render' )
		);

		( new HelpTabs() )->register( $this->hook_suffix );
	}

	/**
	 * Enqueue the "String translations" section's logo/site-icon media picker,
	 * scoped to this page's own hook suffix and the "strings" tab (issue #709):
	 * `wp_enqueue_media()` loads the sizable media-modal scripts, so the other
	 * Tools tabs are not made to pay for it.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue_assets( $hook_suffix ) {
		if ( empty( $this->hook_suffix ) || (string) $hook_suffix !== (string) $this->hook_suffix ) {
			return;
		}

		if ( 'strings' !== $this->active_tab() ) {
			return;
		}

		$this->string_translations_panel->enqueue_assets();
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
		$tab    = $this->posted_tab();

		if ( 'flush_rewrite' === $action ) {
			flush_rewrite_rules();
			$this->redirect( 'flushed' );
		} elseif ( 'purge_orphans' === $action ) {
			$this->redirect( 'purged', $this->scanner->purge_orphans() );
		} elseif ( null !== $this->source_backfill && 'backfill_source_language' === $action ) {
			$this->handle_backfill_source_language();
		} elseif ( 'import_settings' === $action ) {
			$this->transfer_panel->handle( $tab );
		} elseif ( null !== $this->relations && 'export_relations' === $action ) {
			$this->handle_relations_export( $this->relations );
		} elseif ( null !== $this->relations && ( 'preview_relations' === $action || 'import_relations' === $action ) ) {
			$this->handle_relations_import( $this->relations, 'import_relations' === $action );
		} elseif ( null !== $this->relations && 'continue_relations_import' === $action ) {
			$this->handle_relations_continue( $this->relations );
		} elseif ( 'save_string_translations' === $action ) {
			$this->string_translations_panel->handle( $tab );
		} elseif ( 'assign_default_language' === $action ) {
			$this->assignment_panel->handle( $tab );
		} elseif ( 'resolve_needs_update' === $action ) {
			$this->handle_resolve_needs_update();
		} elseif ( 'restore_migration_backup' === $action ) {
			$this->migration_panel->handle_restore_backup( $tab );
		} elseif ( 0 === strpos( $action, 'migrate_' ) ) {
			$this->migration_panel->handle_migrate( substr( $action, strlen( 'migrate_' ) ), $tab );
		} elseif ( null !== $this->menu_sync_panel && 'menu_sync_preview' === $action ) {
			$this->menu_sync_panel->handle_menu( $tab, false );
		} elseif ( null !== $this->menu_sync_panel && 'menu_sync_apply' === $action ) {
			$this->menu_sync_panel->handle_menu( $tab, true );
		} elseif ( null !== $this->menu_sync_panel && 'nav_sync_preview' === $action ) {
			$this->menu_sync_panel->handle_navigation( $tab, false );
		} elseif ( null !== $this->menu_sync_panel && 'nav_sync_apply' === $action ) {
			$this->menu_sync_panel->handle_navigation( $tab, true );
		}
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

		self::redirect_with_args( $args, $this->posted_tab() );
	}

	/**
	 * Run the source-language backfill (issue #725) on a bulk selection-free,
	 * whole-table pass, and redirect with the outcome.
	 *
	 * @return void
	 */
	private function handle_backfill_source_language() {
		$result = $this->source_backfill->backfill();

		self::redirect_with_args(
			array(
				'wakalang_tools' => 'source_language_backfilled',
				'updated'        => (int) $result['updated'],
				'undeterminable' => (int) $result['undeterminable'],
				'remaining'      => (int) $result['remaining'],
			),
			$this->posted_tab()
		);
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
		$json = get_transient( RelationshipTransferPanel::relations_pending_json_key() );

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
				set_transient( RelationshipTransferPanel::relations_pending_json_key(), $json, 5 * MINUTE_IN_SECONDS );
			} else {
				delete_transient( RelationshipTransferPanel::relations_pending_json_key() );
			}
		}

		set_transient( RelationshipTransferPanel::relations_report_key(), $report, 5 * MINUTE_IN_SECONDS );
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

		self::redirect_with_args( $args, $this->posted_tab() );
	}

	/**
	 * Redirect back to the Tools screen with arbitrary query args (and exit).
	 *
	 * The shared redirect primitive every section panel's POST handler uses, so
	 * the target URL (and the `tab` it carries) is built in exactly one place.
	 *
	 * @param array<string,mixed> $args Query args for the status notice (e.g. `wakalang_tools`, `count`).
	 * @param string              $tab  Allowlisted `tab` value ({@see posted_tab()}), or '' to omit it.
	 * @return void
	 */
	public static function redirect_with_args( array $args, $tab ) {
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
	 * ({@see posted_tab()}). Every callback is invoked with the active tab id as
	 * its sole argument ({@see render()}); a callback that does not declare a
	 * parameter (e.g. {@see ToolsCoveragePanel::render()}) simply ignores it.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function sections() {
		$sections = array(
			'rewrite'          => array(
				'label'    => __( 'Rewrite rules', 'wakalang' ),
				'icon'     => 'update',
				'callback' => array( $this->rewrite_panel, 'render' ),
			),
			'records'          => array(
				'label'    => __( 'Translation records', 'wakalang' ),
				'icon'     => 'admin-links',
				'callback' => array( $this->records_panel, 'render' ),
			),
			'assign'           => array(
				'label'    => __( 'Existing content language assignment', 'wakalang' ),
				'icon'     => 'tag',
				'callback' => array( $this->assignment_panel, 'render' ),
			),
			self::COVERAGE_TAB => array(
				'label'    => __( 'Translation coverage', 'wakalang' ),
				'icon'     => 'chart-bar',
				'callback' => array( $this->coverage_panel, 'render' ),
			),
			'strings'          => array(
				'label'    => __( 'String translations', 'wakalang' ),
				'icon'     => 'translation',
				'callback' => array( $this->string_translations_panel, 'render' ),
			),
		);

		if ( null !== $this->menu_sync_panel ) {
			$sections['menus'] = array(
				'label'    => __( 'Menu sync', 'wakalang' ),
				'icon'     => 'menu-alt',
				'callback' => array( $this->menu_sync_panel, 'render' ),
			);
		}

		if ( null !== $this->doctor_panel ) {
			$sections['doctor'] = array(
				'label'    => __( 'Multilingual Doctor', 'wakalang' ),
				'icon'     => 'heart',
				'callback' => array( $this->doctor_panel, 'render' ),
			);
		}

		if ( null !== $this->cutover_guard && $this->migration_panel->has_sources() ) {
			$sections['migrate'] = array(
				'label'    => __( 'Migrate from another plugin', 'wakalang' ),
				'icon'     => 'migrate',
				'callback' => array( $this->migration_panel, 'render' ),
			);
		}

		$sections['transfer'] = array(
			'label'    => __( 'Import and export settings', 'wakalang' ),
			'icon'     => 'database',
			'callback' => array( $this->transfer_panel, 'render' ),
		);

		if ( null !== $this->relations_panel ) {
			$sections['relations'] = array(
				'label'    => __( 'Import and export translation relationships', 'wakalang' ),
				'icon'     => 'share',
				'callback' => array( $this->relations_panel, 'render' ),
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
	 * Emit the hidden `tab` field so a section panel's POST form keeps a PRG
	 * redirect on the same sidebar section.
	 *
	 * @param string $active_tab Active sidebar section id (empty renders nothing).
	 * @return void
	 */
	public static function render_tab_field( $active_tab ) {
		if ( '' === $active_tab ) {
			return;
		}

		printf( '<input type="hidden" name="tab" value="%s" />', esc_attr( $active_tab ) );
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

		$sections = $this->sections();
		$active   = $this->active_tab();
		$base     = menu_page_url( self::PAGE_SLUG, false );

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

			<?php $this->notice->render(); ?>

			<hr class="wp-header-end" />

			<?php
			AdminShell::render_layout(
				$nav_items,
				$active,
				__( 'WakaLang tools sections', 'wakalang' ),
				function () use ( $sections, $active ) {
					call_user_func( $sections[ $active ]['callback'], $active );
				}
			);
			?>
		</div>
		<?php
	}

	/**
	 * Render a single nonce-protected action form with a submit button.
	 *
	 * Public and static so every section panel ({@see \WakaLang\Admin\Tools})
	 * shares one implementation instead of re-deriving the form shell.
	 *
	 * @param string $action     Action slug.
	 * @param string $label      Button label.
	 * @param string $type       Button type (primary/secondary/delete).
	 * @param string $confirm    Confirmation message for a destructive action, or ''
	 *                           to submit without asking (issue #444). Read by
	 *                           assets/admin/admin-actions.js.
	 * @param string $active_tab Active sidebar section id, for the hidden `tab` field.
	 * @return void
	 */
	public static function render_action_form( $action, $label, $type, $confirm = '', $active_tab = '' ) {
		?>
		<form method="post">
			<?php self::render_form_action_fields( $action ); ?>
			<?php self::render_tab_field( $active_tab ); ?>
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
}
