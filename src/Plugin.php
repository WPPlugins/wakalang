<?php
/**
 * Plugin bootstrap orchestrator.
 *
 * @package WakaLang
 */

namespace WakaLang;

defined( 'ABSPATH' ) || exit;

use WakaLang\Admin\PrivacyPolicy;
use WakaLang\Admin\PostCategoryMetaBox;
use WakaLang\Admin\PostListLanguageFlags;
use WakaLang\Admin\PostTranslationMetaBox;
use WakaLang\Admin\SeoMetaBox;
use WakaLang\Admin\SettingsPage;
use WakaLang\Admin\TermTranslationFields;
use WakaLang\Admin\ToolsPage;
use WakaLang\Admin\TranslationCandidateSearchController;
use WakaLang\Admin\TranslationHubPage;
use WakaLang\Application\DefaultLanguageAssignmentService;
use WakaLang\Api\ExtensionApi;
use WakaLang\Blocks\LanguageSwitcherBlock;
use WakaLang\Blocks\QueryLoopLanguageScopeEditorAssets;
use WakaLang\Blocks\TranslationSidebarEditorAssets;
use WakaLang\Frontend\AdminBarLanguageMenu;
use WakaLang\Frontend\BlockLinkFilter;
use WakaLang\Frontend\HomeUrlFilter;
use WakaLang\Frontend\HreflangRenderer;
use WakaLang\Frontend\LanguageAttributesFilter;
use WakaLang\Frontend\LanguageSwitcher;
use WakaLang\Frontend\LinkFilter;
use WakaLang\Frontend\LocaleSwitcher;
use WakaLang\Frontend\MenuFilter;
use WakaLang\Frontend\MenuLocationFilter;
use WakaLang\Frontend\NavigationRefFilter;
use WakaLang\Frontend\NotFoundLanguageFallbackNotice;
use WakaLang\Frontend\QueryLanguageFilter;
use WakaLang\Frontend\QueryLoopLanguageScopeFilter;
use WakaLang\Frontend\RedirectController;
use WakaLang\Frontend\SitemapLanguageFilter;
use WakaLang\Frontend\StaticPageFilter;
use WakaLang\Frontend\StringTranslationFilter;
use WakaLang\Infrastructure\Database;
use WakaLang\Infrastructure\MenuLocations;
use WakaLang\Infrastructure\NavigationRefDetector;
use WakaLang\Infrastructure\NavigationRefs;
use WakaLang\Infrastructure\Options;
use WakaLang\Infrastructure\RewriteRules;
use WakaLang\Infrastructure\SettingsTransfer;
use WakaLang\Infrastructure\StringTranslations;
use WakaLang\Infrastructure\TranslatablePostTypes;
use WakaLang\Integrations\MarkdownRendererIntegration;
use WakaLang\Language\BrowserLanguageDetector;
use WakaLang\Language\LanguageContext;
use WakaLang\Language\LanguageRepository;
use WakaLang\Language\QueryLoopLanguageScopeResolver;
use WakaLang\Rest\LanguagesController;
use WakaLang\Rest\PostTranslationsField;
use WakaLang\Rest\QueryLoopLanguageScopeRestFilter;
use WakaLang\Routing\FallbackResolver;
use WakaLang\Routing\LinkLocalizer;
use WakaLang\Routing\UrlBuilder;
use WakaLang\Routing\UrlPrefixParser;
use WakaLang\Routing\UrlResolver;
use WakaLang\Seo\SeoMetaRenderer;
use WakaLang\Seo\SeoMetaRepository;
use WakaLang\Translation\CategoryPickerFilter;
use WakaLang\Translation\CoverageReport;
use WakaLang\Translation\TranslationCandidateFinder;
use WakaLang\Translation\OrphanScanner;
use WakaLang\Translation\LanguageQueryClauses;
use WakaLang\Translation\PostDeletionHandler;
use WakaLang\Translation\PostsCacheInvalidator;
use WakaLang\Translation\PostTermSync;
use WakaLang\Translation\RequestGraphPrimer;
use WakaLang\Translation\RestCategorySync;
use WakaLang\Translation\StaticFrontPageCoverage;
use WakaLang\Translation\TermDeletionHandler;
use WakaLang\Translation\TranslationFreshnessTracker;
use WakaLang\Translation\TranslationHubMatrix;
use WakaLang\Translation\TranslationHubQuery;
use WakaLang\Translation\NotFoundLanguageResolver;
use WakaLang\Translation\TranslationRepository;
use WakaLang\Translation\TranslationResolver;
use WakaLang\Translation\TranslationUrlFilter;

