<?php
/**
 * Registers the services every request needs.
 *
 * @package WakaLang
 */

namespace WakaLang\Bootstrap;

defined( 'ABSPATH' ) || exit;

use WakaLang\Api\ExtensionApi;
use WakaLang\Blocks\QueryLoopLanguageScopeEditorAssets;
use WakaLang\Frontend\AdminBarLanguageMenu;
use WakaLang\Frontend\LanguageAttributesFilter;
use WakaLang\Frontend\LocaleSwitcher;
use WakaLang\Frontend\OptionTranslationFilter;
use WakaLang\Frontend\StringTranslationFilter;
use WakaLang\Infrastructure\Database;
use WakaLang\Infrastructure\RewriteRules;
use WakaLang\Infrastructure\Options;
use WakaLang\Infrastructure\TranslatableTaxonomies;
use WakaLang\Migration\MigrationPrepMode;
use WakaLang\Integrations\MarkdownRendererIntegration;
use WakaLang\Integrations\WpmlCompatLayer;
use WakaLang\Rest\LanguagesController;
use WakaLang\Rest\PostLinkLanguageFilter;
use WakaLang\Rest\PostSeoMetaField;
use WakaLang\Rest\PostTranslationsField;
use WakaLang\Rest\TermTranslationsField;
use WakaLang\Rest\QueryLoopLanguageScopeRestFilter;
use WakaLang\Translation\PostDeletionHandler;
use WakaLang\Translation\PostTermSync;
use WakaLang\Translation\PostsCacheInvalidator;
use WakaLang\Translation\RequestGraphPrimer;
use WakaLang\Translation\RestCategorySync;
use WakaLang\Translation\TermDeletionHandler;
use WakaLang\Translation\TranslationFreshnessTracker;
use WakaLang\Translation\TranslationUrlFilter;

/**
 * The always-on wiring: language spine, persistence, REST and feature flags.
 *
 * Everything here must run on every request (front end, admin, REST, CLI and
 * cron) either because the hooks self-guard or because the surfaces span
 * request types — the translation permission model covers REST/CLI, the prune
 * hooks fire in admin while the stores are read on the front end, and the REST
 * controllers self-register on `rest_api_init`.
 */
class CoreRegistrar {

	/**
	 * Shared service container.
	 *
	 * @var Container
	 */
	private $container;

	/**
	 * The booted plugin (feature-flag filter owner).
	 *
	 * @var \WakaLang\Plugin
	 */
	private $plugin;

	/**
	 * Whether the services that change public URLs/responses are wired.
	 *
	 * False in migration preparation mode (W7, {@see MigrationPrepMode}).
	 *
	 * @var bool
	 */
	private $routing_enabled;

	/**
	 * Constructor.
	 *
	 * @param Container        $container       Shared service container.
	 * @param \WakaLang\Plugin $plugin          The booted plugin instance.
	 * @param bool             $routing_enabled Whether to wire the public URL/response services.
	 */
	public function __construct( Container $container, $plugin, $routing_enabled = true ) {
		$this->container       = $container;
		$this->plugin          = $plugin;
		$this->routing_enabled = (bool) $routing_enabled;
	}

