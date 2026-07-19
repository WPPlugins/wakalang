<?php
/**
 * Shared one-shot `posts_clauses` attachment for a resolved language target.
 *
 * @package WakaLang
 */

namespace WakaLang\Translation;

defined( 'ABSPATH' ) || exit;

/**
 * Attaches a self-removing `posts_clauses` filter that scopes the next query to
 * a single, already-resolved language target. Shared by
 * {@see \WakaLang\Frontend\QueryLoopLanguageScopeFilter} (front-end) and
 * {@see \WakaLang\Rest\QueryLoopLanguageScopeRestFilter} (REST) — both fire their
 * hook synchronously immediately before a `new WP_Query(...)` call, so a
 * one-shot closure attached directly here (rather than a query-var marker plus a
 * separate `pre_get_posts` pass) is sufficient in either context.
 */
trait OneShotLanguageClauseFilter {

	/**
	 * Attach the one-shot `posts_clauses` injector for the resolved target.
	 *
	 * @param LanguageQueryClauses $clauses         Language-scoping SQL builder.
	 * @param string               $target_language Resolved language code.
	 * @param string               $policy          One of the LanguageQueryClauses::POLICY_* values.
	 * @return void
	 */
	private function attach_language_clause_filter( LanguageQueryClauses $clauses, $target_language, $policy ) {
		$callback = null;

		$callback = function ( $clauses_array ) use ( &$callback, $clauses, $target_language, $policy ) {
			remove_filter( 'posts_clauses', $callback, 10 );

			return $clauses->apply_to_clauses( $clauses_array, $target_language, $policy );
		};

		add_filter( 'posts_clauses', $callback, 10, 1 );
	}
}
