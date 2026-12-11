<?php
/**
 * Registers the front-end-only services.
 *
 * @package WakaLang
 */

namespace WakaLang\Bootstrap;

defined( 'ABSPATH' ) || exit;

use WakaLang\Frontend\BareSlugLanguageRedirect;
use WakaLang\Frontend\BlockLinkFilter;
use WakaLang\Frontend\HomeUrlFilter;
use WakaLang\Frontend\HreflangRenderer;
use WakaLang\Frontend\LanguageSuggestionBanner;
use WakaLang\Frontend\LinkFilter;
use WakaLang\Frontend\MenuFilter;
use WakaLang\Frontend\MenuLocationFilter;
use WakaLang\Frontend\BlockRefFilter;
use WakaLang\Frontend\NavigationRefFilter;
use WakaLang\Frontend\NotFoundLanguageFallbackNotice;
use WakaLang\Frontend\OpenGraphLocaleRenderer;
use WakaLang\Frontend\QueryLanguageFilter;
use WakaLang\Frontend\TermArchiveLanguageResolver;
use WakaLang\Frontend\TermQueryLanguageFilter;
use WakaLang\Frontend\TermArchiveExclusionGuard;
use WakaLang\Frontend\QueryLoopLanguageScopeFilter;
use WakaLang\Frontend\RobotsTxtSitemapFilter;
use WakaLang\Frontend\RankMathSitemapLanguageFilter;
use WakaLang\Frontend\SitemapLanguageFilter;
use WakaLang\Frontend\SingularLanguageGuard;
use WakaLang\Frontend\SingularSlugLanguageResolver;
use WakaLang\Frontend\UrlToPostIdLanguageFilter;
use WakaLang\Frontend\StaticPageFilter;
use WakaLang\Frontend\LanguageSwitcher;
use WakaLang\Infrastructure\TranslatableTaxonomies;
use WakaLang\Integrations\ContactForm7Integration;
use WakaLang\Seo\SeoMetaRenderer;

/**
 * Wires the visitor-facing page-render services.
 *
 * Runs only on a genuine front-end page render (see
 * {@see RequestContext::is_front_request()}): every service here self-guards
 * with the same condition at filter time, so skipping their *generation* on
 * admin/REST/cron/CLI requests changes nothing behaviourally — it only avoids
 * constructing objects those requests can never use (Issue #721, C-1).
 */
class FrontendRegistrar {

	/**
	 * Shared service container.
	 *
	 * @var Container
	 */
	private $container;

	/**
	 * Constructor.
	 *
	 * @param Container $container Shared service container.
	 */
	public function __construct( Container $container ) {
		$this->container = $container;
	}

