<?php
/**
 * Registers the admin-screen services.
 *
 * @package WakaLang
 */

namespace WakaLang\Bootstrap;

defined( 'ABSPATH' ) || exit;

use WakaLang\Admin\AdminAssets;
use WakaLang\Admin\DashboardWidget;
use WakaLang\Admin\EditorMetaBox;
use WakaLang\Admin\GuidePage;
use WakaLang\Admin\LaunchSetPage;
use WakaLang\Admin\LanguagesPage;
use WakaLang\Admin\MenuAssignmentNotice;
use WakaLang\Admin\MigrationPrepModeNotice;
use WakaLang\Admin\NoticeDismissal;
use WakaLang\Admin\PluginLinks;
use WakaLang\Admin\PostCategoryMetaBox;
use WakaLang\Admin\PostListLanguageFlags;
use WakaLang\Admin\PostTranslationMetaBox;
use WakaLang\Admin\SeoConsistencyScanController;
use WakaLang\Admin\SeoMetaBox;
use WakaLang\Admin\SettingsPage;
use WakaLang\Admin\SetupWizardNotice;
use WakaLang\Admin\SetupWizardPage;
use WakaLang\Admin\TableInstallNotice;
use WakaLang\Admin\TermTranslationFields;
use WakaLang\Admin\ToolsPage;
use WakaLang\Admin\TranslationCandidateSearchController;
use WakaLang\Admin\TranslationHubPage;
use WakaLang\Application\BulkTranslationDraftService;
use WakaLang\Application\SourceLanguageBackfillService;
use WakaLang\Blocks\TranslationSidebarEditorAssets;
use WakaLang\Diagnostics\SiteHealth;
use WakaLang\Infrastructure\Database;
use WakaLang\Admin\SyncedPatternDuplicatePanel;
use WakaLang\Infrastructure\BlockRefDetector;
use WakaLang\Infrastructure\NavigationRefDetector;
use WakaLang\Onboarding\PluginConflictDetector;
use WakaLang\Onboarding\SiteInspector;
use WakaLang\Onboarding\WizardApplier;
use WakaLang\Onboarding\WizardPlanner;
use WakaLang\Onboarding\WizardState;
use WakaLang\Permissions\UserLanguageProfileField;
use WakaLang\Admin\PrivacyPolicy;

/**
 * Wires every admin-only surface.
 *
 * Runs only when `is_admin()` is true — exactly the guard the original
 * monolithic `Plugin::boot()` block applied, now as its own registrar
 * (Issue #721). The diagnostics/migration services it shares with the CLI and
 * the abilities are pulled from the container, so admin, CLI and ability
 * surfaces keep seeing identical instances.
 */
class AdminRegistrar {

	/**
	 * Shared service container.
	 *
	 * @var Container
	 */
	private $container;

	/**
	 * Whether WakaLang runs in migration preparation mode (W7).
	 *
	 * @var bool
	 */
	private $migration_prep_mode;

	/**
	 * Constructor.
	 *
	 * @param Container $container           Shared service container.
	 * @param bool      $migration_prep_mode Whether migration preparation mode is active.
	 */
	public function __construct( Container $container, $migration_prep_mode = false ) {
		$this->container           = $container;
		$this->migration_prep_mode = (bool) $migration_prep_mode;
	}

