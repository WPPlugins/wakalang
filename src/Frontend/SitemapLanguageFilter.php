<?php
/**
 * Scopes the core wp-sitemap providers to the current language.
 *
 * @package WakaLang
 */

namespace WakaLang\Frontend;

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
 * emits `/en/…` entry URLs. This class adds only the *content* half: restricting
 * which posts/terms each language's sitemap lists.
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
	 * Constructor.
	 *
	 * @param LanguageQueryClauses       $clauses    Language-scoping SQL builder.
	 * @param UrlPrefixParser            $parser     URL prefix parser.
	 * @param LanguageRepository         $repository Language registry.
	 * @param Options                    $options    Plugin options.
	 * @param TranslatablePostTypes|null $translatable_post_types Translatable post types.
	 */
	public function __construct( LanguageQueryClauses $clauses, UrlPrefixParser $parser, LanguageRepository $repository, Options $options, ?TranslatablePostTypes $translatable_post_types = null ) {
		$this->clauses                 = $clauses;
		$this->parser                  = $parser;
		$this->repository              = $repository;
		$this->options                 = $options;
		$this->translatable_post_types = $translatable_post_types ? $translatable_post_types : new TranslatablePostTypes( $options );
	}

	/**
	 * Register the sitemap query-arg filters (front-end requests only).
	 *
	 * Guards only on the request type here (sitemaps are a front-end render, never
	 * admin/AJAX/cron/REST). The enable flag is read *per request* in the arg
	 * filters below — not here — because {@see register()} runs once on `init`,
	 * before the languages option is read on a real site and before a settings
	 * toggle would otherwise need a re-init to take effect. This mirrors
	 * {@see QueryLanguageFilter::register()}.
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
