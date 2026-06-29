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
use WakaLang\Api\ExtensionApi;
use WakaLang\Blocks\LanguageSwitcherBlock;
use WakaLang\Frontend\BlockLinkFilter;
use WakaLang\Frontend\HomeUrlFilter;
use WakaLang\Frontend\HreflangRenderer;
use WakaLang\Frontend\LanguageSwitcher;
use WakaLang\Frontend\LinkFilter;
use WakaLang\Frontend\LocaleSwitcher;
use WakaLang\Frontend\MenuFilter;
use WakaLang\Frontend\MenuLocationFilter;
use WakaLang\Frontend\NavigationRefFilter;
use WakaLang\Frontend\QueryLanguageFilter;
use WakaLang\Frontend\RedirectController;
use WakaLang\Frontend\SitemapLanguageFilter;
use WakaLang\Frontend\StringTranslationFilter;
use WakaLang\Infrastructure\Database;
use WakaLang\Infrastructure\MenuLocations;
use WakaLang\Infrastructure\NavigationRefDetector;
use WakaLang\Infrastructure\NavigationRefs;
use WakaLang\Infrastructure\Options;
use WakaLang\Infrastructure\RewriteRules;
use WakaLang\Infrastructure\SettingsTransfer;
use WakaLang\Infrastructure\StringTranslations;
use WakaLang\Integrations\MarkdownRendererIntegration;
use WakaLang\Language\BrowserLanguageDetector;
use WakaLang\Language\LanguageContext;
use WakaLang\Language\LanguageRepository;
use WakaLang\Rest\LanguagesController;
use WakaLang\Routing\FallbackResolver;
use WakaLang\Routing\LinkLocalizer;
use WakaLang\Routing\UrlBuilder;
use WakaLang\Routing\UrlPrefixParser;
use WakaLang\Routing\UrlResolver;
use WakaLang\Seo\SeoMetaRenderer;
use WakaLang\Seo\SeoMetaRepository;
use WakaLang\Translation\CategoryPickerFilter;
use WakaLang\Translation\CoverageReport;
use WakaLang\Translation\OrphanScanner;
use WakaLang\Translation\LanguageQueryClauses;
use WakaLang\Translation\PostDeletionHandler;
use WakaLang\Translation\PostsCacheInvalidator;
use WakaLang\Translation\PostTermSync;
use WakaLang\Translation\RestCategorySync;
use WakaLang\Translation\TermDeletionHandler;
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

		// hreflang alternate links in wp_head.
		( new HreflangRenderer( $this->repository, $resolver, $options ) )->register();

		// WakaLang-owned SEO title / meta description for translated posts.
		$seo_meta = new SeoMetaRepository();
		( new SeoMetaRenderer( $seo_meta ) )->register();

		// Scope front-end post listings (blog index / archives / search) to the
		// current language. Self-guards to front-end requests inside register().
		$query_clauses = new LanguageQueryClauses( $wpdb, Database::table( $wpdb ), $this->repository );
		add_action( 'init', array( new QueryLanguageFilter( $query_clauses, $parser, $this->repository, $options ), 'register' ) );

		// Split WP core's wp-sitemap.xml by language: each /en/ sitemap lists only
		// the posts/terms that belong in that language. Reuses the same clause
		// builder, enable flag and unassigned policy as the archive filter above,
		// and self-guards to front-end requests inside register().
		add_action( 'init', array( new SitemapLanguageFilter( $query_clauses, $parser, $this->repository, $options ), 'register' ) );

		// Keep internal links, classic + block nav-menu URLs and home_url() output
		// on the current language. The services self-guard to front-end requests
		// inside register().
		$localizer = new LinkLocalizer( $builder, $parser );
		add_action( 'init', array( new LinkFilter( $localizer, $this->context ), 'register' ) );
		add_action( 'init', array( new MenuFilter( $localizer, $this->context ), 'register' ) );
		add_action( 'init', array( new BlockLinkFilter( $localizer, $this->context ), 'register' ) );
		add_action( 'init', array( new HomeUrlFilter( $localizer, $this->context ), 'register' ) );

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
		$coverage = new CoverageReport( $wpdb, Database::table( $wpdb ), $this->repository );
		$orphans  = new OrphanScanner( $this->translations );
		$health   = new Diagnostics\HealthReport( $coverage, $orphans, $this->repository );

		// REST API (namespace wakalang/v1). Self-register on rest_api_init. Only the
		// theme-facing language registry stays a custom controller; the agent
		// surface's read/write REST parity is the core Abilities REST projection of
		// the abilities below (`meta.show_in_rest`), so no custom settings/coverage
		// controllers are needed (docs/AI_NATIVE.md §9 REST unification).
		( new LanguagesController( $this->repository ) )->register();

		// Shared services for the agent-operable surfaces (abilities + WP-CLI).
		$draft_service     = new Application\TranslationDraftService( $this->translations, $this->repository );
		$settings_transfer = new SettingsTransfer( $options );

		// Migration importers (Polylang / WPML → WakaLang). Local only, no external
		// communication; each source self-detects, so the abilities/CLI/Tools
		// surfaces only appear when that plugin's data is actually present.
		$migrator          = new Migration\Migrator( $this->repository, $this->translations );
		$migration_sources = array(
			new Migration\PolylangReader(),
			new Migration\WpmlReader( $wpdb ),
		);

		// AI-native surface: register WordPress Abilities (WP 6.9+; a no-op on older
		// core). Thin adapters over the same services as the REST/admin paths; the
		// optional, never-bundled wordpress/mcp-adapter bridges them to MCP. See
		// docs/AI_NATIVE.md.
		( new Abilities\AbilityRegistrar(
			array(
				array( new Abilities\LanguageAbilities( $this->repository ), 'register' ),
				array( new Abilities\SettingsAbilities( $options ), 'register' ),
				array( new Abilities\DiagnosticsAbilities( $health ), 'register' ),
				array( new Abilities\TranslationAbilities( $this->translations, $translation_resolver, $draft_service, $this->repository ), 'register' ),
				array( new Abilities\SeoMetaAbilities( $seo_meta ), 'register' ),
				array( new Abilities\ConfigTransferAbilities( $settings_transfer ), 'register' ),
				array( new Abilities\MigrationAbilities( $migrator, $migration_sources ), 'register' ),
			)
		) )->register();

		// WP-CLI: config/diagnostic + write commands (`wp wakalang …`). Self-guards to
		// a WP-CLI context; works on the WP 6.4 floor (no Abilities API needed).
		( new Cli\CliBootstrap( $this->repository, $options, $health, $this->translations, $translation_resolver, $draft_service, $seo_meta, $settings_transfer, $migrator, $migration_sources ) )->register();

		// Advertise core feature flags.
		add_filter( 'wakalang_available_features', array( $this, 'register_core_features' ) );

		if ( is_admin() ) {
			add_action( 'admin_init', array( Database::class, 'maybe_upgrade' ) );
			( new Admin\PluginLinks() )->init();
			( new Admin\LanguagesPage( $this->repository ) )->init();
			( new SettingsPage( $options, $this->repository, $menu_locations, $navigation_refs, new NavigationRefDetector() ) )->init();
			( new Admin\GuidePage( $options ) )->init();
			( new Admin\MenuAssignmentNotice( $this->repository, $menu_locations ) )->register();
			add_action( 'admin_init', array( new PrivacyPolicy(), 'register' ) );
			( new PostListLanguageFlags( $this->repository, $this->context, $this->translations, $query_clauses ) )->register();

			// Editor meta-box wiring lives here as the single source of truth: the
			// three feature meta boxes do not self-register. EditorMetaBox owns the
			// one visible `add_meta_boxes` box (rendering each as a section), while
			// their save / admin-post / asset handlers are registered individually
			// below — so there is no duplicate standalone box and no split
			// registration path to drift out of sync.
			$post_categories   = new PostCategoryMetaBox( $this->translations, $this->repository );
			$post_translations = new PostTranslationMetaBox( $this->translations, $this->repository, $draft_service );
			$post_seo          = new SeoMetaBox( $seo_meta );
			add_action( 'save_post', array( $post_categories, 'save' ) );
			add_action( 'admin_enqueue_scripts', array( $post_categories, 'enqueue_assets' ) );
			add_action( 'save_post', array( $post_translations, 'save' ) );
			add_action( 'admin_post_' . PostTranslationMetaBox::CREATE_ACTION, array( $post_translations, 'handle_create_translation' ) );
			add_action( 'admin_post_' . PostTranslationMetaBox::UNLINK_ACTION, array( $post_translations, 'handle_unlink_translation' ) );
			add_action( 'save_post', array( $post_seo, 'save' ) );
			( new Admin\EditorMetaBox( $post_translations, $post_categories, $post_seo ) )->register();
			( new TermTranslationFields( $this->translations, $this->repository ) )->register();
			( new ToolsPage(
				$orphans,
				$settings_transfer,
				$this->repository,
				new StringTranslations(),
				$coverage,
				$migrator,
				$migration_sources
			) )->init();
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