	/**
	 * Register every admin-only service.
	 *
	 * @return void
	 */
	public function register() {
		$c = $this->container;
		global $wpdb;

		add_action( 'admin_init', array( Database::class, 'maybe_upgrade' ) );
		// Surfaces a missing wakalang_translations table (issue #446) on every
		// admin screen; probes live, so it self-clears once maybe_upgrade()
		// above (or a manual fix) restores the table.
		( new TableInstallNotice( $wpdb, $c->options() ) )->register();

		// WPML is active, so public URLs are left to it (W7): say so on every
		// admin screen and point at the migration steps.
		if ( $this->migration_prep_mode ) {
			( new MigrationPrepModeNotice() )->register();
		}
		( new AdminAssets() )->init();
		( new PluginLinks() )->init();
		( new LanguagesPage( $c->repository() ) )->init();
		( new SettingsPage( $c->options(), $c->repository(), $c->menu_locations(), $c->navigation_refs(), new NavigationRefDetector(), $c->block_refs(), new BlockRefDetector() ) )->init();
		( new SyncedPatternDuplicatePanel( $c->repository(), $c->synced_pattern_duplicate() ) )->register();
		( new GuidePage( $c->options() ) )->init();

		// Per-user persistent dismissal for is-dismissible admin notices (issue
		// #444) — shared by every notice below so a user's dismissal lives in one
		// user meta value.
		$notice_dismissal = new NoticeDismissal();
		$notice_dismissal->register();
		( new MenuAssignmentNotice( $c->repository(), $c->menu_locations(), $notice_dismissal ) )->register();

		// Assigned-language field on the core user-profile screen (Issue #304):
		// the only UI for setting a restricted user's allow-list.
		( new UserLanguageProfileField( $c->translation_permissions(), $c->repository() ) )->register();

		// Shared by the Safe Start wizard's content-count scan below and the
		// editor meta-box wiring further down.
		$translatable_post_types = $c->translatable_post_types();
		( new TranslationSidebarEditorAssets( $translatable_post_types, $c->repository() ) )->register();

		// Translation Hub (issue #284): a content x language operations matrix
		// bundling Coverage-style status with the create-translation/edit
		// actions the post-editor meta box already exposes.
		$translation_hub_matrix = new \WakaLang\Translation\TranslationHubMatrix(
			new \WakaLang\Translation\TranslationHubQuery( $wpdb, Database::table( $wpdb ), $c->repository(), $translatable_post_types ),
			$c->translations(),
			$c->repository(),
			$c->structure_check_store()
		);
		( new TranslationHubPage( $translation_hub_matrix, $translatable_post_types, $c->translation_permissions(), new BulkTranslationDraftService( $c->draft_service() ) ) )->init();

		( new LaunchSetPage(
			new \WakaLang\LaunchSet\LaunchSetStore(),
			new \WakaLang\LaunchSet\LaunchReadinessEvaluator(
				$c->translations(),
				$c->repository(),
				$c->structure_check_store()
			),
			$c->repository()
		) )->init();

		// Safe Start setup wizard (issue #283): read-only site inspection, a
		// write-plan preview with warnings, and the confirmed write step, plus
		// a dismissible activation notice pointing at it. Reuses the migration
		// readers to warn about another active multilingual plugin.
		$wizard_state   = new WizardState();
		$site_inspector = new SiteInspector(
			$c->repository(),
			$c->options(),
			$c->static_front_page(),
			new NavigationRefDetector(),
			new PluginConflictDetector( $c->migration_sources() ),
			$translatable_post_types
		);
		( new SetupWizardPage(
			$site_inspector,
			new WizardPlanner(),
			new WizardApplier( $c->repository(), $c->options(), $wizard_state ),
			$wizard_state
		) )->init();
		( new SetupWizardNotice( $wizard_state, $notice_dismissal ) )->register();
		add_action( 'admin_init', array( new PrivacyPolicy(), 'register' ) );
		( new PostListLanguageFlags( $c->repository(), $c->context(), $c->translations(), $c->query_clauses(), $translatable_post_types, $c->assignment() ) )->register();

		// Editor meta-box wiring lives here as the single source of truth: the
		// three feature meta boxes do not self-register. EditorMetaBox owns the
		// one visible `add_meta_boxes` box (rendering each as a section), while
		// their save / admin-post / asset handlers are registered individually
		// below — so there is no duplicate standalone box and no split
		// registration path to drift out of sync.
		$post_categories   = new PostCategoryMetaBox( $c->translations(), $c->repository() );
		$post_translations = new PostTranslationMetaBox( $c->translations(), $c->repository(), $c->draft_service(), $translatable_post_types );
		$post_seo          = new SeoMetaBox( $c->seo_meta_repository(), $c->repository() );
		add_action( 'save_post', array( $post_categories, 'handle_save' ) );
		add_action( 'admin_enqueue_scripts', array( $post_categories, 'enqueue_assets' ) );
		add_action( 'save_post', array( $post_translations, 'save' ) );
		add_action( 'admin_post_' . PostTranslationMetaBox::CREATE_ACTION, array( $post_translations, 'handle_create_translation' ) );
		add_action( 'admin_post_' . PostTranslationMetaBox::UNLINK_ACTION, array( $post_translations, 'handle_unlink_translation' ) );
		add_action( 'save_post', array( $post_seo, 'save' ) );
		add_action( 'admin_enqueue_scripts', array( $post_translations, 'enqueue_assets' ) );
		( new TranslationCandidateSearchController( $c->candidate_finder() ) )->register();
		( new EditorMetaBox( $post_translations, $post_categories, $post_seo ) )->register();
		( new TermTranslationFields( $c->translations(), $c->repository(), $c->query_clauses() ) )->register();
		( new ToolsPage(
			$c->orphans(),
			$c->settings_transfer(),
			$c->repository(),
			$c->string_translations(),
			$c->coverage(),
			$c->assignment(),
			$c->needs_update_resolver(),
			$c->cutover_guard(),
			$c->migration_sources(),
			$c->doctor(),
			$c->relationship_transfer(),
			new SourceLanguageBackfillService( $c->translations(), $c->repository() ),
			new \WakaLang\Admin\Tools\MenuSyncPanel( $c->menu_sync(), $c->navigation_sync(), $c->repository() ),
			new \WakaLang\Admin\Tools\EdgeNegotiationPanel( $c->repository(), $c->builder(), $c->options() )
		) )->init();

		// Surface the Multilingual Doctor findings on WordPress Site Health
		// (issue #286). The filters only fire on the health screen.
		( new SiteHealth( $c->doctor() ) )->register();

		// Dashboard widget summarizing untranslated / needs-update coverage
		// (issue #636), reusing the same CoverageReport instance as the Tools
		// screen's coverage panel and the health/doctor diagnostics above.
		( new DashboardWidget( $c->coverage(), $c->translation_permissions() ) )->init();

		// Refresh the SEO consistency observation from the admin (issue #436):
		// on the two screens that display it, and only for a stale language.
		( new SeoConsistencyScanController( $c->seo_observer() ) )->register();
	}
}
