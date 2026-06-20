<?php
/**
 * Shared SQL fragments that scope a posts query to the current language.
 *
 * @package WakaLang
 */

namespace WakaLang\Translation;

use WakaLang\Language\LanguageRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the JOIN + WHERE fragments that restrict a `WP_Query`/`$wpdb` posts
 * query to the posts that belong in a given language's archive (PRODUCT_SPEC
 * §2.1 / §5.3). It is the single owner of that SQL shape so every consumer
 * (post archives, sitemaps, switcher counts, …) filters identically.
 *
 * Built independently of any request-type guard so it is callable from both the
 * front end and admin tooling.
 *
 * ## Data model it relies on
 * `wakalang_translations` has UNIQUE KEY `object_unique (object_type, object_id)`,
 * so a post (object_type='post') has **at most one** row — it is the version for
 * exactly one language, or it is unassigned (no row). That single-row guarantee
 * is what lets a `LEFT JOIN` keyed on `object_id` express the whole filter
 * without multiplying rows: the join contributes 0 or 1 row per post, so COUNTs
 * and pagination stay exact.
 *
 * ## Anti-join form
 * "post with no language row" is an anti-join. It can be written as
 * `LEFT JOIN … WHERE alias.object_id IS NULL` or as a correlated
 * `NOT EXISTS (…)`. Both resolve through `object_unique`; the LEFT JOIN form is
 * adopted here because the same join already serves the "assigned to target"
 * branch — one join covers both, no per-row correlated subquery. See
 * docs/ARCHITECTURE.md for the EXPLAIN comparison that justifies the choice.
 *
 * ## object_subtype is deliberately NOT in the ON clause
 * Pages and custom post types share `object_type='post'` and differ only by
 * `object_subtype`. Because `object_unique` is keyed on (object_type, object_id),
 * one post id maps to one row regardless of subtype, so adding the subtype to the
 * join would be redundant and would stop the lookup from resolving through
 * `object_unique`. WP_Query's own `post_type` clause already restricts the post
 * set; this builder only layers the language constraint on top.
 *
 * The table/posts names are interpolated because an identifier cannot be a
 * prepared placeholder; the language value always goes through prepare().
 */
class LanguageQueryClauses {

	/**
	 * SQL alias for the joined translations table.
	 */
	const ALIAS = 'wakalang_tr';

	/**
	 * Unassigned posts (no language row) appear only in the default language's
	 * archive — everywhere else they are hidden.
	 */
	const POLICY_SHOW_IN_DEFAULT = 'show_in_default';

	/**
	 * Unassigned posts appear in every language's archive.
	 */
	const POLICY_SHOW_EVERYWHERE = 'show_everywhere';

	/**
	 * Unassigned posts appear in no language archive (only assigned posts show).
	 */
	const POLICY_HIDE = 'hide';

	/**
	 * Object type this builder filters. Posts, pages and CPTs all use 'post'.
	 */
	const OBJECT_TYPE = 'post';

	/**
	 * Object type for taxonomy terms. Every taxonomy shares 'term'; the taxonomy
	 * lives in object_subtype, which (as with posts) is deliberately not part of
	 * the join — object_unique(object_type, object_id) already guarantees one row
	 * per term id.
	 */
	const OBJECT_TYPE_TERM = 'term';

	/**
	 * Default SQL alias WordPress gives the terms table inside `terms_clauses`
	 * (`FROM $wpdb->terms AS t`).
	 */
	const TERMS_ALIAS = 't';

	/**
	 * WordPress database access.
	 *
	 * @var \wpdb
	 */
	private $wpdb;

	/**
	 * Prefixed translations table name.
	 *
	 * @var string
	 */
	private $table;

	/**
	 * Language registry (default code + code validation).
	 *
	 * @var LanguageRepository
	 */
	private $languages;

