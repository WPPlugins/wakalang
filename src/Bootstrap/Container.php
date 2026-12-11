<?php
/**
 * Shared, memoised service container for the boot registrars.
 *
 * @package WakaLang
 */

namespace WakaLang\Bootstrap;

defined( 'ABSPATH' ) || exit;

use WakaLang\Admin\PrivacyPolicy;
use WakaLang\Admin\PostCategoryMetaBox;
use WakaLang\Admin\PostListLanguageFlags;
use WakaLang\Admin\PostTranslationMetaBox;
use WakaLang\Admin\SeoMetaBox;
use WakaLang\Admin\SettingsPage;
use WakaLang\Admin\TermTranslationFields;
use WakaLang\Admin\ToolsPage;
use WakaLang\Application\DefaultLanguageAssignmentService;
use WakaLang\Application\NeedsUpdateResolutionService;
use WakaLang\Application\TranslationDraftService;
use WakaLang\Diagnostics\DoctorFactory;
use WakaLang\Diagnostics\HealthReport;
use WakaLang\Diagnostics\MultilingualDoctor;
use WakaLang\Migration\CutoverGuard;
use WakaLang\Migration\Migrator;
use WakaLang\Migration\BogoReader;
use WakaLang\Migration\PolylangReader;
use WakaLang\Migration\RelationshipTransfer;
use WakaLang\Migration\WpmlReader;
use WakaLang\Permissions\TranslationPermissionService;
use WakaLang\Seo\SeoConsistencyObserver;
use WakaLang\Seo\SeoConsistencyStore;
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
use WakaLang\Frontend\LanguageSuggestionBanner;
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
use WakaLang\Infrastructure\BlockRefDetector;
use WakaLang\Infrastructure\BlockRefs;
use WakaLang\Infrastructure\NavigationRefDetector;
use WakaLang\Infrastructure\NavigationRefs;
use WakaLang\Infrastructure\Options;
use WakaLang\Infrastructure\RewriteRules;
use WakaLang\Infrastructure\SettingsTransfer;
use WakaLang\Infrastructure\OptionTranslations;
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
use WakaLang\Seo\CanonicalUrlResolver;
use WakaLang\Seo\SeoMetaRenderer;
use WakaLang\Seo\SeoMetaRepository;
use WakaLang\Translation\CategoryPickerFilter;
use WakaLang\Translation\CoverageReport;
use WakaLang\Translation\TranslationCandidateFinder;
use WakaLang\Translation\OrphanScanner;
use WakaLang\Translation\LanguageQueryClauses;
use WakaLang\Translation\PostDeletionHandler;
use WakaLang\Translation\PostsCacheInvalidator;
use WakaLang\Translation\TermLanguageCounts;
use WakaLang\Translation\PostTermSync;
use WakaLang\Translation\RequestGraphPrimer;
use WakaLang\Translation\RestCategorySync;
use WakaLang\Translation\StaticFrontPageCoverage;
use WakaLang\Translation\StructureCheckStore;
use WakaLang\Translation\StructureCheckTracker;
use WakaLang\Translation\TermDeletionHandler;
use WakaLang\Translation\TranslationFreshnessTracker;
use WakaLang\Translation\TranslationRepository;
use WakaLang\Translation\TranslationResolver;
use WakaLang\Translation\PostLanguageScope;
use WakaLang\Translation\TranslationUrlFilter;
use WakaLang\Plugin;
use WakaLang\Translation\NotFoundLanguageResolver;

/**
 * Builds and memoises the services the boot registrars wire into WordPress.
 *
 * Splitting {@see \WakaLang\Plugin::boot()} into per-request-type registrars
 * (Issue #721) needs one shared seam so a service consumed by two registrars
 * (e.g. `PostTermSync`'s shared recursion guard, or the diagnostics cluster
 * shared by the admin Tools screen, the WP-CLI doctor and the abilities) is a
 * single instance no matter which registrar pulls it first. Getters are
 * memoised: the first call constructs, later calls return the same instance.
 *
 * The public template functions ({@see \WakaLang\Api\functions.php}) resolve
 * through this container via {@see \WakaLang\Plugin::container()}, so add-ons
 * never depend on per-instance Plugin properties.
 */
class Container {

	/**
	 * The booted plugin (feature flags + lazy content-schema registry).
	 *
	 * @var Plugin
	 */
	private $plugin;

	/**
	 * Memoised service instances, keyed by factory key.
	 *
	 * @var array<string,object>
	 */
	private $services = array();

