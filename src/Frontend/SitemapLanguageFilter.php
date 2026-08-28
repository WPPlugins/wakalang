<?php
/**
 * Scopes the core wp-sitemap providers to the current language.
 *
 * @package WakaLang
 */

namespace WakaLang\Frontend;

use WakaLang\Diagnostics\SeoEnvironment;
use WakaLang\Infrastructure\Options;
use WakaLang\Infrastructure\TranslatablePostTypes;
use WakaLang\Language\LanguageRepository;
use WakaLang\Routing\UrlPrefixParser;
use WakaLang\Translation\LanguageQueryClauses;

defined( 'ABSPATH' ) || exit;

/**
 * Splits WordPress core's `wp-sitemap.xml` by language (PRODUCT_SPEC §8.3). Without
 * it, every language's posts and terms are listed together in one sitemap, which
 * is the wrong multilingual SEO signal (Google expects each localized URL grouped
 * with its language).
 *
 * ## How the language is resolved (the URL space, no new routing)
 * `/en/wp-sitemap.xml`, `/en/wp-sitemap-posts-post-1.xml`, … resolve without any
 * new routing. {@see HomeUrlFilter} localizes `home_url()` to the current prefix,
 * so WordPress's `WP::parse_request()` strips the `/en/` segment as the site root
 * and matches the *bare* core sitemap rule — the same prefix-aware path WakaLang
 * uses for ordinary pages (the {@see \WakaLang\Infrastructure\RewriteRules} mirror
 * is the fallback for when home_url is not prefixed). The current language is
 * therefore taken from the URL prefix itself ({@see UrlPrefixParser} reading
 * `REQUEST_URI`), exactly as {@see QueryLanguageFilter} does — never from a query
 * var. The same localized `home_url()` makes `WP_Sitemaps_Provider::get_sitemap_url()`
 * emit `/en/…` sub-sitemap loc URLs, and `get_permalink()` (via {@see LinkFilter})
 * emits `/en/…` entry URLs. Most of this class is the *content* half: restricting
 * which posts/terms each language's sitemap lists. {@see prevent_sitemap_404()}
 * is the one piece that is not language-specific at all — it keeps a sitemap
 * request out of a core 404 misdetection regardless of language or prefix.
 *
 * ## How the providers are filtered
 * Core builds each provider's url-list with a `WP_Query` (posts) / `get_terms()`
 * (taxonomies) whose args pass through `wp_sitemaps_posts_query_args` /
 * `wp_sitemaps_taxonomies_query_args` immediately before the query runs. Those
 * arg filters are the trigger: each attaches a one-shot `posts_clauses` /
 * `terms_clauses` that injects the shared language JOIN/WHERE
 * ({@see LanguageQueryClauses}) into exactly the next query and then removes
 * itself — the same real-SQL approach the front-end archive filter uses, so
 * COUNT/max_num_pages (paginated sitemaps) stay exact. Posts and terms are scoped
 * identically to the front end (same enable flag, same unassigned-content policy),
 * keeping the sitemap consistent with what each `/en/` archive actually shows and
 * with the hreflang alternates {@see HreflangRenderer} emits.
 *
 * Since WP 6.1 (posts) / 6.3 (terms) the query cache key hashes the final SQL, so
 * two languages' otherwise-identical sitemap queries do not collide in cache.
 */
class SitemapLanguageFilter {

	use FrontRequestGuard;

	/**
	 * Shared language-scoping SQL builder.
	 *
	 * @var LanguageQueryClauses
	 */
	private $clauses;

	/**
	 * URL prefix parser (the source of truth for the current language).
	 *
	 * @var UrlPrefixParser
	 */
	private $parser;

	/**
	 * Language registry (default code fallback + enabled count).
	 *
	 * @var LanguageRepository
	 */
	private $repository;

	/**
	 * Plugin options (enable flag + unassigned policy).
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Translatable post types.
	 *
	 * @var TranslatablePostTypes
	 */
	private $translatable_post_types;

	/**
	 * SEO plugin detection.
	 *
	 * @var SeoEnvironment
	 */
	private $seo;