	/**
	 * Constructor.
	 *
	 * @param \wpdb              $wpdb      WordPress database access.
	 * @param string             $table     Prefixed table name (from Database::table()).
	 * @param LanguageRepository $languages Language registry.
	 */
	public function __construct( \wpdb $wpdb, $table, LanguageRepository $languages ) {
		$this->wpdb      = $wpdb;
		$this->table     = (string) $table;
		$this->languages = $languages;
	}

	/**
	 * The LEFT JOIN fragment (policy-independent).
	 *
	 * Contributes 0 or 1 translations row per post (object_unique guarantee), so
	 * it never multiplies the result set.
	 *
	 * @param string $posts_table Posts table name. Defaults to $wpdb->posts.
	 * @return string Leading-space SQL, ready to append to a query's JOIN clause.
	 */
	public function join_clause( $posts_table = '' ) {
		$posts = '' === (string) $posts_table ? (string) $this->wpdb->posts : (string) $posts_table;
		$alias = self::ALIAS;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- identifiers (table/posts names, fixed object_type) are trusted; no user input.
		return " LEFT JOIN {$this->table} {$alias} ON ( {$alias}.object_id = {$posts}.ID AND {$alias}.object_type = '" . self::OBJECT_TYPE . "' )";
	}

	/**
	 * The LEFT JOIN fragment for a `terms_clauses` query (policy-independent).
	 *
	 * Mirrors {@see join_clause()} but keys on the terms table's `term_id` and
	 * `object_type='term'`. Inside `terms_clauses` the terms table is aliased `t`
	 * (`FROM $wpdb->terms AS t`); callers on a non-standard alias pass it in.
	 * Contributes 0 or 1 translations row per term (object_unique guarantee).
	 *
	 * @param string $terms_alias Alias of the terms table. Defaults to 't'.
	 * @return string Leading-space SQL, ready to append to a query's JOIN clause.
	 */
	public function term_join_clause( $terms_alias = self::TERMS_ALIAS ) {
		$terms = '' === (string) $terms_alias ? self::TERMS_ALIAS : (string) $terms_alias;
		$alias = self::ALIAS;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- identifiers (table/alias, fixed object_type) are trusted; no user input.
		return " LEFT JOIN {$this->table} {$alias} ON ( {$alias}.object_id = {$terms}.term_id AND {$alias}.object_type = '" . self::OBJECT_TYPE_TERM . "' )";
	}

	/**
	 * The WHERE fragment for a target language under the given policy.
	 *
	 * Returns '' for an empty or unknown language code — i.e. "no language
	 * constraint". Callers pair this with {@see join_clause()} and must treat ''
	 * as "skip the language filter entirely" (not "match nothing"); the current
	 * language is always a valid registered code, so '' only occurs on misuse.
	 *
	 * @param string $target_language Current language code.
	 * @param string $policy          One of the POLICY_* constants.
	 * @return string Leading ' AND …' SQL, or '' when the target is unknown.
	 */
	public function where_clause( $target_language, $policy = self::POLICY_HIDE ) {
		$target = (string) $target_language;

		if ( '' === $target || ! $this->languages->is_valid_code( $target ) ) {
			return '';
		}

		return $this->include_unassigned( $target, $policy )
			? $this->target_or_unassigned_clause( $target )
			: $this->target_only_clause( $target );
	}

	/**
	 * Append this builder's language JOIN/WHERE onto a `posts_clauses` array.
	 *
	 * The single home for the splice every `posts_clauses` consumer needs: the
	 * WHERE fragment is already `$wpdb->prepare`d and is concatenated verbatim (not
	 * re-prepared — WordPress does not prepare `posts_clauses['where']` again). An
	 * empty/unknown target yields no constraint, so the clauses pass through
	 * untouched ("no filter", not "match nothing").
	 *
	 * @param array<string,string> $clauses         The SQL clause fragments.
	 * @param string               $target_language Current language code.
	 * @param string               $policy          One of the POLICY_* constants.
	 * @return array<string,string>
	 */
	public function apply_to_clauses( array $clauses, $target_language, $policy = self::POLICY_HIDE ) {
		return $this->splice_clauses( $clauses, $target_language, $policy, $this->join_clause() );
	}