	/**
	 * The service keys already constructed.
	 *
	 * @return string[]
	 */
	public function constructed_keys() {
		return array_keys( $this->services );
	}

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin The booted plugin instance.
	 */
	public function __construct( $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * The booted plugin (feature flags, lazy schema registry).
	 *
	 * @return Plugin
	 */
	public function plugin() {
		return $this->plugin;
	}

	/**
	 * Memoising factory.
	 *
	 * @template T
	 *
	 * @param string       $key    Service key.
	 * @param callable():T $factory Zero-argument constructor for the service.
	 * @return T
	 */
	private function once( $key, $factory ) {
		if ( ! isset( $this->services[ $key ] ) ) {
			$this->services[ $key ] = $factory();
		}

		return $this->services[ $key ];
	}

	// --- Core (every request) ------------------------------------------------

	/**
	 * Options gateway.
	 *
	 * @return Options
	 */
	public function options() {
		return $this->once(
			'options',
			function () {
				return new Options();
			}
		);
	}

	/**
	 * Language registry.
	 *
	 * @return LanguageRepository
	 */
	public function repository() {
		return $this->once(
			'repository',
			function () {
				return new LanguageRepository( $this->options() );
			}
		);
	}

	/**
	 * URL prefix parser.
	 *
	 * @return UrlPrefixParser
	 */
	public function parser() {
		return $this->once(
			'parser',
			function () {
				return new UrlPrefixParser( $this->repository(), $this->options() );
			}
		);
	}

	/**
	 * Current-language context.
	 *
	 * @return \WakaLang\Language\LanguageContext
	 */
	public function context() {
		return $this->once(
			'context',
			function () {
				return new \WakaLang\Language\LanguageContext( $this->repository(), $this->parser() );
			}
		);
	}

	/**
	 * Accept-Language detector.
	 *
	 * @return \WakaLang\Language\BrowserLanguageDetector
	 */
	public function browser_detector() {
		return $this->once(
			'browser_detector',
			function () {
				return new \WakaLang\Language\BrowserLanguageDetector( $this->repository() );
			}
		);
	}

	/**
	 * Translation links repository (wpdb-backed).
	 *
	 * @return TranslationRepository
	 */
	public function translations() {
		return $this->once(
			'translations',
			function () {
				global $wpdb;

				return new TranslationRepository( $wpdb, Database::table( $wpdb ) );
			}
		);
	}

	/**
	 * Minimal translation permission model.
	 *
	 * @return TranslationPermissionService
	 */
	public function translation_permissions() {
		return $this->once(
			'translation_permissions',
			function () {
				return new \WakaLang\Permissions\TranslationPermissionService( $this->translations(), $this->repository() );
			}
		);
	}

	/**
	 * Category mirroring core (shared with the REST sync adapter).
	 *
	 * @return PostTermSync
	 */
	public function post_term_sync() {
		return $this->once(
			'post_term_sync',
			function () {
				return new PostTermSync( $this->translations(), $this->repository() );
			}
		);
	}

	/**
	 * Category picker filter (shares the mirroring pipeline).
	 *
	 * @return CategoryPickerFilter
	 */
	public function category_picker() {
		return $this->once(
			'category_picker',
			function () {
				return new CategoryPickerFilter( $this->translations(), $this->repository() );
			}
		);
	}

	/**
	 * Translation freshness tracker.
	 *
	 * @return TranslationFreshnessTracker
	 */
	public function freshness_tracker() {
		return $this->once(
			'freshness_tracker',
			function () {
				return new TranslationFreshnessTracker( $this->translations(), $this->repository() );
			}
		);
	}

	/**
	 * Stored structure-check results (Issue #715).
	 *
	 * @return StructureCheckStore
	 */
	public function structure_check_store() {
		return $this->once(
			'structure_check_store',
			function () {
				return new StructureCheckStore();
			}
		);
	}

	/**
	 * Structure-check tracker. Comparator and store stay lazy inside the tracker
	 * so a front-end boot only autoloads this class (Issue #715 / #721).
	 *
	 * @return StructureCheckTracker
	 */
	public function structure_check_tracker() {
		return $this->once(
			'structure_check_tracker',
			function () {
				return new StructureCheckTracker( $this->translations(), $this->repository() );
			}
		);
	}

	/**
	 * Request-context URL builder.
	 *
	 * @return UrlBuilder
	 */
	public function builder() {
		return $this->once(
			'builder',
			function () {
				return new UrlBuilder( $this->repository(), $this->options() );
			}
		);
	}

	/**
	 * Request-context URL resolver.
	 *
	 * @return UrlResolver
	 */
	public function resolver() {
		return $this->once(
			'resolver',
			function () {
				return new UrlResolver( $this->builder() );
			}
		);
	}

	/**
	 * Object-id based translation resolver.
	 *
	 * @return TranslationResolver
	 */
	public function translation_resolver() {
		return $this->once(
			'translation_resolver',
			function () {
				return new TranslationResolver( $this->translations(), $this->builder() );
			}
		);
	}

	/**
	 * Canonical URL resolver (the `wakalang_canonical_url` filter seam, Issue #711).
	 *
	 * @return CanonicalUrlResolver
	 */
	public function canonical_url_resolver() {
		return $this->once(
			'canonical_url_resolver',
			function () {
				return new CanonicalUrlResolver( $this->translation_resolver(), $this->builder(), $this->context(), $this->resolver() );
			}
		);
	}

	/**
	 * Missing-translation fallback policy for the switcher.
	 *
	 * @return FallbackResolver
	 */
	public function fallback_resolver() {
		return $this->once(
			'fallback_resolver',
			function () {
				return new FallbackResolver( $this->repository(), $this->options(), $this->resolver(), $this->builder() );
			}
		);
	}

	/**
	 * Root-language negotiation + switch cookie controller.
	 *
	 * @return RedirectController
	 */
	public function redirect_controller() {
		return $this->once(
			'redirect_controller',
			function () {
				return new RedirectController( $this->repository(), $this->options(), $this->browser_detector(), $this->builder(), $this->parser() );
			}
		);
	}

	/**
	 * Front-end language switcher (shortcode + template function).
	 *
	 * @return LanguageSwitcher
	 */
	public function switcher() {
		return $this->once(
			'switcher',
			function () {
				return new LanguageSwitcher(
					$this->repository(),
					$this->context(),
					$this->resolver(),
					$this->fallback_resolver(),
					$this->redirect_controller(),
					$this->options()
				);
			}
		);
	}

	/**
	 * Migrated option-string translations store (WPML admin texts).
	 *
	 * @return OptionTranslations
	 */
	public function option_translations() {
		return $this->once(
			'option_translations',
			function () {
				return new OptionTranslations();
			}
		);
	}

	/**
	 * Core-string translations store (shared by the filter and the banner).
	 *
	 * @return StringTranslations
	 */
	public function string_translations() {
		return $this->once(
			'string_translations',
			function () {
				return new StringTranslations();
			}
		);
	}

	/**
	 * Translatable post types resolver (memoised across consumers).
	 *
	 * @return TranslatablePostTypes
	 */
	public function translatable_post_types() {
		return $this->once(
			'translatable_post_types',
			function () {
				return new TranslatablePostTypes( $this->options() );
			}
		);
	}

	/**
	 * Language-filter SQL clause builder (shared front + admin + sitemap).
	 *
	 * @return LanguageQueryClauses
	 */
	public function query_clauses() {
		return $this->once(
			'query_clauses',
			function () {
				global $wpdb;

				return new LanguageQueryClauses( $wpdb, Database::table( $wpdb ), $this->repository() );
			}
		);
	}

	/**
	 * Per-language term counts for front-end term lists (Issue #1116).
	 *
	 * @return TermLanguageCounts
	 */
	public function term_language_counts() {
		return $this->once(
			'term_language_counts',
			function () {
				global $wpdb;

				return new TermLanguageCounts( $wpdb, $this->query_clauses() );
			}
		);
	}

	/**
	 * Query Loop language-scope resolver.
	 *
	 * @return QueryLoopLanguageScopeResolver
	 */
	public function query_loop_scope_resolver() {
		return $this->once(
			'query_loop_scope_resolver',
			function () {
				return new QueryLoopLanguageScopeResolver( $this->repository() );
			}
		);
	}

	/**
	 * Classic nav-menu localizer.
	 *
	 * @return LinkLocalizer
	 */
	public function link_localizer() {
		return $this->once(
			'link_localizer',
			function () {
				return new LinkLocalizer( $this->builder(), $this->parser() );
			}
		);
	}

	/**
	 * Classic menu-location assignment store (admin + front + doctor).
	 *
	 * @return MenuLocations
	 */
	public function menu_locations() {
		return $this->once(
			'menu_locations',
			function () {
				return new MenuLocations();
			}
		);
	}

	/**
	 * Classic nav-menu sync service (Tools "Menu sync", Issue #716).
	 *
	 * @return \WakaLang\Application\MenuSyncService
	 */
	public function menu_sync() {
		return $this->once(
			'menu_sync',
			function () {
				return new \WakaLang\Application\MenuSyncService(
					$this->translations(),
					$this->repository(),
					$this->menu_locations(),
					$this->builder(),
					$this->parser()
				);
			}
		);
	}

	/**
	 * Block-navigation sync service (Tools "Menu sync", Issue #716).
	 *
	 * @return \WakaLang\Application\NavigationSyncService
	 */
	public function navigation_sync() {
		return $this->once(
			'navigation_sync',
			function () {
				return new \WakaLang\Application\NavigationSyncService(
					$this->translations(),
					$this->repository(),
					$this->navigation_refs(),
					$this->builder(),
					$this->parser()
				);
			}
		);
	}

	/**
	 * Block-navigation assignment store (admin + front + doctor).
	 *
	 * @return NavigationRefs
	 */
	public function navigation_refs() {
		return $this->once(
			'navigation_refs',
			function () {
				return new NavigationRefs();
			}
		);
	}

	/**
	 * Synced-pattern / template-part assignment store.
	 *
	 * @return BlockRefs
	 */
	public function block_refs() {
		return $this->once(
			'block_refs',
			function () {
				return new BlockRefs();
			}
		);
	}

	/**
	 * Synced-pattern duplicate service (wp_block editor).
	 *
	 * @return \WakaLang\Application\SyncedPatternDuplicateService
	 */
	public function synced_pattern_duplicate() {
		return $this->once(
			'synced_pattern_duplicate',
			function () {
				return new \WakaLang\Application\SyncedPatternDuplicateService();
			}
		);
	}

	/**
	 * Per-post SEO meta repository (editor meta box + renderer + abilities).
	 *
	 * @return SeoMetaRepository
	 */
	public function seo_meta_repository() {
		return $this->once(
			'seo_meta_repository',
			function () {
				return new SeoMetaRepository();
			}
		);
	}

	/**
	 * Which language a single post is served in (Issue #878).
	 *
	 * @return PostLanguageScope
	 */
	public function post_language_scope() {
		return $this->once(
			'post_language_scope',
			function () {
				return new PostLanguageScope( $this->translations() );
			}
		);
	}

	/**
	 * 404 cross-language resolver.
	 *
	 * @return NotFoundLanguageResolver
	 */
	public function not_found_resolver() {
		return $this->once(
			'not_found_resolver',
			function () {
				return new NotFoundLanguageResolver( $this->translations(), $this->repository(), $this->translatable_post_types(), $this->builder() );
			}
		);
	}

	/**
	 * The declarative content-schema registry (delegates to the plugin's lazy
	 * registry so every consumer shares one memoised instance).
	 *
	 * @return \WakaLang\Schema\ContentSchemaRegistry
	 */
	public function content_schema() {
		return $this->plugin->content_schema();
	}

	/**
	 * Translation draft service (shared admin + CLI + abilities).
	 *
	 * @return TranslationDraftService
	 */
	public function draft_service() {
		return $this->once(
			'draft_service',
			function () {
				return new \WakaLang\Application\TranslationDraftService( $this->translations(), $this->repository(), $this->post_term_sync(), $this->content_schema() );
			}
		);
	}

	/**
	 * Translation candidate finder.
	 *
	 * @return TranslationCandidateFinder
	 */
	public function candidate_finder() {
		return $this->once(
			'candidate_finder',
			function () {
				return new TranslationCandidateFinder( $this->translations(), $this->repository(), $this->translatable_post_types() );
			}
		);
	}

	/**
	 * Settings import/export transfer.
	 *
	 * @return SettingsTransfer
	 */
	public function settings_transfer() {
		return $this->once(
			'settings_transfer',
			function () {
				return new SettingsTransfer( $this->options() );
			}
		);
	}

	/**
	 * Default-language assignment service.
	 *
	 * @return DefaultLanguageAssignmentService
	 */
	public function assignment() {
		return $this->once(
			'assignment',
			function () {
				return new DefaultLanguageAssignmentService( $this->translations(), $this->repository() );
			}
		);
	}

	/**
	 * Bulk "Mark as current" resolution service.
	 *
	 * @return NeedsUpdateResolutionService
	 */
	public function needs_update_resolver() {
		return $this->once(
			'needs_update_resolver',
			function () {
				return new \WakaLang\Application\NeedsUpdateResolutionService( $this->translations() );
			}
		);
	}

	/**
	 * Migration importer (Polylang / WPML / Bogo → WakaLang).
	 *
	 * @return Migrator
	 */
	public function migrator() {
		return $this->once(
			'migrator',
			function () {
				return new \WakaLang\Migration\Migrator( $this->repository(), $this->translations(), $this->options() );
			}
		);
	}

	/**
	 * Migration sources (each self-detects).
	 *
	 * @return array<int,\WakaLang\Migration\MigrationSource>
	 */
	public function migration_sources() {
		return $this->once(
			'migration_sources',
			function () {
				global $wpdb;

				return array(
					new \WakaLang\Migration\PolylangReader(),
					new \WakaLang\Migration\WpmlReader( $wpdb ),
					new BogoReader(),
				);
			}
		);
	}

	/**
	 * Migration cutover guard (plan + URL diff + backup/restore).
	 *
	 * @return CutoverGuard
	 */
	public function cutover_guard() {
		return $this->once(
			'cutover_guard',
			function () {
				return new \WakaLang\Migration\CutoverGuard( $this->migrator(), $this->repository(), $this->options(), null, $this->wpml_api_scanner() );
			}
		);
	}

	/**
	 * Site-code WPML API usage scanner (W16: cutover preview + doctor).
	 *
	 * @return \WakaLang\Migration\WpmlApiUsageScanner
	 */
	public function wpml_api_scanner() {
		return $this->once(
			'wpml_api_scanner',
			function () {
				global $wpdb;

				return new \WakaLang\Migration\WpmlApiUsageScanner( $wpdb );
			}
		);
	}

	/**
	 * Site-to-site translation relationship transfer.
	 *
	 * @return RelationshipTransfer
	 */
	public function relationship_transfer() {
		return $this->once(
			'relationship_transfer',
			function () {
				return new \WakaLang\Migration\RelationshipTransfer(
					$this->translations(),
					new \WakaLang\Translation\RelationshipIdentityResolver(),
					$this->migrator(),
					$this->repository()
				);
			}
		);
	}

	// --- Diagnostics / health (admin + CLI + abilities) ----------------------

	/**
	 * Coverage report (Tools screen + dashboard + health).
	 *
	 * @return CoverageReport
	 */
	public function coverage() {
		return $this->once(
			'coverage',
			function () {
				global $wpdb;

				return new CoverageReport( $wpdb, Database::table( $wpdb ), $this->repository() );
			}
		);
	}

	/**
	 * Orphaned-link scanner.
	 *
	 * @return OrphanScanner
	 */
	public function orphans() {
		return $this->once(
			'orphans',
			function () {
				return new OrphanScanner( $this->translations() );
			}
		);
	}

	/**
	 * Static front/posts-page coverage.
	 *
	 * @return StaticFrontPageCoverage
	 */
	public function static_front_page() {
		return $this->once(
			'static_front_page',
			function () {
				return new StaticFrontPageCoverage( $this->translation_resolver(), $this->repository() );
			}
		);
	}

	/**
	 * Health-fact generator (shared by abilities, CLI doctor, Tools screen).
	 *
	 * @return HealthReport
	 */
	public function health() {
		return $this->once(
			'health',
			function () {
				return new \WakaLang\Diagnostics\HealthReport( $this->coverage(), $this->orphans(), $this->repository(), $this->static_front_page() );
			}
		);
	}

	/**
	 * SEO output consistency observation store (observer + doctor check).
	 *
	 * @return SeoConsistencyStore
	 */
	public function seo_store() {
		return $this->once(
			'seo_store',
			function () {
				return new \WakaLang\Seo\SeoConsistencyStore();
			}
		);
	}

	/**
	 * SEO output consistency observer (records via the admin scan controller).
	 *
	 * @return SeoConsistencyObserver
	 */
	public function seo_observer() {
		return $this->once(
			'seo_observer',
			function () {
				return new \WakaLang\Seo\SeoConsistencyObserver( $this->repository(), $this->builder(), $this->seo_store() );
			}
		);
	}

	/**
	 * Multilingual Doctor rule engine (admin + CLI + Site Health + abilities).
	 *
	 * @return MultilingualDoctor
	 */
	public function doctor() {
		return $this->once(
			'doctor',
			function () {
				global $wpdb;

				return \WakaLang\Diagnostics\DoctorFactory::create( $wpdb, $this->repository(), $this->options(), $this->orphans(), $this->static_front_page(), $this->menu_locations(), $this->navigation_refs(), $this->seo_store(), $this->wpml_api_scanner() );
			}
		);
	}
}
