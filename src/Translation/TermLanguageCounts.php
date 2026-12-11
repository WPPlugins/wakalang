<?php
/**
 * Per-language published-post counts for taxonomy terms.
 *
 * @package WakaLang
 */

namespace WakaLang\Translation;

defined( 'ABSPATH' ) || exit;

/**
 * Counts, for one taxonomy, how many published posts of one language each term
 * holds (Issue #1116). A term's own `count` column is the total over every
 * language, so a category list or tag cloud on /en/ would show the sum of the ja
 * and en posts; this class supplies the number that matches the /en/ term
 * archive instead.
 *
 * The posts are matched with the same language JOIN/WHERE as the post archives
 * ({@see LanguageQueryClauses}), so a term's count equals the number of posts its
 * archive lists under the same unassigned-post policy. Like core's
 * `_update_post_term_count()`, only published posts of the taxonomy's object
 * types are counted (attachments are left out).
 *
 * One query per (taxonomy, language, policy, padded) per request: results are
 * kept in memory and keyed by the `posts` / `terms` `last_changed` markers, so a
 * post, term or translation change within the same PHP process is never served
 * a stale count.
 */
class TermLanguageCounts {

	/**
	 * WordPress database access.
	 *
	 * @var \wpdb
	 */
	private $wpdb;

	/**
	 * Shared language-scoping SQL builder.
	 *
	 * @var LanguageQueryClauses
	 */
	private $clauses;

	/**
	 * Request-local results, keyed by taxonomy/language/policy/mode/markers.
	 *
	 * @var array<string,array<int,int>>
	 */
	private $cache = array();

	/**
	 * Constructor.
	 *
	 * @param \wpdb                $wpdb    WordPress database access.
	 * @param LanguageQueryClauses $clauses Language-scoping SQL builder.
	 */
	public function __construct( \wpdb $wpdb, LanguageQueryClauses $clauses ) {
		$this->wpdb    = $wpdb;
		$this->clauses = $clauses;
	}

	/**
	 * Published-post counts of one language for every term of a taxonomy.
	 *
	 * Terms with no matching post are absent from the map (count 0).
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @param string $language Language code.
	 * @param string $policy   One of the LanguageQueryClauses::POLICY_* values.
	 * @param bool   $padded   Whether a term also counts its descendants' posts
	 *                         (each post once), like core's `pad_counts`.
	 * @return array<int,int> term_id => count.
	 */
	public function counts( $taxonomy, $language, $policy, $padded = false ) {
		$taxonomy = (string) $taxonomy;
		$padded   = $padded && is_taxonomy_hierarchical( $taxonomy );
		$key      = implode(
			'|',
			array(
				$taxonomy,
				(string) $language,
				(string) $policy,
				$padded ? 'padded' : 'direct',
				wp_cache_get_last_changed( 'posts' ),
				wp_cache_get_last_changed( 'terms' ),
			)
		);

		if ( ! isset( $this->cache[ $key ] ) ) {
			$this->cache[ $key ] = $this->query( $taxonomy, (string) $language, (string) $policy, $padded );
		}

		return $this->cache[ $key ];
	}

	/**
	 * Run the count query for one taxonomy.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @param string $language Language code.
	 * @param string $policy   Unassigned-post policy.
	 * @param bool   $padded   Whether to pad counts with descendants' posts.
	 * @return array<int,int>
	 */
	private function query( $taxonomy, $language, $policy, $padded ) {
		$post_types = $this->post_types( $taxonomy );
		$where      = $this->clauses->where_clause( $language, $policy );

		if ( array() === $post_types || '' === $where ) {
			return array();
		}

		$wpdb   = $this->wpdb;
		$join   = $this->clauses->join_clause( 'p' );
		$tax    = "'" . esc_sql( $taxonomy ) . "'";
		$types  = $this->quoted_list( $post_types );
		$select = $padded ? 'DISTINCT tt.term_id, tr.object_id' : 'tt.term_id, COUNT(DISTINCT p.ID) AS term_count';
		$group  = $padded ? '' : ' GROUP BY tt.term_id';

		// Values are esc_sql()-quoted and the WHERE fragment comes already
		// prepared from the builder, like CoverageReport's post-type list.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- see above.
		$sql = "SELECT {$select} FROM {$wpdb->term_relationships} tr"
			. " INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id"
			. " INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id{$join}"
			. " WHERE tt.taxonomy = {$tax} AND p.post_status = 'publish' AND p.post_type IN ( {$types} ){$where}{$group}";
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- escaped above; cached in memory per request by counts().
		$rows = (array) $wpdb->get_results( $sql, ARRAY_A );

		return $padded ? $this->pad( $taxonomy, $rows ) : $this->direct( $rows );
	}

	/**
	 * Map GROUP BY rows to term_id => count.
	 *
	 * @param array<int,array<string,mixed>> $rows Query rows.
	 * @return array<int,int>
	 */
	private function direct( array $rows ) {
		$counts = array();

		foreach ( $rows as $row ) {
			$counts[ (int) $row['term_id'] ] = (int) $row['term_count'];
		}

		return $counts;
	}

	/**
	 * Count each term's posts together with its descendants' posts, each post once.
	 *
	 * @param string                         $taxonomy Taxonomy name.
	 * @param array<int,array<string,mixed>> $rows     (term_id, object_id) rows.
	 * @return array<int,int>
	 */
	private function pad( $taxonomy, array $rows ) {
		$parents = array();

		foreach ( (array) _get_term_hierarchy( $taxonomy ) as $parent => $children ) {
			foreach ( (array) $children as $child ) {
				$parents[ (int) $child ] = (int) $parent;
			}
		}

		$objects = array();

		foreach ( $rows as $row ) {
			$term_id   = (int) $row['term_id'];
			$object_id = (int) $row['object_id'];
			$seen      = array();

			// Walk up the ancestors; $seen guards against a corrupt cyclic hierarchy.
			while ( $term_id > 0 && ! isset( $seen[ $term_id ] ) ) {
				$seen[ $term_id ]                  = true;
				$objects[ $term_id ][ $object_id ] = true;
				$term_id                           = isset( $parents[ $term_id ] ) ? $parents[ $term_id ] : 0;
			}
		}

		return array_map( 'count', $objects );
	}

	/**
	 * A comma-separated, quoted, esc_sql()-escaped SQL value list.
	 *
	 * @param string[] $values Values.
	 * @return string
	 */
	private function quoted_list( array $values ) {
		$quoted = array();

		foreach ( $values as $value ) {
			$quoted[] = "'" . esc_sql( $value ) . "'";
		}

		return implode( ', ', $quoted );
	}

	/**
	 * The post types a taxonomy's count covers (attachments excluded).
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return string[]
	 */
	private function post_types( $taxonomy ) {
		$object = get_taxonomy( $taxonomy );

		if ( ! $object ) {
			return array();
		}

		$types = array();

		foreach ( (array) $object->object_type as $type ) {
			$type = (string) $type;

			if ( '' !== $type && 'attachment' !== $type && ! in_array( $type, $types, true ) ) {
				$types[] = $type;
			}
		}

		return $types;
	}
}
