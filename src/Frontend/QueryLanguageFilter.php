<?php
/**
 * Scopes front-end post-listing queries to the current language.
 *
 * @package WakaLang
 */

namespace WakaLang\Frontend;

use WakaLang\Infrastructure\Options;
use WakaLang\Language\LanguageRepository;
use WakaLang\Routing\UrlPrefixParser;
use WakaLang\Translation\LanguageQueryClauses;
use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Restricts the posts that appear in a language's archives/listings to the posts
 * that belong in that language (PRODUCT_SPEC §2.1 / §7). Without it, /en/ would
 * show ja and en posts mixed together on the blog index, archives and search.
 *
 * ## How the two hooks divide the work
 * `pre_get_posts` decides *whether* a query is in scope (it is the only place the
 * query's own conditional tags — is_home/is_archive/is_search/… — are reliable),
 * and on a match attaches a one-shot {@see filter_clauses()} to `posts_clauses`.
 * `posts_clauses` then injects the actual SQL ({@see LanguageQueryClauses}) into
 * the JOIN/WHERE the query is about to run. The clause builder keys on
 * `object_unique`, so COUNT/found_posts and pagination stay exact — that is why
 * `posts_clauses` (real SQL) is used rather than `post__in` (which would cap the
 * result at the ids we precompute and break pagination on large archives).
 *
 * ## Why the WHERE fragment is concatenated, not re-prepared
 * {@see LanguageQueryClauses::where_clause()} already returns a `$wpdb->prepare`d
 * ` AND …` string. `posts_clauses['where']` is spliced into the query verbatim
 * (WordPress does not prepare it again), so it must be appended as-is. Running it
 * through `prepare()` a second time would double-escape any `%`.
 *
 * ## Main vs secondary queries
 * The main query is always filtered (subject to the `query_filter_enabled`
 * setting). Secondary queries (`new WP_Query`, `get_posts()`) follow the
 * `secondary_query_filter_enabled` setting (default off): when it is on they are
 * scoped too — Recent Posts widgets, Latest Posts blocks and theme/shortcode
 * `WP_Query` runs all execute through `new WP_Query` (`suppress_filters => false`)
 * and so reach `posts_clauses`. The `wakalang_filter_secondary_queries` filter
 * lets a theme override that per query (return false to opt one out). A secondary
 * query built with `suppress_filters => true` (e.g. the `get_posts()` function)
 * never reaches `posts_clauses` and so cannot be filtered regardless; the clause
 * injector is not even attached for it (see {@see maybe_filter()}). Secondary
 * scoping is subordinate to `query_filter_enabled`: with the main filter off,
 * nothing is filtered. (Documented in HOOKS.md.)
 *
 * A query a Query Loop block has already resolved its own language scope for
 * ({@see QueryLoopLanguageScopeFilter}) is unconditionally excluded from this
 * class's own secondary-query scoping ({@see applies()}) — the block-level
 * choice always wins, regardless of the `wakalang_filter_secondary_queries`
 * filter or the `secondary_query_filter_enabled` setting.
 */
class QueryLanguageFilter {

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
	 * Language registry (default code fallback).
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
	 * Constructor.
	 *
	 * @param LanguageQueryClauses $clauses    Language-scoping SQL builder.
	 * @param UrlPrefixParser      $parser     URL prefix parser.
	 * @param LanguageRepository   $repository Language registry.
	 * @param Options              $options    Plugin options.
	 */
	public function __construct( LanguageQueryClauses $clauses, UrlPrefixParser $parser, LanguageRepository $repository, Options $options ) {
		$this->clauses    = $clauses;
		$this->parser     = $parser;
		$this->repository = $repository;
		$this->options    = $options;
	}

	/**
	 * The current language for this request, from the URL prefix.
	 *
	 * Resolved fresh from the request URI (like {@see LocaleSwitcher}) rather than
	 * the cached {@see \WakaLang\Language\LanguageContext}, because `pre_get_posts`
	 * / `posts_clauses` fire *before* the `wp` action that finalises the context.
	 * A request with no prefix is the default language's listing.
	 *
	 * @return string
	 */
	private function current_language() {
		$code = $this->parser->parse_from_request();

		return ( null !== $code ) ? $code : $this->repository->default_code();
	}

	/**
	 * Register the pre_get_posts hook (front-end requests only).
	 *
	 * Admin / REST / AJAX / cron are excluded by {@see FrontRequestGuard}: those
	 * contexts must keep seeing every language (e.g. the admin post list, the
	 * block editor's REST fetches).
	 *
	 * @return void
	 */
	public function register() {
		if ( ! $this->is_front_request() ) {
			return;
		}

		add_action( 'pre_get_posts', array( $this, 'maybe_filter' ) );
	}

	/**
	 * On an in-scope query, attach the one-shot clause injector.
	 *
	 * The enable flag is read here (per query) rather than at {@see register()}
	 * so toggling the setting takes effect on the next request without a re-init.
	 *
	 * @param WP_Query $query The query being parsed.
	 * @return void
	 */
	public function maybe_filter( $query ) {
		if ( ! $this->options->query_filter_enabled() ) {
			return;
		}

		// A query that suppresses filters (e.g. the get_posts() function, default
		// suppress_filters => true) never fires posts_clauses, so the one-shot
		// injector would leak onto a later query. Skip it before the scope check —
		// it cannot be language-scoped here anyway (see the class docblock).
		if ( $query->get( 'suppress_filters' ) ) {
			return;
		}

		if ( ! $this->applies( $query ) ) {
			return;
		}

		// pre_get_posts fires at the top of WP_Query::get_posts(); posts_clauses
		// fires later in the *same* get_posts() call with no nested query between
		// them, so this targeted filter binds to exactly this query and removes
		// itself on first fire (see filter_clauses()).
		add_filter( 'posts_clauses', array( $this, 'filter_clauses' ), 10, 2 );
	}

	/**
	 * Whether this query should be scoped to the current language.
	 *
	 * Uses the query's *own* conditional methods (not the global is_*() tags,
	 * which only reflect the main query) so secondary queries are judged on their
	 * own terms. Singular views are excluded — a single post is served on its own
	 * URL regardless of language. Secondary queries default to the
	 * `secondary_query_filter_enabled` setting and can be overridden per query via
	 * the `wakalang_filter_secondary_queries` filter.
	 *
	 * ## Feeds (Issue #124)
	 * `is_feed()` is part of the scope set so RSS/Atom feeds are language-scoped
	 * like their HTML listings (`/en/feed/` carries only en posts). WordPress sets
	 * **only** `is_feed` on the site feed — `is_home`/`is_archive` stay false there
	 * — so without this term the main feed would escape filtering and mix every
	 * language. A category/author/date feed sets both its archive flag and
	 * `is_feed`; because `applies()` returns a single boolean and
	 * {@see maybe_filter()} attaches the clause injector exactly once per query,
	 * the overlap is inclusive, not a double application. A single post's comment
	 * feed (`/post/feed/`) is `is_singular` and is excluded by the guard above —
	 * it serves one post on its own URL and must not be scoped as a listing.
	 *
	 * @param mixed $query The query to test (a WP_Query on real WordPress hooks).
	 * @return bool
	 */
	public function applies( $query ) {
		if ( ! $query instanceof WP_Query ) {
			return false;
		}

		// A Query Loop block that has already resolved its own explicit language
		// scope (Issue #291, QueryLoopLanguageScopeFilter) always wins over the
		// sitewide secondary-query setting. Checked directly here rather than via
		// `wakalang_filter_secondary_queries` — that hook is a theme-facing opt-out
		// whose own callback could clobber the block's choice depending on filter
		// ordering, whereas this short-circuit is unconditional.
		if ( $query->get( QueryLoopLanguageScopeFilter::QUERY_VAR ) ) {
			return false;
		}

		if ( ! $query->is_main_query() ) {
			/**
			 * Whether WakaLang should also language-scope secondary queries.
			 *
			 * The default follows the `secondary_query_filter_enabled` setting
			 * (off by default). When on, return false here to opt a specific
			 * secondary query out; when off, return true to opt one in. A secondary
			 * query built with `suppress_filters => true` cannot be filtered even
			 * when this returns true, because it bypasses `posts_clauses`.
			 * (Provisional — the signature may change before 1.0.)
			 *
			 * @since 0.1.0
			 *
			 * @param bool     $enabled Whether to filter secondary queries.
			 * @param WP_Query $query   The secondary query.
			 */
			if ( ! apply_filters( 'wakalang_filter_secondary_queries', $this->options->secondary_query_filter_enabled(), $query ) ) {
				return false;
			}
		}

		if ( $query->is_singular() ) {
			return false;
		}

		return $query->is_home()
			|| $query->is_search()
			|| $query->is_archive()
			|| $query->is_category()
			|| $query->is_tag()
			|| $query->is_author()
			|| $query->is_date()
			|| $query->is_post_type_archive()
			|| $query->is_feed();
	}

	/**
	 * Inject the language JOIN/WHERE into the query's SQL clauses.
	 *
	 * Removes itself immediately so it never leaks into a later query that reuses
	 * the same get_posts() path, then re-checks scope defensively before touching
	 * the clauses.
	 *
	 * @param array<string,string> $clauses The SQL clause fragments.
	 * @param WP_Query             $query   The query being assembled.
	 * @return array<string,string>
	 */
	public function filter_clauses( $clauses, $query ) {
		remove_filter( 'posts_clauses', array( $this, 'filter_clauses' ), 10 );

		if ( ! $this->applies( $query ) ) {
			return $clauses;
		}

		return $this->clauses->apply_to_clauses(
			$clauses,
			$this->current_language(),
			$this->options->query_filter_untagged_policy()
		);
	}
}
