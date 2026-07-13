<?php
/**
 * Translation-coverage report: source posts with no target-language version.
 *
 * @package WakaLang
 */

namespace WakaLang\Translation;

use WakaLang\Language\LanguageRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Counts and lists the published, default-language posts that still have no
 * sibling in a given target language — the "what is left to translate" view for
 * the Tools screen (PRODUCT_SPEC §9.6 / §2.2).
 *
 * ## Source basis
 * Coverage is measured against the **default language** as the source. A post is
 * "untranslated into T" when it is a published, default-language post whose
 * translation group has no member in language T. Counting only the default
 * language as the source avoids double-counting on multi-language sites (a group
 * with several non-default versions but no T version is reported once, via its
 * default-language member) and mirrors the manual-translation workflow: author in
 * the default language, then translate outward.
 *
 * ## Anti-join idiom (the technique from {@see LanguageQueryClauses}, re-derived)
 * This owns a distinct SQL shape — it is not a consumer of LanguageQueryClauses,
 * which is object-id-keyed (posts-archive membership); coverage is group-keyed
 * (sibling existence). The "no target sibling" test is a group-keyed anti-join:
 * LEFT JOIN the target
 * version onto the source row's `group_id` and keep rows where the joined PK is
 * NULL. `group_language_unique (group_id, language_code, object_type)` guarantees
 * at most one target row per group, so the LEFT JOIN contributes 0 or 1 row and
 * never multiplies the result set — COUNT and LIMIT/OFFSET stay exact.
 *
 * ## COUNT vs. enumeration are separated
 * {@see count_query()} and {@see list_query()} share one FROM/JOIN/WHERE core so
 * the listed rows are exactly the counted rows. The Tools summary runs only the
 * cheap COUNT per language; the heavy row enumeration runs once, paged, and only
 * when an admin drills into a single language — so the admin screen never walks
 * the whole posts table unbounded.
 *
 * Table/posts names are interpolated because an identifier cannot be a prepared
 * placeholder; every language value goes through prepare(), and post-type slugs
 * (trusted, WP-registered) through esc_sql().
 */
class CoverageReport {

	/**
	 * SQL alias for the source (default-language) translation row.
	 */
	const ALIAS_SOURCE = 'wakalang_src';

	/**
	 * SQL alias for the anti-joined target-language sibling.
	 */
	const ALIAS_TARGET = 'wakalang_tgt';

	/**
	 * Object type this report covers. Posts, pages and CPTs all use 'post'.
	 */
	const OBJECT_TYPE = 'post';

	/**
	 * Default page size for the drill-down enumeration.
	 */
	const PER_PAGE = 50;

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
	 * Language registry (default code + code validation + enabled set).
	 *
	 * @var LanguageRepository
	 */
	private $languages;

	/**
	 * Memoised quoted IN-list of public post types (stable within a request).
	 *
	 * @var string|null
	 */
	private $post_types_in;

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
	 * The COUNT(*) query for posts untranslated into the target language.
	 *
	 * Returns '' when the target is empty, unknown, or the default language (the
	 * source can never lack itself) — callers treat '' as "no work to report".
	 *
	 * @param string $target_language Target language code.
	 * @return string Prepared SQL, or '' when the target is unusable.
	 */
	public function count_query( $target_language ) {
		$core = $this->from_join_where( $target_language );

		return '' === $core ? '' : 'SELECT COUNT(*) ' . $core;
	}

	/**
	 * The paged enumeration of posts untranslated into the target language.
	 *
	 * Shares {@see count_query()}'s FROM/JOIN/WHERE core, adding a deterministic
	 * order and a bounded LIMIT/OFFSET window. $limit/$offset are coerced to
	 * non-negative integers, so a tampered paging value can never reach the SQL.
	 *
	 * @param string $target_language Target language code.
	 * @param int    $limit           Page size.
	 * @param int    $offset          Row offset.
	 * @return string Prepared SQL, or '' when the target is unusable.
	 */
	public function list_query( $target_language, $limit, $offset ) {
		$core = $this->from_join_where( $target_language );

		if ( '' === $core ) {
			return '';
		}

		$window = $this->wpdb->prepare( ' LIMIT %d OFFSET %d', max( 0, (int) $limit ), max( 0, (int) $offset ) );

		return 'SELECT p.ID, p.post_title ' . $core . ' ORDER BY p.post_date DESC, p.ID DESC' . $window;
	}