	/**
	 * Register every always-needed service.
	 *
	 * In migration preparation mode (W7) every service that changes a public
	 * URL or response is skipped: WPML still owns the URL scheme, so WakaLang
	 * must not add rewrite rules, redirect `/`, switch the locale or
	 * `<html lang>`, override the site title, or add or rewrite fields in public
	 * REST responses. Each skipped block is marked with `$routing`. Data
	 * integrity hooks, WakaLang's own URL filters, the block types and the
	 * `wakalang/v1` controller stay on. Registration order is unchanged.
	 *
	 * @return void
	 */
	public function register() {
		$c       = $this->container;
		$routing = $this->routing_enabled;

		// Settings are memoised per gateway instance (Issue #432); this keeps the
		// memo honest when the option is written by WordPress itself — the admin
		// Settings API save — rather than through Options::update_settings().
		Options::register_cache_invalidation();

		// Translation links persistence (used by the meta box and the deletion cascade).
		add_action( 'init', array( new PostDeletionHandler( $c->translations() ), 'register' ) );
		add_action( 'init', array( new TermDeletionHandler( $c->translations() ), 'register' ) );

		// Minimal translation permission model (Issue #304): narrows core post
		// capabilities to a per-user assigned-language allow-list. Registered
		// unconditionally (not admin-only) so it also covers REST/CLI requests.
		$c->translation_permissions()->register();

		// Category mirroring across translations, split by concern. The REST adapter
		// and the picker filter both delegate back to the same PostTermSync instance
		// so its recursion guard is shared (do not re-instantiate the core).
		$c->post_term_sync()->register();
		$c->category_picker()->register();
		( new RestCategorySync( $c->post_term_sync(), $c->category_picker() ) )->register();

		// Invalidate the WP posts query cache when a translation group changes, so
		// a persistent object cache never serves a stale language-filtered listing.
		( new PostsCacheInvalidator() )->register();
		$c->freshness_tracker()->register();
		$c->structure_check_tracker()->register();

		// Add-on entry point.
		( new ExtensionApi() )->init();

		// Rebuild the rewrite rules once whenever migration preparation mode
		// changes (WPML switched on or off), so the URLs follow the mode (W7).
		MigrationPrepMode::register( ! $routing );

		// Keep the cached WPML footprint read by WpmlCompatLayer::should_run()
		// in step with WPML's options (Issue #1083).
		WpmlCompatLayer::register_footprint_cache();

		if ( $routing ) {
			// Language routing — registered early because the URL prefix is the
			// source of truth for the current language.
			$rewrite = new RewriteRules( $c->repository(), $c->options() );
			add_action( 'init', array( $rewrite, 'register' ), 5 );

			$this->register_locale_and_site_strings();

			// Answer WPML's API for site code written against it, once WPML is
			// deactivated (W16). Hooked now, not on init, so early code such as
			// Code Snippets already sees icl_object_id() and ICL_LANGUAGE_CODE.
			// Never while WPML is active (that request is in preparation mode).
			if ( WpmlCompatLayer::should_run( $c->options() ) ) {
				( new WpmlCompatLayer(
					$c->repository(),
					$c->context(),
					$c->translations(),
					static function () use ( $c ) {
						return $c->switcher();
					}
				) )->register();
			}
		}

		( new \WakaLang\Blocks\LanguageBinding( $c->repository(), $c->parser() ) )->register();

		// Finalise the current-language context once the request is parsed.
		add_action( 'wp', array( $c->context(), 'boot' ) );

		// Resolve switcher/hreflang/internal-link URLs to the real translation
		// target (object-id based) rather than a naive prefix swap. Internal links
		// with no translation defer to the configured fallback policy. These
		// answer WakaLang's own URL filters only, so they stay on in migration
		// preparation mode (the admin meta box still resolves translations).
		( new RequestGraphPrimer( $c->translation_resolver() ) )->register();
		( new TranslationUrlFilter( $c->translation_resolver(), $c->options(), $c->repository(), $c->builder(), $c->post_language_scope() ) )->register();

		if ( $routing ) {
			// Root-language negotiation and explicit switch cookie persistence.
			add_action( 'init', array( $c->redirect_controller(), 'register' ) );

			// Admin bar language indicator + switcher (Issue #635). Registered
			// unconditionally (not admin-only) because admin_bar_menu fires on
			// front-end requests too; the switcher it shares lives in the container
			// so the front-end and admin-bar consumers are the same instance.
			$admin_bar_menu = new AdminBarLanguageMenu( $c->repository(), $c->context(), $c->resolver(), $c->switcher(), $c->translations(), $c->options() );
			add_action( 'init', array( $admin_bar_menu, 'register' ) );
		}

		// Gutenberg block (editor + front render). Registered on every request:
		// the block editor needs the block type on admin screens and the render
		// callback serves the front end.
		add_action( 'init', array( new \WakaLang\Blocks\LanguageSwitcherBlock( $c->switcher() ), 'register' ) );
		( new \WakaLang\Blocks\TranslationUrlBinding( $c->repository(), $c->translation_resolver(), $c->fallback_resolver(), $c->builder(), $c->translatable_post_types() ) )->register();

		if ( $routing ) {
			$this->register_markdown_renderer_integration();
		}

		// REST API (namespace wakalang/v1). Self-register on rest_api_init. Only the
		// theme-facing language registry stays a custom controller; the agent
		// surface's read/write REST parity is the core Abilities REST projection of
		// the abilities (docs/AI_NATIVE.md §9 REST unification).
		( new LanguagesController( $c->repository() ) )->register();

		if ( $routing ) {
			$this->register_public_rest_fields();
		}

		// The Query Loop language-scope editor assets are registered
		// unconditionally: enqueue_block_editor_assets fires on admin screens and
		// is a no-op elsewhere, so the class self-guards (Issue #291).
		( new QueryLoopLanguageScopeEditorAssets() )->register();

		// Prune assignments to a menu when it is deleted so the option never points
		// at a term that no longer exists (admin and front alike).
		add_action( 'wp_delete_nav_menu', array( $c->menu_locations(), 'forget_menu' ) );

		// Prune refs to a navigation when its wp_navigation post is permanently deleted.
		add_action( 'before_delete_post', array( $c->navigation_refs(), 'forget_for_deleted_post' ), 10, 2 );
		add_action( 'before_delete_post', array( $c->block_refs(), 'forget_for_deleted_post' ), 10, 2 );

		// Advertise core feature flags.
		add_filter( 'wakalang_available_features', array( $this->plugin, 'register_core_features' ) );
	}