	/**
	 * Constructor.
	 *
	 * @param LanguageQueryClauses       $clauses    Language-scoping SQL builder.
	 * @param UrlPrefixParser            $parser     URL prefix parser.
	 * @param LanguageRepository         $repository Language registry.
	 * @param Options                    $options    Plugin options.
	 * @param TranslatablePostTypes|null $translatable_post_types Translatable post types.
	 * @param SeoEnvironment|null        $seo        SEO plugin detection.
	 */
	public function __construct( LanguageQueryClauses $clauses, UrlPrefixParser $parser, LanguageRepository $repository, Options $options, ?TranslatablePostTypes $translatable_post_types = null, ?SeoEnvironment $seo = null ) {
		$this->clauses                 = $clauses;
		$this->parser                  = $parser;
		$this->repository              = $repository;
		$this->options                 = $options;
		$this->translatable_post_types = $translatable_post_types ? $translatable_post_types : new TranslatablePostTypes( $options );
		$this->seo                     = $seo ? $seo : new SeoEnvironment();
	}

	/**
	 * Register the `wp_sitemaps_enabled` override immediately — not deferred to
	 * `init` like {@see register()}.
	 *
	 * WordPress core's own `wp_sitemaps_get_server()` is itself registered on
	 * `init` by `wp-includes/default-filters.php`, which is loaded before any
	 * plugin file. At the same default priority, a hook fires in registration
	 * order, so core's callback — which runs `WP_Sitemaps::init()`'s *one-time*
	 * `sitemaps_enabled()` check and, if false, skips registering the
	 * posts/taxonomies providers entirely — would always fire before an
	 * `init`-hooked WakaLang callback got the chance to add this override
	 * (Issue #679). No `PHP_INT_MAX` priority can fix that: the race is about
	 * *registration* order on `init`, not filter *priority* on
	 * `wp_sitemaps_enabled`. Calling this directly from `Plugin::boot()` (itself
	 * invoked while this plugin's own file loads, well before `do_action( 'init' )`
	 * fires) guarantees the filter exists before `WP_Sitemaps::init()` ever runs,
	 * mirroring {@see LocaleSwitcher}'s same early-registration reasoning for
	 * `determine_locale`.
	 *
	 * Unconditional (not gated on front-end requests): the Multilingual Doctor's
	 * {@see \WakaLang\Diagnostics\Checks\SitemapCheck} reads `wp_sitemaps_enabled`
	 * from an admin-context request and must see the same outcome a real
	 * front-end sitemap request would.
	 *
	 * @return void
	 */
	public function register_early() {
		// PHP_INT_MAX still matters for priority among filters that ARE
		// registered before evaluation (e.g. an SEO plugin's own
		// `add_filter( 'wp_sitemaps_enabled', '__return_false' )`), so this
		// still wins the final value regardless of the SEO plugin's own priority
		// or load order relative to WakaLang.
		add_filter( 'wp_sitemaps_enabled', array( $this, 'maybe_force_core_sitemap_enabled' ), PHP_INT_MAX );
	}

	/**
	 * Register the sitemap query-arg filters, and the `pre_handle_404` 404
	 * guard, front-end requests only.
	 *
	 * Guards only on the request type here (sitemaps are a front-end render, never
	 * admin/AJAX/cron/REST). The enable flag is read *per request* in the arg
	 * filters below — not here — because {@see register()} runs once on `init`,
	 * before the languages option is read on a real site and before a settings
	 * toggle would otherwise need a re-init to take effect. This mirrors
	 * {@see QueryLanguageFilter::register()}. {@see prevent_sitemap_404()} is
	 * registered unconditionally here (not gated on the query-filter enable flag)
	 * since it fixes route/status correctness, not sitemap content.
	 *
	 * @return void
	 */
	public function register() {
		if ( ! $this->is_front_request() ) {
			return;
		}

		add_filter( 'wp_sitemaps_post_types', array( $this, 'filter_post_types' ) );
		add_filter( 'wp_sitemaps_posts_query_args', array( $this, 'filter_posts_query_args' ), 10, 2 );
		add_filter( 'wp_sitemaps_taxonomies_query_args', array( $this, 'filter_taxonomies_query_args' ), 10, 2 );
		add_filter( 'pre_handle_404', array( $this, 'prevent_sitemap_404' ), 10, 2 );
	}