	/**
	 * The number of posts untranslated into the target language.
	 *
	 * @param string $target_language Target language code.
	 * @return int
	 */
	public function count_for( $target_language ) {
		$sql = $this->count_query( $target_language );

		if ( '' === $sql ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- custom table; query prepared inside count_query(); maintenance-only report.
		return (int) $this->wpdb->get_var( $sql );
	}

	/**
	 * The number of translated posts marked as needing an update.
	 *
	 * @param string $target_language Target language code.
	 * @return int
	 */
	public function count_needs_update_for( $target_language ) {
		$sql = $this->needs_update_query( $target_language, true, self::PER_PAGE, 0 );

		if ( '' === $sql ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- custom table; query prepared inside needs_update_query(); maintenance-only report.
		return (int) $this->wpdb->get_var( $sql );
	}

	/**
	 * A page of posts untranslated into the target language.
	 *
	 * @param string $target_language Target language code.
	 * @param int    $limit           Page size.
	 * @param int    $offset          Row offset.
	 * @return array<int,array<string,mixed>> Rows of { ID, post_title }.
	 */
	public function list_for( $target_language, $limit, $offset ) {
		$sql = $this->list_query( $target_language, $limit, $offset );

		if ( '' === $sql ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- custom table; query prepared inside list_query(); maintenance-only report.
		$rows = $this->wpdb->get_results( $sql, ARRAY_A );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * A page of translated posts marked as needing an update.
	 *
	 * @param string $target_language Target language code.
	 * @param int    $limit           Page size.
	 * @param int    $offset          Row offset.
	 * @return array<int,array<string,mixed>> Rows of { ID, post_title }.
	 */
	public function list_needs_update_for( $target_language, $limit, $offset ) {
		$sql = $this->needs_update_query( $target_language, false, $limit, $offset );

		if ( '' === $sql ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- custom table; query prepared inside needs_update_query(); maintenance-only report.
		$rows = $this->wpdb->get_results( $sql, ARRAY_A );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Untranslated counts for every enabled, non-default language.
	 *
	 * @return array<int,array{language:\WakaLang\Language\Language,count:int,needs_update_count:int}>
	 */
	public function summary() {
		$default = $this->languages->default_code();
		$summary = array();

		foreach ( $this->languages->enabled() as $language ) {
			if ( $language->code() === $default ) {
				continue;
			}

			$summary[] = array(
				'language'           => $language,
				'count'              => $this->count_for( $language->code() ),
				'needs_update_count' => $this->count_needs_update_for( $language->code() ),
			);
		}

		return $summary;
	}

	/**
	 * SQL for the "needs update" count/list.
	 *
	 * @param string $target_language Target language code.
	 * @param bool   $count           Whether to return COUNT(*) instead of rows.
	 * @param int    $limit           Page size.
	 * @param int    $offset          Row offset.
	 * @return string Prepared SQL, or '' when unusable.
	 */
	private function needs_update_query( $target_language, $count, $limit, $offset ) {
		$target = (string) $target_language;

		if ( '' === $target || $target === $this->languages->default_code() || ! $this->languages->is_valid_code( $target ) ) {
			return '';
		}

		$posts   = (string) $this->wpdb->posts;
		$type    = self::OBJECT_TYPE;
		$type_in = $this->public_post_types_in();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- identifiers are trusted; language value is prepared below.
		$core = "FROM {$posts} p"
			. " INNER JOIN {$this->table} tr ON ( tr.object_id = p.ID AND tr.object_type = '{$type}' )"
			. " WHERE p.post_status = 'publish' AND p.post_type IN ( {$type_in} )"
			. ' AND tr.language_code = %s AND tr.needs_update = 1';
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared here; only identifiers were interpolated above.
		$core = $this->wpdb->prepare( $core, $target );

		if ( $count ) {
			return 'SELECT COUNT(*) ' . $core;
		}

		$window = $this->wpdb->prepare( ' LIMIT %d OFFSET %d', max( 0, (int) $limit ), max( 0, (int) $offset ) );

		return 'SELECT p.ID, p.post_title ' . $core . ' ORDER BY tr.needs_update_since DESC, p.ID DESC' . $window;
	}

	/**
	 * The shared FROM/JOIN/WHERE core for both the count and the enumeration.
	 *
	 * @param string $target_language Target language code.
	 * @return string Prepared SQL beginning with 'FROM ', or '' when unusable.
	 */
	private function from_join_where( $target_language ) {
		$target  = (string) $target_language;
		$default = $this->languages->default_code();

		if ( '' === $target || $target === $default || ! $this->languages->is_valid_code( $target ) ) {
			return '';
		}

		$posts   = (string) $this->wpdb->posts;
		$src     = self::ALIAS_SOURCE;
		$tgt     = self::ALIAS_TARGET;
		$type    = self::OBJECT_TYPE;
		$type_in = $this->public_post_types_in();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- identifiers (table/posts names, fixed object_type, escaped post-type list) are trusted; language values are prepared below.
		$sql = "FROM {$posts} p"
			. " INNER JOIN {$this->table} {$src} ON ( {$src}.object_id = p.ID AND {$src}.object_type = '{$type}' )"
			. " LEFT JOIN {$this->table} {$tgt} ON ( {$tgt}.group_id = {$src}.group_id AND {$tgt}.object_type = '{$type}' AND {$tgt}.language_code = %s )"
			. " WHERE p.post_status = 'publish' AND p.post_type IN ( {$type_in} )"
			. " AND {$src}.language_code = %s AND {$tgt}.id IS NULL";
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// Placeholders in source order: target sibling language, then source language.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared here; only identifiers were interpolated above.
		return $this->wpdb->prepare( $sql, $target, $default );
	}

	/**
	 * Comma-separated, quoted list of public post types for the IN clause.
	 *
	 * Attachments are excluded (media has no language version to translate). Falls
	 * back to post+page so the report is never an empty IN list.
	 *
	 * @return string
	 */
	private function public_post_types_in() {
		if ( null !== $this->post_types_in ) {
			return $this->post_types_in;
		}

		$types = get_post_types( array( 'public' => true ), 'names' );
		unset( $types['attachment'] );

		if ( empty( $types ) ) {
			$types = array( 'post', 'page' );
		}

		$quoted = array();
		foreach ( $types as $name ) {
			$quoted[] = "'" . esc_sql( (string) $name ) . "'";
		}

		$this->post_types_in = implode( ', ', $quoted );

		return $this->post_types_in;
	}
}