/**
 * Wires WakaLang services into WordPress.
 */
class Plugin {

	/**
	 * The booted instance (for the public API functions).
	 *
	 * @var self|null
	 */
	private static $instance = null;

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $repository;

	/**
	 * Current-language context.
	 *
	 * @var LanguageContext
	 */
	private $context;

	/**
	 * Accept-Language detector (root-access language negotiation).
	 *
	 * @var BrowserLanguageDetector
	 */
	private $browser_detector;

	/**
	 * Front-end language switcher.
	 *
	 * @var LanguageSwitcher
	 */
	private $switcher;

	/**
	 * Translation links repository.
	 *
	 * @var TranslationRepository
	 */
	private $translations;

	/**
	 * Declarative content-schema registry (lazily built).
	 *
	 * @var \WakaLang\Schema\ContentSchemaRegistry
	 */
	private $content_schema;

	/**
	 * The booted instance, or null before boot().
	 *
	 * @return self|null
	 */
	public static function instance() {
		return self::$instance;
	}

	/**
	 * Boot the plugin: instantiate services and register hooks.
	 *
	 * @return void
	 */
	public function boot() {
		self::$instance = $this;

		// Settings are memoised per gateway instance (Issue #432); this keeps the
		// memo honest when the option is written by WordPress itself — the admin
		// Settings API save — rather than through Options::update_settings().
		Options::register_cache_invalidation();

		$options                = new Options();
		$this->repository       = new LanguageRepository( $options );
		$parser                 = new UrlPrefixParser( $this->repository, $options );
		$this->context          = new LanguageContext( $this->repository, $parser );
		$this->browser_detector = new BrowserLanguageDetector( $this->repository );

		// Translation links persistence (used by the meta box and the deletion cascade).
		global $wpdb;
		$this->translations = new TranslationRepository( $wpdb, Database::table( $wpdb ) );
		add_action( 'init', array( new PostDeletionHandler( $this->translations ), 'register' ) );
		add_action( 'init', array( new TermDeletionHandler( $this->translations ), 'register' ) );

		// Minimal translation permission model (Issue #304): narrows core post
		// capabilities to a per-user assigned-language allow-list. Registered
		// unconditionally (not admin-only) so it also covers REST/CLI requests.
		$translation_permissions = new Permissions\TranslationPermissionService( $this->translations, $this->repository );
		$translation_permissions->register();

		// Category mirroring across translations, split by concern. The REST adapter
		// and the picker filter both delegate back to the same PostTermSync instance
		// so its recursion guard is shared (do not re-instantiate the core).
		$post_term_sync  = new PostTermSync( $this->translations, $this->repository );
		$category_picker = new CategoryPickerFilter( $this->translations, $this->repository );
		$post_term_sync->register();
		$category_picker->register();
		( new RestCategorySync( $post_term_sync, $category_picker ) )->register();

		// Invalidate the WP posts query cache when a translation group changes, so
		// a persistent object cache never serves a stale language-filtered listing.
		( new PostsCacheInvalidator() )->register();
		$freshness_tracker = new TranslationFreshnessTracker( $this->translations, $this->repository );
		$freshness_tracker->register();

		// Add-on entry point.
		( new ExtensionApi() )->init();

		// Language routing — registered early because the URL prefix is the
		// source of truth for the current language.
		$rewrite = new RewriteRules( $this->repository, $options );
		add_action( 'init', array( $rewrite, 'register' ), 5 );

		// Align WordPress core's locale with the current language. Registered
		// directly (not deferred to `init`) so the `determine_locale` filter is in
		// place before any theme/plugin `.mo` file loads. Reads the URL prefix
		// directly, so it works this early — before LanguageContext::boot().
		( new LocaleSwitcher( $this->repository, $parser, $options ) )->register();

		// Guarantee <html lang>/dir directly from the language registry (Issue
		// #707) — a defensive layer independent of whether the locale switch
		// above succeeded (locale may be blank, the switch may be disabled, or
		// the visitor's language pack may not be installed). Reads the URL
		// prefix directly (like LocaleSwitcher above), falling back to the
		// default language for an unprefixed page.
		( new LanguageAttributesFilter( $this->repository, $parser ) )->register();

		// Serve per-language site title / tagline on the front end. Registered
		// directly (not on `init`) so the option filters are in place before any
		// early `get_bloginfo()` call; resolution is by URL prefix, independent of
		// the locale switch above.
		( new StringTranslationFilter( $this->repository, $parser, new StringTranslations() ) )->register();

		// Finalise the current-language context once the request is parsed.
		add_action( 'wp', array( $this->context, 'boot' ) );

		// Shared request-context URL resolver (used by the switcher and hreflang).
		$builder  = new UrlBuilder( $this->repository, $options );
		$resolver = new UrlResolver( $builder );

		// Resolve switcher/hreflang/internal-link URLs to the real translation
		// target (object-id based) rather than a naive prefix swap. Internal links
		// with no translation defer to the configured fallback policy.
		$translation_resolver = new TranslationResolver( $this->translations, $builder );
		( new RequestGraphPrimer( $translation_resolver ) )->register();
		( new TranslationUrlFilter( $translation_resolver, $options, $this->repository, $builder ) )->register();

		// Missing-translation fallback policy for the switcher (hide / language
		// home / default language). hreflang stays strict and is unaffected.
		$fallback = new FallbackResolver( $this->repository, $options, $resolver, $builder );

		// Root-language negotiation and explicit switch cookie persistence.
		$redirects = new RedirectController( $this->repository, $options, $this->browser_detector, $builder, $parser );
		add_action( 'init', array( $redirects, 'register' ) );

		// Front-end language switcher (shortcode + template function).
		$this->switcher = new LanguageSwitcher( $this->repository, $this->context, $resolver, $fallback, $redirects, $options );
		add_action( 'init', array( $this->switcher, 'register' ) );
		add_action( 'init', array( new LanguageSwitcherBlock( $this->switcher ), 'register' ) );

		// Admin bar language indicator + switcher (Issue #635). Registered
		// unconditionally (not inside the is_admin() block below) because
		// admin_bar_menu fires on front-end requests too.
		$admin_bar_menu = new AdminBarLanguageMenu( $this->repository, $this->context, $resolver, $this->switcher, $this->translations, $options );
		add_action( 'init', array( $admin_bar_menu, 'register' ) );

		// hreflang alternate links in wp_head.
		( new HreflangRenderer( $this->repository, $resolver, $options ) )->register();

		// 404 cross-language fallback notice (Issue #348): offer a link to
		// another language's translation of the same content, when one exists.
		// Off by default and never redirects. Self-guards to front-end requests
		// inside register().
		$not_found_resolver = new NotFoundLanguageResolver( $this->translations, $this->repository, new TranslatablePostTypes( $options ), $builder );
		add_action( 'init', array( new NotFoundLanguageFallbackNotice( $not_found_resolver, $options, $this->context ), 'register' ) );

		// WakaLang-owned SEO title / meta description for translated posts.
		$seo_meta = new SeoMetaRepository();
		( new SeoMetaRenderer( $seo_meta ) )->register();

		// Scope front-end post listings (blog index / archives / search) to the
		// current language. Self-guards to front-end requests inside register().
		$query_clauses = new LanguageQueryClauses( $wpdb, Database::table( $wpdb ), $this->repository );
		add_action( 'init', array( new QueryLanguageFilter( $query_clauses, $parser, $this->repository, $options ), 'register' ) );

		// Let a single Query Loop block override the language scope above
		// (current / all / a specific language) without touching the main query
		// (Issue #291). The front-end half self-guards to front-end requests
		// inside register(); the REST half keeps the block editor's own preview
		// in agreement (query_loop_block_query_vars does not reach it).
		$query_loop_scope_resolver = new QueryLoopLanguageScopeResolver( $this->repository );
		add_action( 'init', array( new QueryLoopLanguageScopeFilter( $query_clauses, $query_loop_scope_resolver, $this->context, $options ), 'register' ) );
		( new QueryLoopLanguageScopeRestFilter( $query_clauses, $query_loop_scope_resolver, $this->translations, $this->repository, $options ) )->register();
		( new QueryLoopLanguageScopeEditorAssets() )->register();

		// Split WP core's wp-sitemap.xml by language: each /en/ sitemap lists only
		// the posts/terms that belong in that language. Reuses the same clause
		// builder, enable flag and unassigned policy as the archive filter above,
		// and self-guards to front-end requests inside register(). The
		// wp_sitemaps_enabled override registers immediately (not on `init`) so
		// it is in place before WordPress core's own init-hooked
		// wp_sitemaps_get_server() runs its one-time enabled check (Issue #679;
		// see register_early()'s own docblock).
		$sitemap_language_filter = new SitemapLanguageFilter( $query_clauses, $parser, $this->repository, $options );
		$sitemap_language_filter->register_early();
		add_action( 'init', array( $sitemap_language_filter, 'register' ) );

		// Keep internal links, classic + block nav-menu URLs and home_url() output
		// on the current language. The services self-guard to front-end requests
		// inside register().
		$localizer = new LinkLocalizer( $builder, $parser );
		add_action( 'init', array( new LinkFilter( $localizer, $this->context ), 'register' ) );
		add_action( 'init', array( new MenuFilter( $localizer, $this->context ), 'register' ) );
		add_action( 'init', array( new BlockLinkFilter( $localizer, $this->context ), 'register' ) );
		add_action( 'init', array( new HomeUrlFilter( $localizer, $this->context ), 'register' ) );

		// Resolve a static front page (show_on_front=page) / posts page to the
		// current language's translation, so the language home actually renders
		// translated content instead of always the default language's page
		// (Issue #222). Self-guards to front-end requests inside register().
		add_action( 'init', array( new StaticPageFilter( $this->repository, $parser, $translation_resolver, $builder ), 'register' ) );

		// Show the language's own nav menu at each theme location on non-default
		// requests (Issue #185). Runs at priority 20 (after MenuFilter's URL
		// localization at 10) and self-guards to front-end requests in register().
		$menu_locations = new MenuLocations();
		add_action( 'init', array( new MenuLocationFilter( $this->context, $this->repository, $menu_locations, $options ), 'register' ) );

		// Prune assignments to a menu when it is deleted so the option never points
		// at a term that no longer exists (admin and front alike).
		add_action( 'wp_delete_nav_menu', array( $menu_locations, 'forget_menu' ) );

		// Block-theme counterpart: swap the core/navigation block's wp_navigation ref
		// to the language's own navigation on non-default requests via render_block_data.
		// Self-guards to front-end requests in register().
		$navigation_refs = new NavigationRefs();
		add_action( 'init', array( new NavigationRefFilter( $this->context, $this->repository, $navigation_refs, $options ), 'register' ) );

		// Prune refs to a navigation when its wp_navigation post is permanently deleted.
		add_action( 'before_delete_post', array( $navigation_refs, 'forget_for_deleted_post' ), 10, 2 );

		// Markdown Renderer for GitHub cooperation. Registered on init:0 (not the
		// default priority used above) so its filters are in place before GFMR
		// evaluates its own multilingual layer on init:5 / wp.
		add_action(
			'init',
			array(
				new MarkdownRendererIntegration( $this->repository, $options, $builder, $resolver, $this->context ),
				'register',
			),
			0
		);

		// Diagnostics services, shared by the AI-native surface, the WP-CLI doctor
		// command and the Tools screen.
		$coverage          = new CoverageReport( $wpdb, Database::table( $wpdb ), $this->repository );
		$orphans           = new OrphanScanner( $this->translations );
		$static_front_page = new StaticFrontPageCoverage( $translation_resolver, $this->repository );
		$health            = new Diagnostics\HealthReport( $coverage, $orphans, $this->repository, $static_front_page );

		// SEO output consistency diagnostic (issue #289): records, per language,
		// whether the real canonical / OG / Twitter / Schema output of that
		// language's front-end page matches the language, into a store the Doctor's
		// SEO check reads. Nothing here runs on a front-end request — since issue
		// #436 the head is fetched same-origin by the administrator's own browser
		// while they look at a screen that shows the diagnostic, and recorded by
		// Admin\SeoConsistencyScanController (registered in the admin block below).
		$seo_store    = new Seo\SeoConsistencyStore();
		$seo_observer = new Seo\SeoConsistencyObserver( $this->repository, $builder, $seo_store );

		// Multilingual Doctor (issue #286): the rule engine over the same read-only
		// sources, shared by the ability, the WP-CLI doctor, the Tools screen and
		// WordPress Site Health so every surface reports identical findings.
		$doctor = Diagnostics\DoctorFactory::create( $wpdb, $this->repository, $options, $orphans, $static_front_page, $menu_locations, $navigation_refs, $seo_store );

		// REST API (namespace wakalang/v1). Self-register on rest_api_init. Only the
		// theme-facing language registry stays a custom controller; the agent
		// surface's read/write REST parity is the core Abilities REST projection of
		// the abilities below (`meta.show_in_rest`), so no custom settings/coverage
		// controllers are needed (docs/AI_NATIVE.md §9 REST unification).
		( new LanguagesController( $this->repository ) )->register();

		// Public Translation Graph field (issue #287): projects each post's language
		// and its publicly-viewable translation siblings (language / id / URL) onto
		// the core post REST responses, so a headless / external front end reads the
		// language switcher from first-party data. Read-only, leak-free (drafts /
		// private never surface) and cacheable; URLs come from the guard-protected
		// `wakalang_translate_post_url` filter (TranslationResolver + URL-prefix
		// SSOT), never a fabricated fallback.
		( new PostTranslationsField(
			$this->translations,
			$this->repository,
			new TranslatablePostTypes( $options )
		) )->register();

		// Shared services for the agent-operable surfaces (abilities + WP-CLI).
		// The content-schema registry (issue #288) resolves, via the
		// `wakalang_content_schema` filter and any discovered wpml-config.xml, which
		// post meta / block attributes are copied vs translated when a draft is
		// scaffolded. It builds lazily (a ContentSchemaProvider) so the filter is read
		// only when a draft is first created — well after every add-on has loaded —
		// never eagerly here at boot.
		$draft_service     = new Application\TranslationDraftService( $this->translations, $this->repository, $post_term_sync, $this->content_schema() );
		$candidate_finder  = new TranslationCandidateFinder( $this->translations, $this->repository, new TranslatablePostTypes( $options ) );
		$settings_transfer = new SettingsTransfer( $options );
		$assignment        = new DefaultLanguageAssignmentService( $this->translations, $this->repository );

		// Bulk "Mark as current" from the Tools coverage drill-down (issue #439):
		// resolves several stale translations in one operation instead of one
		// editor visit per post.
		$needs_update_resolver = new Application\NeedsUpdateResolutionService( $this->translations );

		// Migration importers (Polylang / WPML → WakaLang). Local only, no external
		// communication; each source self-detects, so the abilities/CLI/Tools
		// surfaces only appear when that plugin's data is actually present.
		$migrator          = new Migration\Migrator( $this->repository, $this->translations );
		$migration_sources = array(
			new Migration\PolylangReader(),
			new Migration\WpmlReader( $wpdb ),
		);

		// Migration Cutover Guard (issue #285): extends the plan above with a
		// URL diff, source-data integrity findings, a redirect CSV, and a
		// settings/language backup + restore around the actual write. Wired
		// unconditionally (like Migrator) — CutoverGuard::preflight() itself
		// reports `available: false` for a source that is not detected.
		$cutover_guard = new Migration\CutoverGuard( $migrator, $this->repository, $options );

		// Site-to-site translation relationship transfer (issue #347): the custom
		// translations table never travels in a WXR export, so the Tools screen
		// exports the relationships keyed by post type + slug and rebuilds them on
		// the receiving site through the same Migrator walk. Local only.
		$relationship_transfer = new Migration\RelationshipTransfer(
			$this->translations,
			new Translation\RelationshipIdentityResolver(),
			$migrator,
			$this->repository
		);

		// AI-native surface: register WordPress Abilities (WP 6.9+; a no-op on older
		// core). Thin adapters over the same services as the REST/admin paths; the
		// optional, never-bundled wordpress/mcp-adapter bridges them to MCP. See
		// docs/AI_NATIVE.md.
		( new Abilities\AbilityRegistrar(
			array(
				array( new Abilities\LanguageAbilities( $this->repository ), 'register' ),
				array( new Abilities\SettingsAbilities( $options ), 'register' ),
				array( new Abilities\DiagnosticsAbilities( $health, $doctor ), 'register' ),
				array( new Abilities\TranslationAbilities( $this->translations, $translation_resolver, $draft_service, $this->repository, $candidate_finder ), 'register' ),
				array( new Abilities\SeoMetaAbilities( $seo_meta ), 'register' ),
				array( new Abilities\ConfigTransferAbilities( $settings_transfer ), 'register' ),
				array( new Abilities\DefaultLanguageAssignmentAbilities( $assignment ), 'register' ),
				array( new Abilities\MigrationAbilities( $migrator, $migration_sources ), 'register' ),
			)
		) )->register();

		// WP-CLI: config/diagnostic + write commands (`wp wakalang …`). Self-guards to
		// a WP-CLI context; works on the WP 6.4 floor (no Abilities API needed).
		( new Cli\CliBootstrap( $this->repository, $options, $health, $doctor, $this->translations, $translation_resolver, $draft_service, $seo_meta, $settings_transfer, $assignment, $migrator, $migration_sources, $cutover_guard ) )->register();

		// Advertise core feature flags.
		add_filter( 'wakalang_available_features', array( $this, 'register_core_features' ) );

		if ( is_admin() ) {
			add_action( 'admin_init', array( Database::class, 'maybe_upgrade' ) );
			// Surfaces a missing wakalang_translations table (issue #446) on every
			// admin screen; probes live, so it self-clears once maybe_upgrade()
			// above (or a manual fix) restores the table.
			( new Admin\TableInstallNotice( $wpdb, $options ) )->register();
			( new Admin\AdminAssets() )->init();
			( new Admin\PluginLinks() )->init();
			( new Admin\LanguagesPage( $this->repository ) )->init();
			( new SettingsPage( $options, $this->repository, $menu_locations, $navigation_refs, new NavigationRefDetector() ) )->init();
			( new Admin\GuidePage( $options ) )->init();

			// Per-user persistent dismissal for is-dismissible admin notices (issue
			// #444) — shared by every notice below so a user's dismissal lives in one
			// user meta value.
			$notice_dismissal = new Admin\NoticeDismissal();
			$notice_dismissal->register();
			( new Admin\MenuAssignmentNotice( $this->repository, $menu_locations, $notice_dismissal ) )->register();

			// Assigned-language field on the core user-profile screen (Issue #304):
			// the only UI for setting a restricted user's allow-list.
			( new Permissions\UserLanguageProfileField( $translation_permissions, $this->repository ) )->register();

			// Shared by the Safe Start wizard's content-count scan below and the
			// editor meta-box wiring further down.
			$translatable_post_types = new TranslatablePostTypes( $options );
			( new TranslationSidebarEditorAssets( $translatable_post_types, $this->repository ) )->register();

			// Translation Hub (issue #284): a content x language operations matrix
			// bundling Coverage-style status with the create-translation/edit
			// actions the post-editor meta box already exposes.
			$translation_hub_matrix = new TranslationHubMatrix(
				new TranslationHubQuery( $wpdb, Database::table( $wpdb ), $this->repository, $translatable_post_types ),
				$this->translations,
				$this->repository
			);
			( new TranslationHubPage( $translation_hub_matrix, $translatable_post_types, $translation_permissions, new Application\BulkTranslationDraftService( $draft_service ) ) )->init();

			// Safe Start setup wizard (issue #283): read-only site inspection, a
			// write-plan preview with warnings, and the confirmed write step, plus
			// a dismissible activation notice pointing at it. Reuses the migration
			// readers above to warn about another active multilingual plugin.
			$wizard_state   = new Onboarding\WizardState();
			$site_inspector = new Onboarding\SiteInspector(
				$this->repository,
				$options,
				$static_front_page,
				new NavigationRefDetector(),
				new Onboarding\PluginConflictDetector( $migration_sources ),
				$translatable_post_types
			);
			( new Admin\SetupWizardPage(
				$site_inspector,
				new Onboarding\WizardPlanner(),
				new Onboarding\WizardApplier( $this->repository, $options, $wizard_state ),
				$wizard_state
			) )->init();
			( new Admin\SetupWizardNotice( $wizard_state, $notice_dismissal ) )->register();
			add_action( 'admin_init', array( new PrivacyPolicy(), 'register' ) );
			( new PostListLanguageFlags( $this->repository, $this->context, $this->translations, $query_clauses, $translatable_post_types, $assignment ) )->register();

			// Editor meta-box wiring lives here as the single source of truth: the
			// three feature meta boxes do not self-register. EditorMetaBox owns the
			// one visible `add_meta_boxes` box (rendering each as a section), while
			// their save / admin-post / asset handlers are registered individually
			// below — so there is no duplicate standalone box and no split
			// registration path to drift out of sync.
			$post_categories   = new PostCategoryMetaBox( $this->translations, $this->repository );
			$post_translations = new PostTranslationMetaBox( $this->translations, $this->repository, $draft_service, $translatable_post_types );
			$post_seo          = new SeoMetaBox( $seo_meta );
			add_action( 'save_post', array( $post_categories, 'handle_save' ) );
			add_action( 'admin_enqueue_scripts', array( $post_categories, 'enqueue_assets' ) );
			add_action( 'save_post', array( $post_translations, 'save' ) );
			add_action( 'admin_post_' . PostTranslationMetaBox::CREATE_ACTION, array( $post_translations, 'handle_create_translation' ) );
			add_action( 'admin_post_' . PostTranslationMetaBox::UNLINK_ACTION, array( $post_translations, 'handle_unlink_translation' ) );
			add_action( 'save_post', array( $post_seo, 'save' ) );
			add_action( 'admin_enqueue_scripts', array( $post_translations, 'enqueue_assets' ) );
			( new TranslationCandidateSearchController(
				$candidate_finder
			) )->register();
			( new Admin\EditorMetaBox( $post_translations, $post_categories, $post_seo ) )->register();
			( new TermTranslationFields( $this->translations, $this->repository, $query_clauses ) )->register();
			( new ToolsPage(
				$orphans,
				$settings_transfer,
				$this->repository,
				new StringTranslations(),
				$coverage,
				$assignment,
				$needs_update_resolver,
				$cutover_guard,
				$migration_sources,
				$doctor,
				$relationship_transfer,
				new Application\SourceLanguageBackfillService( $this->translations, $this->repository )
			) )->init();

			// Surface the Multilingual Doctor findings on WordPress Site Health
			// (issue #286). Admin-only; the filters only fire on the health screen.
			( new Diagnostics\SiteHealth( $doctor ) )->register();

			// Dashboard widget summarizing untranslated / needs-update coverage
			// (issue #636), reusing the same CoverageReport instance as the Tools
			// screen's coverage panel and the health/doctor diagnostics above,
			// and the same TranslationPermissionService instance TranslationHubPage
			// uses to scope its rows to a restricted translator's allow-list.
			( new Admin\DashboardWidget( $coverage, $translation_permissions ) )->init();

			// Refresh the SEO consistency observation from the admin (issue #436):
			// on the two screens that display it, and only for a stale language.
			( new Admin\SeoConsistencyScanController( $seo_observer ) )->register();
		}
	}