	/**
	 * Keep the core sitemap enabled even after a third-party SEO plugin has
	 * disabled it, when the admin has opted into running both side by side
	 * (Issue #679 — an SEO plugin's own combined sitemap has no notion of
	 * WakaLang's languages, so an enabled language's content never gets its own
	 * `/en/…` sitemap entries without the core, language-split sitemap this
	 * class provides).
	 *
	 * Scoped to a *detected SEO plugin* specifically — never overrides a site's
	 * own `wp_sitemaps_enabled === false` for an unrelated reason, most notably
	 * `blog_public` (WordPress's "Discourage search engines" setting), which
	 * `WP_Sitemaps::sitemaps_enabled()` seeds the filter's input with before any
	 * filter runs. Overriding that would fight the site owner's own explicit
	 * indexing preference, which this setting was never meant to touch.
	 *
	 * Never turns the core sitemap OFF: an already-true value (no SEO plugin, or
	 * one that leaves it alone) passes through unchanged.
	 *
	 * @param bool $enabled Whether `WP_Sitemaps` would otherwise be enabled.
	 * @return bool
	 */
	public function maybe_force_core_sitemap_enabled( $enabled ) {
		if ( $enabled || null === $this->seo->active_plugin() ) {
			return $enabled;
		}

		return $this->options->sitemap_force_core_with_seo_plugin();
	}

	/**
	 * Keep a core sitemap/stylesheet request out of `WP::handle_404()`'s
	 * fallback 404.
	 *
	 * Through WP 7.0, `WP_Query::parse_query()` had no concept of a sitemap
	 * request: none of is_singular/is_archive/is_search/is_feed matched one, so
	 * it fell into `is_home`, the catch-all "nothing else matched" default —
	 * which `WP::handle_404()`'s own bail-out list happens to also treat as a
	 * non-404 (`is_home() || is_search() || is_feed()`). That was never a
	 * deliberate "sitemaps are the home page" contract; it was an accident of
	 * `is_home`'s fallback position that `handle_404()` incidentally rode on.
	 *
	 * WordPress 7.1 added a dedicated `WP_Query::$is_sitemap` flag and
	 * correctly excludes it from the `is_home` fallback, but `handle_404()`'s
	 * bail-out list was not updated to check `is_sitemap()` too. A sitemap
	 * request is now neither is_home nor anything else on that list, so
	 * `handle_404()` marks it 404 (wrong HTTP status — `WP_Sitemaps::
	 * render_sitemaps()` on `template_redirect` still renders valid sitemap
	 * XML afterwards regardless, since it never checks `is_404()`, and neither
	 * `WP_Sitemaps_Renderer` nor `WP_Sitemaps_Stylesheet` ever re-asserts a
	 * status code). This restores the pre-7.1 non-404 outcome on every
	 * supported WordPress version, independent of the `is_home` accident it
	 * used to depend on. Unconditional on the language query-filter setting —
	 * this is route/status correctness, not content filtering, and affects a
	 * plain (unprefixed) sitemap request exactly the same as a language-
	 * prefixed one. `sitemap-stylesheet` is included alongside `sitemap` even
	 * though only `sitemap` feeds `WP_Query::$is_sitemap` — the two share the
	 * same `is_home`-accident history pre-7.1 and the same "bail early" check
	 * in `render_sitemaps()`, so a `.xsl` request is covered defensively even
	 * though nothing in core currently 404s it.
	 *
	 * Calls `status_header( 200 )` itself before returning, matching exactly
	 * what `handle_404()`'s own non-404 branch (`else { status_header( 200 ); }`)
	 * would have done — short-circuiting via `pre_handle_404` skips that branch
	 * entirely, so without this call nothing would explicitly assert the 200
	 * status (or fire the `status_header` filter third-party caching/CDN code
	 * may hook) for a sitemap request on any WordPress version, not only 7.1.
	 *
	 * @param bool|mixed $preempt Whether to short-circuit `handle_404()`.
	 * @param \WP_Query  $query   The main query.
	 * @return bool|mixed
	 */
	public function prevent_sitemap_404( $preempt, $query ) {
		if ( false !== $preempt ) {
			return $preempt;
		}

		if ( empty( $query->get( 'sitemap' ) ) && empty( $query->get( 'sitemap-stylesheet' ) ) ) {
			return false;
		}

		status_header( 200 );

		return true;
	}

