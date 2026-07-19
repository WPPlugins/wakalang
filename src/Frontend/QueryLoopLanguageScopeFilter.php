<?php
/**
 * Lets a single Query Loop block override the language-filtered query above.
 *
 * @package WakaLang
 */

namespace WakaLang\Frontend;

use WakaLang\Infrastructure\Options;
use WakaLang\Language\LanguageContext;
use WakaLang\Language\QueryLoopLanguageScopeResolver;
use WakaLang\Translation\LanguageQueryClauses;
use WakaLang\Translation\OneShotLanguageClauseFilter;

defined( 'ABSPATH' ) || exit;

/**
 * Front-end half of the Query Loop language-scope override (Issue #291, see
 * docs/ARCHITECTURE.md). A `core/query` block can carry
 * `query.wakalangLanguageScope` (`'current' | 'all' | <language code>`) to force
 * or lift the language filter {@see QueryLanguageFilter} applies to secondary
 * queries, independent of the site-wide `secondary_query_filter_enabled` setting.
 *
 * Hooks WordPress core's `query_loop_block_query_vars` filter, which fires
 * synchronously as the very last step of `build_query_vars_from_query_block()` —
 * immediately before `core/post-template` calls `new WP_Query( $query_args )` for
 * a non-inheriting Query Loop. Because nothing else can run a query in between,
 * a one-shot, self-removing `posts_clauses` closure is attached directly here for
 * a concrete target ({@see OneShotLanguageClauseFilter}, shared with
 * {@see \WakaLang\Rest\QueryLoopLanguageScopeRestFilter}), reusing the site's own
 * untagged-content policy ({@see Options::query_filter_untagged_policy()}) so a
 * block-level override differs from the archive filter only in *which* language
 * it targets, not in how unassigned content is treated.
 *
 * ## Marking the query for QueryLanguageFilter
 * A non-inheriting Query Loop's own `WP_Query` is, per WordPress core, itself a
 * *secondary* query — and often satisfies `is_home()` (core defaults it true
 * whenever nothing else distinguishes the query). Left alone,
 * {@see QueryLanguageFilter}'s independent `pre_get_posts` pass would filter it
 * too whenever `secondary_query_filter_enabled` is on, using the *site's*
 * current-URL language — silently fighting a block that explicitly asked for
 * `'all'` languages or a specific one. The query var {@see self::QUERY_VAR} is
 * stashed onto the query args whenever this class resolves an explicit override
 * (any of the three modes, including `'all'`), and `QueryLanguageFilter::applies()`
 * checks that marker directly and unconditionally, so the block-level choice
 * always wins over the sitewide secondary-query toggle.
 *
 * An inheriting Query Loop (`query.inherit === true`) reuses the already-executed
 * main `$wp_query` — `core/post-template` never builds a new query for it, so
 * this filter never fires for one and the override is silently inert there (the
 * editor also hides the control in that case): touching the main query is out of
 * scope (see the acceptance criteria in the issue).
 */
class QueryLoopLanguageScopeFilter {

	use FrontRequestGuard;
	use OneShotLanguageClauseFilter;

	/**
	 * The `query` attribute sub-key carrying the raw scope value.
	 */
	const ATTRIBUTE = 'wakalangLanguageScope';

	/**
	 * Query var marking a query this filter has already resolved an override for.
	 */
	const QUERY_VAR = 'wakalang_query_loop_scope';

	/**
	 * Shared language-scoping SQL builder.
	 *
	 * @var LanguageQueryClauses
	 */
	private $clauses;

	/**
	 * Pure attribute → target resolver.
	 *
	 * @var QueryLoopLanguageScopeResolver
	 */
	private $resolver;

	/**
	 * Current-language context.
	 *
	 * @var LanguageContext
	 */
	private $context;

	/**
	 * Plugin options (the untagged-content policy).
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Constructor.
	 *
	 * @param LanguageQueryClauses           $clauses  Language-scoping SQL builder.
	 * @param QueryLoopLanguageScopeResolver $resolver Attribute → target resolver.
	 * @param LanguageContext                $context  Current-language context.
	 * @param Options                        $options  Plugin options.
	 */
	public function __construct( LanguageQueryClauses $clauses, QueryLoopLanguageScopeResolver $resolver, LanguageContext $context, Options $options ) {
		$this->clauses  = $clauses;
		$this->resolver = $resolver;
		$this->context  = $context;
		$this->options  = $options;
	}

	/**
	 * Register the query-vars filter (front-end requests only).
	 *
	 * @return void
	 */
	public function register() {
		if ( ! $this->is_front_request() ) {
			return;
		}

		add_filter( 'query_loop_block_query_vars', array( $this, 'filter' ), 10, 3 );
	}

	/**
	 * Apply the block's language-scope override, if any.
	 *
	 * @param array<string,mixed> $query_args The query args being assembled.
	 * @param mixed               $block      The `WP_Block` rendering the query.
	 * @param int                 $page       The current page (unused).
	 * @return array<string,mixed> The query args, marked (not filtered directly)
	 *                              when this block carries an explicit override.
	 */
	public function filter( $query_args, $block, $page ) {
		unset( $page );

		$query = $this->block_query( $block );

		if ( ! empty( $query['inherit'] ) ) {
			return $query_args;
		}

		$raw      = isset( $query[ self::ATTRIBUTE ] ) ? (string) $query[ self::ATTRIBUTE ] : null;
		$resolved = $this->resolver->resolve( $raw, $this->context->get_current_language() );

		if ( null === $resolved ) {
			return $query_args;
		}

		// An explicit block-level scope always wins over the sitewide
		// secondary-query toggle for this specific query — see the class docblock.
		$query_args[ self::QUERY_VAR ] = true;

		if ( QueryLoopLanguageScopeResolver::ALL !== $resolved ) {
			$this->attach_language_clause_filter( $this->clauses, $resolved, $this->options->query_filter_untagged_policy() );
		}

		return $query_args;
	}

	/**
	 * The block's `query` context array, defensively normalised.
	 *
	 * @param mixed $block The `WP_Block` rendering the query.
	 * @return array<string,mixed>
	 */
	private function block_query( $block ) {
		if ( ! is_object( $block ) || ! isset( $block->context ) || ! is_array( $block->context ) ) {
			return array();
		}

		return isset( $block->context['query'] ) && is_array( $block->context['query'] ) ? $block->context['query'] : array();
	}
}