	/**
	 * Locale, `<html lang>` and per-language site title/tagline (routing only).
	 *
	 * @return void
	 */
	private function register_locale_and_site_strings() {
		$c = $this->container;

		// Align WordPress core's locale with the current language. Registered
		// directly (not deferred to `init`) so the `determine_locale` filter is in
		// place before any theme/plugin `.mo` file loads. Reads the URL prefix
		// directly, so it works this early — before LanguageContext::boot().
		( new LocaleSwitcher( $c->repository(), $c->parser(), $c->options() ) )->register();

		// Guarantee <html lang>/dir directly from the language registry (Issue
		// #707) — a defensive layer independent of whether the locale switch
		// above succeeded. Reads the URL prefix directly (like LocaleSwitcher
		// above), falling back to the default language for an unprefixed page.
		( new LanguageAttributesFilter( $c->repository(), $c->parser() ) )->register();

		// Serve per-language site title / tagline on the front end. Registered
		// directly (not on `init`) so the option filters are in place before any
		// early `get_bloginfo()` call; resolution is by URL prefix, independent of
		// the locale switch above.
		$site_strings = new StringTranslationFilter( $c->repository(), $c->parser(), $c->string_translations() );
		$site_strings->register();
		// Migrated WPML admin texts (theme/plugin option strings). Hooks only the
		// imported option names, so a site with none adds no filters.
		( new OptionTranslationFilter( $c->repository(), $c->parser(), $c->option_translations() ) )->register();
		( new \WakaLang\Blocks\SiteStringBinding( $c->repository(), $site_strings ) )->register();
	}

	/**
	 * Markdown Renderer for GitHub cooperation (routing only).
	 *
	 * @return void
	 */
	private function register_markdown_renderer_integration() {
		$c = $this->container;

		// Markdown Renderer for GitHub cooperation. Registered on init:0 (not the
		// default priority used above) so its filters are in place before GFMR
		// evaluates its own multilingual layer on init:5 / wp. Cross-context: the
		// meta-box defer path also matters on admin requests, so this is core,
		// not front-end-only wiring.
		add_action(
			'init',
			array(
				new MarkdownRendererIntegration( $c->repository(), $c->options(), $c->builder(), $c->resolver(), $c->context(), $c->translations() ),
				'register',
			),
			0
		);
	}

	/**
	 * Fields added to, or rewriting, the core public REST responses (routing only).
	 *
	 * @return void
	 */
	private function register_public_rest_fields() {
		$c = $this->container;

		// Public Translation Graph field (issue #287): projects each post's language
		// and its publicly-viewable translation siblings (language / id / URL) onto
		// the core post REST responses, so a headless / external front end reads the
		// language switcher from first-party data. Read-only, leak-free (drafts /
		// private never surface) and cacheable; URLs come from the guard-protected
		// `wakalang_translate_post_url` filter (TranslationResolver + URL-prefix
		// SSOT), never a fabricated fallback.
		( new PostTranslationsField( $c->translations(), $c->repository(), $c->translatable_post_types() ) )->register();

		// The same read-only graph on the core term REST responses (Issue #740),
		// built through `wakalang_translate_term_url`.
		( new TermTranslationsField( $c->translations(), $c->repository(), new TranslatableTaxonomies() ) )->register();

		// WakaLang's own SEO title / meta description, read-only (Issue #740).
		( new PostSeoMetaField( $c->translatable_post_types() ) )->register();

		// The REST `link` / `permalink_template` follow the post's own language, not the
		// (always default-language) request URL (Issue #921).
		( new PostLinkLanguageFilter( $c->translatable_post_types(), $c->translations(), $c->builder() ) )->register();

		// The block editor's Query Loop preview is a REST request
		// (query_loop_block_query_vars does not reach the block editor), so the
		// REST half is registered directly, not through the front-end filter.
		( new QueryLoopLanguageScopeRestFilter( $c->query_clauses(), $c->query_loop_scope_resolver(), $c->translations(), $c->repository(), $c->options() ) )->register();
	}
}