	/**
	 * Register every front-end-only service.
	 *
	 * @return void
	 */
	public function register() {
		$c = $this->container;

		// Front-end language switcher (shortcode + template function) and its
		// Gutenberg block. The LanguageSwitcher instance itself is built in the
		// container (the admin bar shares it); only its page-render wiring is
		// front-only.
		add_action( 'init', array( $c->switcher(), 'register' ) );

		// hreflang alternate links in wp_head.
		( new HreflangRenderer( $c->repository(), $c->resolver(), $c->options() ) )->register();

		// og:locale / og:locale:alternate in wp_head, when no SEO plugin already
		// owns Open Graph output (Issue #711).
		( new OpenGraphLocaleRenderer( $c->repository(), $c->context(), $c->resolver(), $c->options() ) )->register();

		// One `Sitemap:` line per enabled language in robots.txt, deferring to
		// core's own wp_sitemaps_enabled decision (Issue #711), plus one Rank
		// Math sitemap index line per language when its module is active (W14).
		( new RobotsTxtSitemapFilter( $c->repository(), $c->builder(), $c->options() ) )->register();

		// 404 cross-language fallback notice (Issue #348): offer a link to
		// another language's translation of the same content, when one exists.
		add_action( 'init', array( new NotFoundLanguageFallbackNotice( $c->not_found_resolver(), $c->options(), $c->context() ), 'register' ) );

		// Visitor-side language suggestion banner (Issue #710): lets the
		// visitor's own browser surface a "this page is also available in
		// English" bar instead of redirecting. Off by default, never redirects,
		// and the server passes only page-invariant data, so prefixed URLs stay
		// fully page-cacheable.
		add_action( 'init', array( new LanguageSuggestionBanner( $c->repository(), $c->options(), $c->translation_resolver(), $c->context(), $c->string_translations() ), 'register' ) );

		// WakaLang-owned SEO title / meta description for translated posts.
		( new SeoMetaRenderer( $c->seo_meta_repository(), $c->translatable_post_types(), $c->context() ) )->register();

		add_action( 'init', array( new \WakaLang\Frontend\SourceFallback( $c->options(), $c->repository(), $c->parser(), $c->builder(), $c->translations(), $c->post_language_scope() ), 'register' ) );

		// A post requested under another language's URL prefix is a 404, not the
		// other language's content under that prefix (Issue #878).
		add_action( 'init', array( new SingularLanguageGuard( $c->parser(), $c->post_language_scope(), $c->translatable_post_types() ), 'register' ) );

		// A non-default-language post at a bare URL redirects (301) to its
		// default-language translation, as WPML did (Issue #903).
		add_action( 'init', array( new BareSlugLanguageRedirect( $c->translations(), $c->parser(), $c->repository(), $c->options(), $c->translatable_post_types() ), 'register' ) );

		// Posts that share a post_name resolve to the URL language's post, so the
		// guard above never 404s the right one (Issue #884).
		$slug_resolver = new SingularSlugLanguageResolver( $c->translations(), $c->parser(), $c->repository(), $c->translatable_post_types() );
		add_action( 'init', array( $slug_resolver, 'register' ) );

		// The same question for url_to_postid(), which plugins such as VK Blocks
		// Pro use to look a post up from a language-prefixed URL (Issue #1123).
		add_action( 'init', array( new UrlToPostIdLanguageFilter( $slug_resolver, $c->parser() ), 'register' ) );

		// Scope front-end post listings (blog index / archives / search) to the
		// current language.
		add_action( 'init', array( new QueryLanguageFilter( $c->query_clauses(), $c->parser(), $c->repository(), $c->options() ), 'register' ) );

		// Scope front-end term lists (category lists, tag clouds) to the current
		// language and count each term's posts in that language (Issue #1116).
		add_action( 'init', array( new TermQueryLanguageFilter( $c->query_clauses(), $c->term_language_counts(), $c->parser(), $c->repository(), $c->options(), new TranslatableTaxonomies() ), 'register' ) );

		// Point a tag / category / taxonomy archive at the URL language's term, so
		// /en/tag/<slug>/ lists the English term's posts (Issue #879).
		add_action( 'init', array( new TermArchiveExclusionGuard(), 'register' ) );
		add_action( 'init', array( new TermArchiveLanguageResolver( $c->translations(), $c->parser(), $c->repository(), $c->options() ), 'register' ) );

		// Let a single Query Loop block override the language scope above
		// (current / all / a specific language) without touching the main query
		// (Issue #291). The REST half lives in CoreRegistrar.
		add_action( 'init', array( new QueryLoopLanguageScopeFilter( $c->query_clauses(), $c->query_loop_scope_resolver(), $c->context(), $c->options() ), 'register' ) );

		// Split WP core's wp-sitemap.xml by language: each /en/ sitemap lists only
		// the posts/terms that belong in that language. The
		// wp_sitemaps_enabled override registers immediately (not on `init`) so it
		// is in place before WordPress core's own init-hooked
		// wp_sitemaps_get_server() runs its one-time enabled check (Issue #679;
		// see register_early()'s own docblock).
		$sitemap_language_filter = new SitemapLanguageFilter( $c->query_clauses(), $c->parser(), $c->repository(), $c->options() );
		$sitemap_language_filter->register_early();
		add_action( 'init', array( $sitemap_language_filter, 'register' ) );

		// Rank Math builds its own sitemaps, so the core filter above never sees
		// them; drop other languages' entries there too (Issue #891).
		add_action( 'init', array( new RankMathSitemapLanguageFilter( $c->translations(), $c->parser(), $c->repository(), $c->options(), $c->post_language_scope(), $c->builder() ), 'register' ) );

		// Render each language's translated Contact Form 7 form for
		// [contact-form-7 id="…"] (W12). Built only when CF7 is loaded, so sites
		// without CF7 never autoload the class.
		add_action(
			'init',
			static function () use ( $c ) {
				if ( ! defined( 'WPCF7_VERSION' ) ) {
					return;
				}
				( new ContactForm7Integration( $c->translation_resolver(), $c->context() ) )->register();
			}
		);

		// Keep internal links, classic + block nav-menu URLs and home_url() output
		// on the current language.
		add_action( 'init', array( new LinkFilter( $c->link_localizer(), $c->context() ), 'register' ) );
		add_action( 'init', array( new MenuFilter( $c->link_localizer(), $c->context() ), 'register' ) );
		add_action( 'init', array( new BlockLinkFilter( $c->link_localizer(), $c->context() ), 'register' ) );
		add_action( 'init', array( new HomeUrlFilter( $c->link_localizer(), $c->context() ), 'register' ) );

		// Resolve a static front page (show_on_front=page) / posts page to the
		// current language's translation, so the language home actually renders
		// translated content instead of always the default language's page
		// (Issue #222).
		add_action( 'init', array( new StaticPageFilter( $c->repository(), $c->parser(), $c->translation_resolver(), $c->builder() ), 'register' ) );

		// Show the language's own nav menu at each theme location on non-default
		// requests (Issue #185). Runs at priority 20 (after MenuFilter's URL
		// localization at 10).
		add_action( 'init', array( new MenuLocationFilter( $c->context(), $c->repository(), $c->menu_locations(), $c->options() ), 'register' ) );

		// Block-theme counterpart: swap the core/navigation block's wp_navigation ref
		// to the language's own navigation on non-default requests via render_block_data.
		add_action( 'init', array( new NavigationRefFilter( $c->context(), $c->repository(), $c->navigation_refs(), $c->options() ), 'register' ) );

		add_action( 'init', array( new BlockRefFilter( $c->context(), $c->repository(), $c->block_refs(), $c->options() ), 'register' ) );
	}
}