	/**
	 * The language registry.
	 *
	 * @return LanguageRepository
	 */
	public function repository() {
		return $this->repository;
	}

	/**
	 * The current-language context.
	 *
	 * @return LanguageContext
	 */
	public function context() {
		return $this->context;
	}

	/**
	 * The Accept-Language detector (used for root-access language negotiation).
	 *
	 * @return BrowserLanguageDetector
	 */
	public function browser_detector() {
		return $this->browser_detector;
	}

	/**
	 * The front-end language switcher.
	 *
	 * @return LanguageSwitcher
	 */
	public function switcher() {
		return $this->switcher;
	}

	/**
	 * The translation links repository.
	 *
	 * @return TranslationRepository
	 */
	public function translations() {
		return $this->translations;
	}

	/**
	 * The declarative content-schema registry (a lazily-built provider).
	 *
	 * Instantiated on first access — never null — so callers always resolve the
	 * true schema (filter + wpml-config) rather than a stand-in default. The
	 * registry itself memoizes its build, so the filter is still read only once,
	 * on first consumption.
	 *
	 * @return \WakaLang\Schema\ContentSchemaRegistry
	 */
	public function content_schema() {
		if ( null === $this->content_schema ) {
			$this->content_schema = new Schema\ContentSchemaRegistry();
		}

		return $this->content_schema;
	}

	/**
	 * Register the feature flags WakaLang (free) provides.
	 *
	 * @param array<string,bool> $features Existing feature flags.
	 * @return array<string,bool>
	 */
	public function register_core_features( $features ) {
		$features                      = (array) $features;
		$features['url_routing']       = true;
		$features['language_context']  = true;
		$features['switcher']          = true;
		$features['hreflang']          = true;
		$features['link_localization'] = true;
		$features['locale_switch']     = true;
		$features['query_filter']      = true;
		$features['ai_translation']    = false;

		return $features;
	}
}
