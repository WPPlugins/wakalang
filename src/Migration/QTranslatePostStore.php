<?php
/**
 * Database lookups for the qTranslate-XT import (Issue #739).
 *
 * @package WakaLang
 */

namespace WakaLang\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Finds posts whose title, content or excerpt still carries qTranslate-XT
 * language tags, and answers slug-collision questions for the dry run.
 *
 * The LIKE prefilter is deliberately loose (`[:`, `{:`, `<!--:`); the importer
 * confirms each candidate with {@see QTranslateParser::has_tags()}. A post the
 * importer has already split no longer carries tags, so a re-run naturally
 * skips it. Kept separate from the importer so Track A can substitute it.
 */
class QTranslatePostStore {

	/**
	 * Statuses never imported (WordPress internals and the trash).
	 */
	const EXCLUDED_STATUSES = array( 'auto-draft', 'trash', 'inherit' );

	/**
	 * Candidate post ids of the given types, oldest first.
	 *
	 * @param string[] $post_types Post types to scan.
	 * @param int      $limit      Maximum ids to return.
	 * @return int[]
	 */
	public function candidate_ids( array $post_types, $limit ) {
		global $wpdb;

		$post_types = array_values( array_filter( array_map( 'strval', $post_types ) ) );
		$limit      = max( 1, (int) $limit );
		if ( empty( $post_types ) ) {
			return array();
		}

		$type_placeholders   = implode( ', ', array_fill( 0, count( $post_types ), '%s' ) );
		$status_placeholders = implode( ', ', array_fill( 0, count( self::EXCLUDED_STATUSES ), '%s' ) );
		$likes               = array();
		$params              = array_merge( $post_types, self::EXCLUDED_STATUSES );

		foreach ( array( 'post_title', 'post_content', 'post_excerpt' ) as $column ) {
			foreach ( array( '[:', '{:', '<!--:' ) as $needle ) {
				$likes[]  = "{$column} LIKE %s";
				$params[] = '%' . $wpdb->esc_like( $needle ) . '%';
			}
		}
		$params[] = $limit;

		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- placeholders are built above from fixed lists.
		$sql = "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ({$type_placeholders}) AND post_status NOT IN ({$status_placeholders}) AND (" . implode( ' OR ', $likes ) . ') ORDER BY ID ASC LIMIT %d';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off migration scan.
		$ids = $wpdb->get_col( $wpdb->prepare( $sql, $params ) );
		// phpcs:enable

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Whether a slug is already used by another post of the same type.
	 *
	 * @param string $slug      Slug.
	 * @param string $post_type Post type.
	 * @return bool
	 */
	public function slug_taken( $slug, $post_type ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off migration check.
		$found = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND post_type = %s AND post_status NOT IN ('auto-draft', 'trash', 'inherit') LIMIT 1",
				(string) $slug,
				(string) $post_type
			)
		);

		return null !== $found && '' !== (string) $found;
	}
}
