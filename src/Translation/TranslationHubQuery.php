<?php
/**
 * Translation Hub matrix row query: one page of content, across post types.
 *
 * @package WakaLang
 */

namespace WakaLang\Translation;

use WakaLang\Infrastructure\TranslatablePostTypes;
use WakaLang\Language\LanguageRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Counts and lists the rows the Translation Hub table shows: one row per piece
 * of content, anchored on its default-language member.
 *
 * ## Anchor basis
 * A post anchors a row when it is already linked with the site's default
 * language — the same source-basis scope {@see CoverageReport} uses
 * (PRODUCT_SPEC §2.1: default language is the source of truth for the manual-
 * translation workflow). Content not yet linked to any language is a Setup
 * Wizard / Tools-screen concern (`DefaultLanguageAssignmentService`), not this
 * matrix; the Hub shows what is already on the map and how translated it is.
 *
 * ## status filter requires a language
 * "untranslated / draft / published / needs_update" is a per-language-column
 * concept — a row's own language and its translated siblings can each be in a
 * different state. So `status` only takes effect together with a `language`;
 * without one it is silently ignored (the caller UI disables the status
 * control until a language is chosen). Filtering "language" alone narrows
 * nothing at the SQL level — every enabled language is always a column of
 * every row — it only pairs with `status`.
 *
 * ## COUNT vs. enumeration
 * {@see count_query()} and {@see list_query()} share one FROM/JOIN/WHERE core
 * (the {@see CoverageReport} idiom) so the listed rows are exactly the counted
 * rows and pagination never drifts from the total.
 *
 * ## Default order and index usage
 * {@see DEFAULT_ORDERBY} resolves the unsorted default view to `p.ID`, which
 * scales far better than the prior `post_modified_gmt` default (issue #435).
 * {@see list_query()} pins this to a `p`-driven join with `STRAIGHT_JOIN`
 * rather than leaving it to the optimiser: MariaDB's own join-order choice
 * for the same SQL differs by version (observed: 10.11 already drives from
 * `p`; 11 prefers the translations table's `language_code` index instead,
 * which cannot satisfy `p.ID` order and therefore filesorts — the failure
 * {@see \WakaLang\Tests\Integration\TranslationHubQueryTest::test_default_order_avoids_a_filesort()}
 * catches). Forcing the `p`-driven plan is still a real trade-off, not a free
 * win: a site with very few default-language-linked rows relative to
 * `wp_posts` (or a narrowing `status`/`language` filter) pays for a scan of
 * `wp_posts` by primary key up to the LIMIT rather than the cheap indexed
 * anti-join `status`/`language` filtering otherwise gets — worth reassessing
 * if a future profiling pass on a real large, sparsely-linked site finds it
 * wanting. `count_query()` is unaffected (no `ORDER BY`, so no filesort risk),
 * and an explicit `?orderby=` choice ({@see SORTABLE_COLUMNS}) is unaffected
 * too (already documented as accepting a filesort).
 */
class TranslationHubQuery {

	/**
	 * SQL alias for the row anchor's own translation link.
	 */
	const ALIAS_OWN = 'wakalang_hub_own';

	/**
	 * SQL alias for the target-language sibling link (status filtering only).
	 */
	const ALIAS_TARGET = 'wakalang_hub_tgt';

	/**
	 * SQL alias for the target-language sibling's post row.
	 */
	const ALIAS_TARGET_POST = 'wakalang_hub_tgt_post';

	/**
	 * Object type this query covers. Posts, pages and CPTs all use 'post'.
	 */
	const OBJECT_TYPE = 'post';

	/**
	 * Recognised status filter values.
	 */
	const STATUSES = array( 'untranslated', 'draft', 'published', 'needs_update' );

	/**
	 * Sortable `orderby` values, mapped to their (unambiguous, already-aliased)
	 * SQL column. An allowlist, not an escaped passthrough, so a crafted
	 * `orderby` value can never reach the query.
	 */
	const SORTABLE_COLUMNS = array(
		'title'   => 'p.post_title',
		'updated' => 'p.post_modified_gmt',
	);

	/**
	 * `orderby` value meaning "no explicit sort requested" — an empty string,
	 * deliberately not a {@see SORTABLE_COLUMNS} key. {@see order_by_clause()}
	 * resolves this to `p.ID` (issue #435): `wp_posts` carries no index on
	 * `post_modified_gmt` or `post_title`, so both {@see SORTABLE_COLUMNS}
	 * columns need a filesort regardless of scale — acceptable for an explicit,
	 * infrequent `?orderby=` choice, not for the page every Hub visit loads by
	 * default. `p.ID` avoids that filesort because {@see list_query()} pins the
	 * join order to `p` first with `STRAIGHT_JOIN` whenever this default is in
	 * effect — confirmed via `EXPLAIN` in
	 * {@see \WakaLang\Tests\Integration\TranslationHubQueryTest::test_default_order_avoids_a_filesort()}.
	 * Both `SORTABLE_COLUMNS` columns remain explicitly choosable via `?orderby=`;
	 * only the unsorted default view changes. Keeping this out of
	 * `SORTABLE_COLUMNS` also keeps the Hub's "Content"/"Updated" column headers
	 * from claiming to be the active sort on a page that was never actually
	 * sorted by either.
	 */
	const DEFAULT_ORDERBY = '';
	const DEFAULT_ORDER   = 'DESC';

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
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $languages;

	/**
	 * Translatable post type resolver.
	 *
	 * @var TranslatablePostTypes
	 */
	private $post_types;

	/**
	 * Constructor.
	 *
	 * @param \wpdb                 $wpdb       WordPress database access.
	 * @param string                $table      Prefixed table name (from Database::table()).
	 * @param LanguageRepository    $languages  Language registry.
	 * @param TranslatablePostTypes $post_types Translatable post type resolver.
	 */
	public function __construct( \wpdb $wpdb, $table, LanguageRepository $languages, TranslatablePostTypes $post_types ) {
		$this->wpdb       = $wpdb;
		$this->table      = (string) $table;
		$this->languages  = $languages;
		$this->post_types = $post_types;
	}

	/**
	 * The COUNT(*) query for the current filters.
	 *
	 * @param array<string,mixed> $filters { post_type?, language?, status?, search?, updated_since?, updated_until? }.
	 * @return string Prepared SQL, or '' when there is nothing translatable to count.
	 */
	public function count_query( array $filters ) {
		$core = $this->from_join_where( $filters );

		return '' === $core ? '' : 'SELECT COUNT(*) ' . $core;
	}

	/**
	 * The paged row enumeration for the current filters.
	 *
	 * Shares {@see count_query()}'s FROM/JOIN/WHERE core. $limit/$offset are
	 * coerced to non-negative integers, so a tampered paging value can never
	 * reach the SQL.
	 *
	 * @param array<string,mixed> $filters Same shape as {@see count_query()}.
	 * @param int                 $limit  Page size.
	 * @param int                 $offset Row offset.
	 * @return string Prepared SQL, or '' when there is nothing translatable to list.
	 */
	public function list_query( array $filters, $limit, $offset ) {
		$core = $this->from_join_where( $filters );

		if ( '' === $core ) {
			return '';
		}

		$window   = $this->wpdb->prepare( ' LIMIT %d OFFSET %d', max( 0, (int) $limit ), max( 0, (int) $offset ) );
		$own      = self::ALIAS_OWN;
		$order_by = $this->order_by_clause( $filters );
		// The unsorted default view (order by p.ID) needs the join driven from
		// `p` — see is_default_orderby() — deterministically, not merely
		// hoped for from the optimiser (fix after issue #435: MariaDB 11's
		// planner favours driving from the translations table's own
		// `language_code` index instead, which is ineligible for `p.ID` order
		// and therefore filesorts; MariaDB 10.11 already picks the `p`-driven
		// plan unaided). `STRAIGHT_JOIN` only fixes the join order for `p` vs.
		// the two tables written after it in from_join_where(); it does not
		// change which index either side uses.
		$straight = $this->is_default_orderby( $filters ) ? 'STRAIGHT_JOIN ' : '';

		return "SELECT {$straight}p.ID, p.post_title, p.post_type, p.post_status, p.post_modified_gmt, {$own}.group_id AS wakalang_group_id "
			. $core . " ORDER BY {$order_by}" . $window;
	}

	/**
	 * Whether the current request is the unsorted default view — `orderby` is
	 * absent or not a recognised {@see SORTABLE_COLUMNS} key, so
	 * {@see order_by_clause()} resolves to `p.ID` alone.
	 *
	 * @param array<string,mixed> $filters Same shape as {@see count_query()}, plus optional `orderby`.
	 * @return bool
	 */
	private function is_default_orderby( array $filters ) {
		$requested = isset( $filters['orderby'] ) ? sanitize_key( (string) $filters['orderby'] ) : '';

		return ! isset( self::SORTABLE_COLUMNS[ $requested ] );
	}

	/**
	 * The `ORDER BY` fragment for the current sort request, with `p.ID` as a
	 * stable tiebreaker in the same direction — an allowlisted column
	 * ({@see SORTABLE_COLUMNS}), never the raw `orderby` value. Absent or
	 * unrecognised `orderby` falls back to `p.ID` alone (see
	 * {@see DEFAULT_ORDERBY}), not a {@see SORTABLE_COLUMNS} column — the
	 * unsorted default view must resolve through an index.
	 *
	 * @param array<string,mixed> $filters Same shape as {@see count_query()}, plus optional `orderby`/`order`.
	 * @return string
	 */
	private function order_by_clause( array $filters ) {
		$requested = isset( $filters['orderby'] ) ? sanitize_key( (string) $filters['orderby'] ) : '';

		$requested_order = isset( $filters['order'] ) ? strtoupper( sanitize_key( (string) $filters['order'] ) ) : '';
		$order           = in_array( $requested_order, array( 'ASC', 'DESC' ), true ) ? $requested_order : self::DEFAULT_ORDER;

		if ( ! isset( self::SORTABLE_COLUMNS[ $requested ] ) ) {
			return "p.ID {$order}";
		}

		return self::SORTABLE_COLUMNS[ $requested ] . " {$order}, p.ID {$order}";
	}

	/**
	 * The number of rows matching the current filters.
	 *
	 * @param array<string,mixed> $filters Same shape as {@see count_query()}.
	 * @return int
	 */
	public function count( array $filters ) {
		$sql = $this->count_query( $filters );

		if ( '' === $sql ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- custom table; query prepared inside count_query().
		return (int) $this->wpdb->get_var( $sql );
	}

	/**
	 * A page of rows matching the current filters.
	 *
	 * @param array<string,mixed> $filters Same shape as {@see count_query()}.
	 * @param int                 $limit  Page size.
	 * @param int                 $offset Row offset.
	 * @return array<int,array<string,mixed>> Rows of { ID, post_title, post_type, post_status, post_modified_gmt, wakalang_group_id }.
	 */
	public function list( array $filters, $limit, $offset ) {
		$sql = $this->list_query( $filters, $limit, $offset );

		if ( '' === $sql ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- custom table; query prepared inside list_query().
		$rows = $this->wpdb->get_results( $sql, ARRAY_A );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Check for published assignment candidates without loading the backlog.
	 *
	 * Only administrators can use the assignment screen or inspect its backlog.
	 *
	 * @return bool
	 */
	public function has_unassigned_content() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return false;
		}
		$types = $this->post_types_in( array() );
		if ( '' === $types ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- trusted table names and escaped post type allow-list; existence probe only.
		return (bool) $this->wpdb->get_var( "SELECT 1 FROM {$this->wpdb->posts} p WHERE p.post_type IN ( {$types} ) AND p.post_status = 'publish' AND NOT EXISTS ( SELECT 1 FROM {$this->table} t WHERE t.object_id = p.ID AND t.object_type = 'post' ) LIMIT 1" );
	}

	/**
	 * The shared FROM/JOIN/WHERE core for both the count and the enumeration.
	 *
	 * @param array<string,mixed> $filters Same shape as {@see count_query()}.
	 * @return string Prepared SQL beginning with 'FROM ', or '' when unusable.
	 */
	private function from_join_where( array $filters ) {
		$types_in = $this->post_types_in( $filters );

		if ( '' === $types_in ) {
			return '';
		}

		$default = $this->languages->default_code();
		$posts   = (string) $this->wpdb->posts;
		$own     = self::ALIAS_OWN;
		$type    = self::OBJECT_TYPE;

		$language       = isset( $filters['language'] ) ? sanitize_key( (string) $filters['language'] ) : '';
		$status         = isset( $filters['status'] ) ? sanitize_key( (string) $filters['status'] ) : '';
		$apply_status   = '' !== $language && $this->languages->is_valid_code( $language )
			&& '' !== $status && in_array( $status, self::STATUSES, true );
		$is_non_default = $apply_status && $language !== $default;

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- identifiers (table/posts names, fixed object_type, escaped post-type list, sanitized status branch) are trusted; values are prepared below.
		$sql  = "FROM {$posts} p INNER JOIN {$this->table} {$own} ON ( {$own}.object_id = p.ID AND {$own}.object_type = '{$type}' )";
		$args = array();

		if ( $is_non_default ) {
			$tgt      = self::ALIAS_TARGET;
			$tgt_post = self::ALIAS_TARGET_POST;

			$sql   .= " LEFT JOIN {$this->table} {$tgt} ON ( {$tgt}.group_id = {$own}.group_id AND {$tgt}.object_type = '{$type}' AND {$tgt}.language_code = %s )"
				. " LEFT JOIN {$posts} {$tgt_post} ON ( {$tgt_post}.ID = {$tgt}.object_id )";
			$args[] = $language;
		}

		$where  = array(
			"p.post_type IN ( {$types_in} )",
			"p.post_status IN ( 'publish', 'draft', 'pending', 'future', 'private' )",
			"{$own}.language_code = %s",
		);
		$args[] = $default;

		if ( $apply_status ) {
			$where[] = $this->status_clause( $status, $is_non_default );
		}

		// A private row is visible only to its author or a user who can see other
		// users' private content — otherwise it is hidden outright (title included),
		// not merely blocked from editing.
		if ( ! current_user_can( 'read_private_posts' ) ) {
			$where[] = "( p.post_status != 'private' OR p.post_author = %d )";
			$args[]  = get_current_user_id();
		}
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$search = isset( $filters['search'] ) ? trim( (string) $filters['search'] ) : '';
		if ( '' !== $search ) {
			$where[] = 'p.post_title LIKE %s';
			$args[]  = '%' . $this->wpdb->esc_like( $search ) . '%';
		}

		$since = isset( $filters['updated_since'] ) ? trim( (string) $filters['updated_since'] ) : '';
		if ( '' !== $since ) {
			$where[] = 'p.post_modified_gmt >= %s';
			$args[]  = $since . ' 00:00:00';
		}

		$until = isset( $filters['updated_until'] ) ? trim( (string) $filters['updated_until'] ) : '';
		if ( '' !== $until ) {
			$where[] = 'p.post_modified_gmt <= %s';
			$args[]  = $until . ' 23:59:59';
		}

		$sql .= ' WHERE ' . implode( ' AND ', $where );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared here; only identifiers were interpolated above.
		return $this->wpdb->prepare( $sql, ...$args );
	}

	/**
	 * WHERE fragment for a status filter, against either the target-language
	 * sibling or the row's own (default-language) post.
	 *
	 * The default-language column is always "present" (it anchors the row) —
	 * unlike a target sibling, its link cannot be absent — so 'untranslated'
	 * for the default language is unconditionally false, and its 'published'/
	 * 'draft' branches skip the sibling's `id IS NOT NULL` guard a target needs.
	 *
	 * @param string $status         One of self::STATUSES.
	 * @param bool   $is_non_default Whether the filtered language is a target sibling (true) or the row's own default-language post (false).
	 * @return string
	 */
	private function status_clause( $status, $is_non_default ) {
		$link_alias         = $is_non_default ? self::ALIAS_TARGET : self::ALIAS_OWN;
		$post_status_column = $is_non_default ? self::ALIAS_TARGET_POST . '.post_status' : 'p.post_status';

		switch ( $status ) {
			case 'published':
				return $is_non_default
					? "{$link_alias}.id IS NOT NULL AND {$post_status_column} = 'publish'"
					: "{$post_status_column} = 'publish'";
			case 'draft':
				return $is_non_default
					? "{$link_alias}.id IS NOT NULL AND {$post_status_column} != 'publish'"
					: "{$post_status_column} != 'publish'";
			case 'needs_update':
				return "{$link_alias}.needs_update = 1";
			default: // untranslated.
				return $is_non_default ? "{$link_alias}.id IS NULL" : '1 = 0';
		}
	}

	/**
	 * Comma-separated, quoted post-type IN list for the current filter.
	 *
	 * @param array<string,mixed> $filters Same shape as {@see count_query()}.
	 * @return string
	 */
	private function post_types_in( array $filters ) {
		$all       = $this->post_types->all();
		$requested = isset( $filters['post_type'] ) ? sanitize_key( (string) $filters['post_type'] ) : '';
		$types     = ( '' !== $requested && in_array( $requested, $all, true ) ) ? array( $requested ) : $all;

		if ( empty( $types ) ) {
			return '';
		}

		$quoted = array();
		foreach ( $types as $name ) {
			$quoted[] = "'" . esc_sql( (string) $name ) . "'";
		}

		return implode( ', ', $quoted );
	}
}