	/**
	 * Append this builder's language JOIN/WHERE onto a `terms_clauses` array.
	 *
	 * The term-side counterpart of {@see apply_to_clauses()}: the WHERE fragment
	 * (already `$wpdb->prepare`d) is object-type agnostic and is reused verbatim;
	 * only the JOIN differs (term_id / object_type='term'). An empty/unknown
	 * target yields no constraint, so the clauses pass through untouched.
	 *
	 * @param array<string,string> $clauses         The terms SQL clause fragments.
	 * @param string               $target_language Current language code.
	 * @param string               $policy          One of the POLICY_* constants.
	 * @param string               $terms_alias     Alias of the terms table ('t').
	 * @return array<string,string>
	 */
	public function apply_to_term_clauses( array $clauses, $target_language, $policy = self::POLICY_HIDE, $terms_alias = self::TERMS_ALIAS ) {
		return $this->splice_clauses( $clauses, $target_language, $policy, $this->term_join_clause( $terms_alias ) );
	}

	/**
	 * Splice the language WHERE plus a caller-supplied JOIN onto a clauses array.
	 *
	 * The shared body of {@see apply_to_clauses()} (posts) and
	 * {@see apply_to_term_clauses()} (terms): the WHERE fragment is object-type
	 * agnostic and identical for both, so only the JOIN differs. The fragment is
	 * already `$wpdb->prepare`d and is concatenated verbatim (WordPress does not
	 * re-prepare a `*_clauses['where']`). An empty/unknown target yields no
	 * constraint, so the clauses pass through untouched ("no filter", not "match
	 * nothing").
	 *
	 * @param array<string,string> $clauses         The SQL clause fragments.
	 * @param string               $target_language Current language code.
	 * @param string               $policy          One of the POLICY_* constants.
	 * @param string               $join            The JOIN fragment to append.
	 * @return array<string,string>
	 */
	private function splice_clauses( array $clauses, $target_language, $policy, $join ) {
		$where = $this->where_clause( $target_language, $policy );

		if ( '' === $where ) {
			return $clauses;
		}

		$clauses['join']  = ( isset( $clauses['join'] ) ? (string) $clauses['join'] : '' ) . $join;
		$clauses['where'] = ( isset( $clauses['where'] ) ? (string) $clauses['where'] : '' ) . $where;

		return $clauses;
	}

	/**
	 * Whether unassigned posts are surfaced for this target under this policy.
	 *
	 * @param string $target Target language code (already validated).
	 * @param string $policy Policy constant.
	 * @return bool
	 */
	private function include_unassigned( $target, $policy ) {
		switch ( $policy ) {
			case self::POLICY_SHOW_EVERYWHERE:
				return true;

			case self::POLICY_SHOW_IN_DEFAULT:
				return $target === $this->languages->default_code();

			case self::POLICY_HIDE:
			default:
				return false;
		}
	}

	/**
	 * WHERE matching only posts assigned to the target language.
	 *
	 * @param string $target Target language code.
	 * @return string
	 */
	private function target_only_clause( $target ) {
		$alias = self::ALIAS;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- alias is a trusted constant; value is prepared.
		return $this->wpdb->prepare( " AND {$alias}.language_code = %s", $target );
	}

	/**
	 * WHERE matching target-language posts plus unassigned posts (anti-join).
	 *
	 * @param string $target Target language code.
	 * @return string
	 */
	private function target_or_unassigned_clause( $target ) {
		$alias = self::ALIAS;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- alias is a trusted constant; value is prepared.
		return $this->wpdb->prepare( " AND ( {$alias}.language_code = %s OR {$alias}.object_id IS NULL )", $target );
	}
}