	/**
	 * Restrict the sitemap post-type list to WakaLang's translatable types.
	 *
	 * @param array<string,\WP_Post_Type> $post_types Post-type objects indexed by slug.
	 * @return array<string,\WP_Post_Type>
	 */
	public function filter_post_types( $post_types ) {
		$allowed = array_flip( $this->translatable_post_types->all() );

		foreach ( $post_types as $slug => $type ) {
			if ( ! isset( $allowed[ $slug ] ) ) {
				unset( $post_types[ $slug ] );
			}
		}

		return $post_types;
	}

	/**
	 * On the posts sitemap query, attach the one-shot posts-clause injector.
	 *
	 * Fires immediately before core runs the provider's `WP_Query` (both the
	 * url-list query and the max_num_pages count query), so the injector binds to
	 * exactly that query. The args themselves are returned untouched. The enable
	 * flag is read here (per query) so toggling the setting takes effect on the
	 * next request without a re-init.
	 *
	 * @param array<string,mixed> $args      Query args for the posts sitemap.
	 * @param string              $post_type Post type the sitemap covers.
	 * @return array<string,mixed>
	 */
	public function filter_posts_query_args( $args, $post_type = '' ) {
		unset( $post_type );

		if ( ! $this->options->query_filter_enabled() ) {
			return $args;
		}

		add_filter( 'posts_clauses', array( $this, 'filter_post_clauses' ), 10, 1 );

		return $args;
	}

	/**
	 * Inject the language JOIN/WHERE into the sitemap posts query, then detach.
	 *
	 * @param array<string,string> $clauses The SQL clause fragments.
	 * @return array<string,string>
	 */
	public function filter_post_clauses( $clauses ) {
		remove_filter( 'posts_clauses', array( $this, 'filter_post_clauses' ), 10 );

		return $this->clauses->apply_to_clauses(
			(array) $clauses,
			$this->current_language(),
			$this->options->query_filter_untagged_policy()
		);
	}

	/**
	 * On the taxonomies sitemap query, attach the one-shot terms-clause injector.
	 *
	 * @param array<string,mixed> $args     Query args for the taxonomies sitemap.
	 * @param string              $taxonomy Taxonomy the sitemap covers.
	 * @return array<string,mixed>
	 */
	public function filter_taxonomies_query_args( $args, $taxonomy = '' ) {
		unset( $taxonomy );

		if ( ! $this->options->query_filter_enabled() ) {
			return $args;
		}

		add_filter( 'terms_clauses', array( $this, 'filter_term_clauses' ), 10, 1 );

		return $args;
	}

	/**
	 * Inject the language JOIN/WHERE into the sitemap terms query, then detach.
	 *
	 * @param array<string,string> $clauses The terms SQL clause fragments.
	 * @return array<string,string>
	 */
	public function filter_term_clauses( $clauses ) {
		remove_filter( 'terms_clauses', array( $this, 'filter_term_clauses' ), 10 );

		return $this->clauses->apply_to_term_clauses(
			(array) $clauses,
			$this->current_language(),
			$this->options->query_filter_untagged_policy()
		);
	}

	/**
	 * The current language for this request, from the URL prefix.
	 *
	 * Resolved fresh from the request URI (like {@see QueryLanguageFilter}) rather
	 * than the cached {@see \WakaLang\Language\LanguageContext}. A request with no
	 * prefix is the default language's sitemap.
	 *
	 * @return string
	 */
	private function current_language() {
		$code = $this->parser->parse_from_request();

		return ( null !== $code ) ? $code : $this->repository->default_code();
	}
}
