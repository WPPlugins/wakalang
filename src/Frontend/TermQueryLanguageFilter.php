<?php
/**
 * Scopes front-end term lists (category lists, tag clouds) to the current language.
 *
 * @package WakaLang
 */

namespace WakaLang\Frontend;

use WakaLang\Infrastructure\Options;
use WakaLang\Infrastructure\TranslatableTaxonomies;
use WakaLang\Language\LanguageRepository;
use WakaLang\Routing\UrlPrefixParser;
use WakaLang\Translation\LanguageQueryClauses;
use WakaLang\Translation\TermLanguageCounts;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * Limits the terms a front-end `get_terms()` list returns to the current URL
 * language, and replaces each term's count with the number of its posts in that
 * language (Issue #1116). Without it, /en/ shows the ja terms of a category list
 * or tag cloud next to the en ones, each with the total over every language.
 *
 * ## Scope
 * - Front-end requests only ({@see FrontRequestGuard}).
 * - Opt-in: the `term_query_filter_enabled` setting (default off), subordinate to
 *   `query_filter_enabled`. The `wakalang_filter_term_queries` filter overrides
 *   it per query.
 * - Only list queries over translatable taxonomies
 *   ({@see TranslatableTaxonomies}). A query that names its terms (`include`,
 *   `slug`, `name`, `term_taxonomy_id`) or asks for a post's terms
 *   (`object_ids`, e.g. `get_the_terms()`) is left alone, so term lookups by
 *   slug — core's term archive resolution among them — are unchanged. Neither
 *   is `get => all`, which core uses to rebuild the stored term hierarchy.
 *
 * ## How
 * `terms_clauses` (priority 20) appends the shared language JOIN/WHERE
 * ({@see LanguageQueryClauses::apply_to_term_clauses()}); unassigned terms follow
 * `query_filter_untagged`, as posts do. A query that already carries the join
 * (the language-split sitemap adds it at priority 10) is not joined twice.
 * The `get_terms` filter then replaces `count` on returned `WP_Term` objects with
 * {@see TermLanguageCounts} (padded when the query asked for `pad_counts`) and,
 * under `hide_empty`, drops the terms whose language count is 0 — keeping, in a
 * hierarchical list, a parent whose descendant still has posts, as core does.
 *
 * Counts are rewritten only where `get_terms()` returns term objects: a query for
 * ids, names or a count is scoped but not recounted, and a direct
 * `new WP_Term_Query` (which does not fire `get_terms`) is scoped only. Under
 * `hide_empty` with a `number` limit the list can come back shorter than the
 * limit, because terms are removed after the SQL `LIMIT`.
 */
class TermQueryLanguageFilter {

	use FrontRequestGuard;

	/**
	 * Query vars that pick specific terms rather than list a taxonomy.
	 */
	const TARGETED_ARGS = array( 'include', 'slug', 'name', 'term_taxonomy_id', 'object_ids' );

	/**
	 * Shared language-scoping SQL builder.
	 *
	 * @var LanguageQueryClauses
	 */
	private $clauses;

	/**
	 * Per-language term counts.
	 *
	 * @var TermLanguageCounts
	 */
	private $counts;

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
	 * Plugin options.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Translatable taxonomies.
	 *
	 * @var TranslatableTaxonomies
	 */
	private $taxonomies;

	/**
	 * Constructor.
	 *
	 * @param LanguageQueryClauses   $clauses    Language-scoping SQL builder.
	 * @param TermLanguageCounts     $counts     Per-language term counts.
	 * @param UrlPrefixParser        $parser     URL prefix parser.
	 * @param LanguageRepository     $repository Language registry.
	 * @param Options                $options    Plugin options.
	 * @param TranslatableTaxonomies $taxonomies Translatable taxonomies.
	 */
	public function __construct( LanguageQueryClauses $clauses, TermLanguageCounts $counts, UrlPrefixParser $parser, LanguageRepository $repository, Options $options, TranslatableTaxonomies $taxonomies ) {
		$this->clauses    = $clauses;
		$this->counts     = $counts;
		$this->parser     = $parser;
		$this->repository = $repository;
		$this->options    = $options;
		$this->taxonomies = $taxonomies;
	}

	/**
	 * Register the hooks (front-end requests only).
	 *
	 * @return void
	 */
	public function register() {
		if ( ! $this->is_front_request() ) {
			return;
		}

		add_filter( 'terms_clauses', array( $this, 'filter_clauses' ), 20, 3 );
		add_filter( 'get_terms', array( $this, 'filter_terms' ), 10, 3 );
	}

	/**
	 * Whether a term query should be scoped to the current language.
	 *
	 * @param mixed $taxonomies Taxonomies the query covers.
	 * @param mixed $args       The query vars.
	 * @return bool
	 */
	public function applies( $taxonomies, $args ) {
		if ( ! $this->options->query_filter_enabled() ) {
			return false;
		}

		$taxonomies = array_values( array_filter( array_map( 'strval', (array) $taxonomies ) ) );
		$args       = (array) $args;

		if ( array() === $taxonomies ) {
			return false;
		}

		foreach ( $taxonomies as $taxonomy ) {
			if ( ! $this->taxonomies->supports( $taxonomy ) ) {
				return false;
			}
		}

		foreach ( self::TARGETED_ARGS as $key ) {
			if ( ! empty( $args[ $key ] ) ) {
				return false;
			}
		}

		// `get => all` asks for the whole taxonomy. Core uses it to rebuild the
		// stored `{$taxonomy}_children` hierarchy option; scoping it would save
		// one language's hierarchy for every request.
		if ( isset( $args['get'] ) && 'all' === $args['get'] ) {
			return false;
		}

		/**
		 * Whether WakaLang should scope a front-end term list to the current language.
		 *
		 * The default follows the `term_query_filter_enabled` setting (off by
		 * default). Return false to keep a specific list showing every language's
		 * terms, or true to scope one while the setting is off. Has no effect while
		 * `query_filter_enabled` is off. (Provisional — the signature may change
		 * before 1.0.)
		 *
		 * @since 0.9.7
		 *
		 * @param bool                $enabled    Whether to scope this term list.
		 * @param string[]            $taxonomies Taxonomies the query covers.
		 * @param array<string,mixed> $args       The term query vars.
		 */
		return (bool) apply_filters( 'wakalang_filter_term_queries', $this->options->term_query_filter_enabled(), $taxonomies, $args );
	}

	/**
	 * Append the language JOIN/WHERE to an in-scope term query.
	 *
	 * @param array<string,string> $pieces     The terms SQL clause fragments.
	 * @param mixed                $taxonomies Taxonomies the query covers.
	 * @param mixed                $args       The query vars.
	 * @return array<string,string>
	 */
	public function filter_clauses( $pieces, $taxonomies = array(), $args = array() ) {
		$pieces = (array) $pieces;

		if ( ! $this->applies( $taxonomies, $args ) ) {
			return $pieces;
		}

		// Already scoped (the language-split sitemap joins at priority 10): a
		// second join under the same alias would be an SQL error.
		if ( isset( $pieces['join'] ) && false !== strpos( (string) $pieces['join'], ' ' . LanguageQueryClauses::ALIAS . ' ' ) ) {
			return $pieces;
		}

		return $this->clauses->apply_to_term_clauses(
			$pieces,
			$this->current_language(),
			$this->options->query_filter_untagged_policy()
		);
	}

	/**
	 * Replace term counts with the current language's and apply hide_empty to them.
	 *
	 * @param mixed $terms      The terms get_terms() returns.
	 * @param mixed $taxonomies Taxonomies the query covers.
	 * @param mixed $args       The query vars.
	 * @return mixed
	 */
	public function filter_terms( $terms, $taxonomies = array(), $args = array() ) {
		if ( ! is_array( $terms ) || array() === $terms ) {
			return $terms;
		}

		foreach ( $terms as $term ) {
			if ( ! $term instanceof WP_Term ) {
				return $terms;
			}
		}

		if ( ! $this->applies( $taxonomies, $args ) ) {
			return $terms;
		}

		$args         = (array) $args;
		$language     = $this->current_language();
		$policy       = $this->options->query_filter_untagged_policy();
		$padded       = ! empty( $args['pad_counts'] );
		$hide_empty   = ! empty( $args['hide_empty'] );
		$hierarchical = ! empty( $args['hierarchical'] );
		$result       = array();

		foreach ( $terms as $term ) {
			$counts = $this->counts->counts( $term->taxonomy, $language, $policy, $padded );
			$count  = isset( $counts[ $term->term_id ] ) ? $counts[ $term->term_id ] : 0;

			if ( $hide_empty && 0 === $count && ! ( $hierarchical && $this->has_counted_descendant( $term, $language, $policy ) ) ) {
				continue;
			}

			$term        = clone $term;
			$term->count = $count;
			$result[]    = $term;
		}

		return $result;
	}

	/**
	 * Whether any descendant of a term has posts in the language.
	 *
	 * @param WP_Term $term     The term.
	 * @param string  $language Language code.
	 * @param string  $policy   Unassigned-post policy.
	 * @return bool
	 */
	private function has_counted_descendant( WP_Term $term, $language, $policy ) {
		if ( ! is_taxonomy_hierarchical( $term->taxonomy ) ) {
			return false;
		}

		$counts   = $this->counts->counts( $term->taxonomy, $language, $policy, false );
		$children = get_term_children( $term->term_id, $term->taxonomy );

		foreach ( is_array( $children ) ? $children : array() as $child_id ) {
			if ( ! empty( $counts[ (int) $child_id ] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The current language for this request, from the URL prefix.
	 *
	 * Read fresh from the request URI, like {@see QueryLanguageFilter}, because
	 * widgets may run term queries before the `wp` action finalises the context.
	 *
	 * @return string
	 */
	private function current_language() {
		$code = $this->parser->parse_from_request();

		return ( null !== $code ) ? $code : $this->repository->default_code();
	}
}
