<?php
/**
 * Reads and writes translation links in the custom table.
 *
 * @package WakaLang
 */

namespace WakaLang\Translation;

defined( 'ABSPATH' ) || exit;

/**
 * CRUD over `wakalang_translations`.
 *
 * Per-row, not full-table (rows scale with posts x languages). The unique keys
 * `object_unique` and `group_language_unique` are the source of truth; link()
 * pre-checks them and also treats a failed insert/update as a constraint
 * violation (returns null) rather than trusting the read alone.
 *
 * Reads go through the WordPress object cache (group `wakalang_translations`):
 * one entry per object (keyed object_type+object_id, negative lookups cached as
 * a sentinel) and one per group (keyed group_id). Every write purges the entries
 * it touches, so a non-persistent cache stays request-local and a persistent one
 * never serves a stale link (PRODUCT_SPEC §14.4).
 *
 * The table name is interpolated because an identifier cannot be a prepared
 * placeholder — hence the per-query phpcs exemptions below.
 */
class TranslationRepository {

	/**
	 * Object-cache group for translation links.
	 */
	const CACHE_GROUP = 'wakalang_translations';

	/**
	 * Cache key for the request/site-wide existence sentinel.
	 */
	const CACHE_ANY = 'any';

	/** Cross-request map cache used only without a persistent object cache. */
	const MAP_TRANSIENT = 'wakalang_translation_target_map';

	/** Autoloaded generation marker for the transient map. */
	const MAP_GENERATION_OPTION = 'wakalang_translation_map_last_changed';

	/** Maximum decoded JSON payload accepted from the transient (16 MiB). */
	private const MAP_MAX_JSON_BYTES = 16777216;

	/**
	 * Sentinel cached for an object that has no link (distinguishes a known
	 * absence from a cache miss, so negative lookups are not re-queried).
	 */
	private const CACHE_NONE = '__wakalang_none__';

	/**
	 * WordPress database access.
	 *
	 * @var \wpdb
	 */
	private $wpdb;

	/**
	 * Prefixed table name.
	 *
	 * @var string
	 */
	private $table;

	/**
	 * Whether every table row has been loaded into the request object cache.
	 *
	 * @var bool
	 */
	private $full_map_primed = false;

	/**
	 * Generation represented by the hydrated request map.
	 *
	 * @var string
	 */
	private $full_map_generation = '';

	/**
	 * Constructor.
	 *
	 * @param \wpdb  $wpdb  WordPress database access.
	 * @param string $table Prefixed table name (from Database::table()).
	 */
	public function __construct( \wpdb $wpdb, $table ) {
		$this->wpdb  = $wpdb;
		$this->table = (string) $table;
	}

	/**
	 * The link for a given object, or null.
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object id.
	 * @return TranslationLink|null
	 */
	public function find_for_object( $object_type, $object_id ) {
		$object_id = (int) $object_id;

		if ( $object_id < 0 ) {
			return null;
		}

		$links = $this->find_for_objects( $object_type, array( $object_id ) );

		return isset( $links[ $object_id ] ) ? $links[ $object_id ] : null;
	}

	/**
	 * Whether at least one translation link exists.
	 *
	 * This deliberately uses a tiny, cacheable existence probe instead of a
	 * table scan. Fresh installations then skip all URL-resolution work after
	 * one inexpensive query, while link writes invalidate the sentinel.
	 *
	 * @return bool
	 */
	public function has_links() {
		$cached = wp_cache_get( self::CACHE_ANY, self::CACHE_GROUP );
		if ( 'yes' === $cached || 'no' === $cached ) {
			return 'yes' === $cached;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table; name is a trusted constant; cached existence probe.
		$rows = $this->select( "SELECT object_id FROM {$this->table} LIMIT 1" );

		$exists = ! empty( $rows );

		// A missing/broken table returns the same empty result as a genuinely
		// empty one; only cache when the query actually succeeded, so a schema
		// problem (e.g. the table itself is missing) never poisons the cache
		// with a false negative that outlives the problem (issue #446).
		if ( $this->last_query_ok() ) {
			wp_cache_set( self::CACHE_ANY, $exists ? 'yes' : 'no', self::CACHE_GROUP );
		}

		return $exists;
	}

	/**
	 * Hydrate the request cache from a generation-guarded transient map.
	 *
	 * Persistent object-cache installations keep the granular cache. On core's
	 * request-local cache, one transient read replaces repeated indexed object and
	 * group reads during rendering (Issue #719).
	 *
	 * @return void
	 */
	public function prime_request_cache() {
		if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ) {
			return;
		}

		$generation = $this->map_generation();
		if ( $this->full_map_primed && $generation === $this->full_map_generation ) {
			$sentinel = wp_cache_get( self::CACHE_ANY, self::CACHE_GROUP );
			if ( 'yes' === $sentinel || 'no' === $sentinel ) {
				return;
			}
		}

		$payload = get_transient( self::MAP_TRANSIENT );
		$rows    = $this->decode_map( $payload, $generation );
		if ( null === $rows ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table; trusted name; request-map warm-up.
			$rows = $this->select( "SELECT * FROM {$this->table} ORDER BY group_id ASC, language_code ASC" );
			if ( ! $this->last_query_ok() ) {
				return;
			}
			set_transient( self::MAP_TRANSIENT, $this->encode_map( $rows, $generation ), DAY_IN_SECONDS );
		}

		$groups = array();
		foreach ( $rows as $row ) {
			if ( ! isset( $row['object_type'], $row['object_id'], $row['group_id'] ) ) {
				continue;
			}
			wp_cache_set( $this->object_cache_key( (string) $row['object_type'], (int) $row['object_id'] ), $row, self::CACHE_GROUP );
			$groups[ (string) $row['group_id'] ][] = $row;
		}
		foreach ( $groups as $group_id => $group_rows ) {
			wp_cache_set( $this->group_cache_key( $group_id ), $group_rows, self::CACHE_GROUP );
		}

		wp_cache_set( self::CACHE_ANY, empty( $rows ) ? 'no' : 'yes', self::CACHE_GROUP );
		$this->full_map_primed     = true;
		$this->full_map_generation = $generation;
	}

	/**
	 * Encode a transient map compactly enough for large translated catalogs.
	 *
	 * @param array<int,array<string,mixed>> $rows       Raw table rows.
	 * @param string                         $generation Current generation.
	 * @return array<string,string>
	 */
	private function encode_map( array $rows, $generation ) {
		$json     = (string) wp_json_encode( $rows );
		$encoding = 'json';
		$data     = $json;

		if ( function_exists( 'gzcompress' ) ) {
			$compressed = gzcompress( $json, 1 );
			if ( false !== $compressed ) {
				$encoding = 'deflate-json';
				$data     = base64_encode( $compressed );
			}
		}

		return array(
			'generation' => (string) $generation,
			'encoding'   => $encoding,
			'data'       => $data,
		);
	}

	/**
	 * Decode a current-generation transient payload.
	 *
	 * @param mixed  $payload    Stored transient value.
	 * @param string $generation Current generation.
	 * @return array<int,array<string,mixed>>|null
	 */
	private function decode_map( $payload, $generation ) {
		if ( ! is_array( $payload ) || ! isset( $payload['generation'], $payload['encoding'], $payload['data'] ) || $generation !== $payload['generation'] ) {
			return null;
		}

		$data = (string) $payload['data'];
		if ( 'deflate-json' === $payload['encoding'] ) {
			$binary = base64_decode( $data, true );
			$data   = false !== $binary && function_exists( 'gzuncompress' ) ? gzuncompress( $binary, self::MAP_MAX_JSON_BYTES ) : false;
		} elseif ( 'json' !== $payload['encoding'] ) {
			return null;
		}

		if ( ! is_string( $data ) || strlen( $data ) > self::MAP_MAX_JSON_BYTES ) {
			return null;
		}

		$rows = json_decode( $data, true );
		if ( ! is_array( $rows ) ) {
			return null;
		}
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				return null;
			}
		}

		return $rows;
	}

	/**
	 * The links for several objects of the same type, keyed by object id.
	 *
	 * Cache hits are returned directly; cache misses are fetched in one query and
	 * the resulting rows prime the per-object cache entries so later reads do
	 * not re-query. Missing ids are cached as negative lookups.
	 *
	 * @param string $object_type Object type.
	 * @param int[]  $object_ids  Object ids.
	 * @return array<int,TranslationLink>
	 */
	public function find_for_objects( $object_type, array $object_ids ) {
		$object_type = (string) $object_type;
		$ids         = array();

		foreach ( $object_ids as $object_id ) {
			$object_id = (int) $object_id;
			if ( $object_id >= 0 ) {
				$ids[] = $object_id;
			}
		}

		$ids = array_values( array_unique( $ids ) );
		if ( empty( $ids ) ) {
			return array();
		}

		$links            = array();
		$missing          = array();
		$full_map_current = $this->full_map_primed && $this->full_map_generation === $this->map_generation();

		foreach ( $ids as $object_id ) {
			$key    = $this->object_cache_key( $object_type, $object_id );
			$cached = wp_cache_get( $key, self::CACHE_GROUP );

			if ( false !== $cached ) {
				if ( self::CACHE_NONE !== $cached ) {
					$links[ $object_id ] = TranslationLink::from_row( (array) $cached );
				}

				continue;
			}

			if ( $full_map_current ) {
				wp_cache_set( $key, self::CACHE_NONE, self::CACHE_GROUP );
				continue;
			}

			$missing[] = $object_id;
		}

		if ( ! empty( $missing ) ) {
			$placeholders = implode( ', ', array_fill( 0, count( $missing ), '%d' ) );

			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table; name is a trusted constant; cached above.
			$rows = $this->select(
				$this->wpdb->prepare(
					"SELECT * FROM {$this->table} WHERE object_type = %s AND object_id IN ( {$placeholders} ) ORDER BY object_id ASC",
					...array_merge( array( $object_type ), $missing )
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			// A missing/broken table returns the same empty result as a
			// genuinely empty one; only cache when the query actually
			// succeeded, so it never poisons the cache with a false negative
			// that outlives the problem (issue #446).
			$ok         = $this->last_query_ok();
			$rows_by_id = array();

			foreach ( $rows as $row ) {
				if ( ! array_key_exists( 'object_id', $row ) ) {
					continue;
				}

				// phpcs:ignore Generic.Formatting.MultipleStatementAlignment.NotSameWarning -- local alignment inside a small batch loop.
				$row_id    = (int) $row['object_id'];
				$rows_by_id[ $row_id ] = $row;
				if ( $ok ) {
					wp_cache_set( $this->object_cache_key( $object_type, $row_id ), $row, self::CACHE_GROUP );
				}
				$links[ $row_id ] = TranslationLink::from_row( $row );
			}

			if ( $ok ) {
				foreach ( $missing as $object_id ) {
					if ( ! isset( $rows_by_id[ $object_id ] ) ) {
						wp_cache_set( $this->object_cache_key( $object_type, $object_id ), self::CACHE_NONE, self::CACHE_GROUP );
					}
				}
			}
		}

		$ordered = array();
		foreach ( $ids as $object_id ) {
			if ( isset( $links[ $object_id ] ) ) {
				$ordered[ $object_id ] = $links[ $object_id ];
			}
		}

		return $ordered;
	}

	/**
	 * The links for several groups, keyed by group id.
	 *
	 * Mirrors {@see find_for_objects()} at group granularity: cache hits are
	 * returned directly, cache misses are fetched in one `group_id IN (...)`
	 * query, and the result primes each group's cache entry (the same cache
	 * {@see translations_in_group()} reads). Lets a page of Translation Hub rows
	 * load every sibling of every row's group without one query per row.
	 *
	 * @param string[] $group_ids Group ids.
	 * @return array<string,TranslationLink[]>
	 */
	public function find_for_groups( array $group_ids ) {
		$ids = array();
		foreach ( $group_ids as $group_id ) {
			$group_id = (string) $group_id;
			if ( '' !== $group_id ) {
				$ids[] = $group_id;
			}
		}

		$ids = array_values( array_unique( $ids ) );
		if ( empty( $ids ) ) {
			return array();
		}

		$result  = array();
		$missing = array();

		foreach ( $ids as $group_id ) {
			$cached = wp_cache_get( $this->group_cache_key( $group_id ), self::CACHE_GROUP );

			if ( is_array( $cached ) ) {
				$result[ $group_id ] = $this->links_from_rows( $cached );
				continue;
			}

			$missing[] = $group_id;
		}

		if ( ! empty( $missing ) ) {
			$placeholders = implode( ', ', array_fill( 0, count( $missing ), '%s' ) );

			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- custom table; name is a trusted constant; cached below; placeholders are built dynamically (one %s per $missing entry) so the sniff cannot see a literal token.
			$rows = $this->select(
				$this->wpdb->prepare(
					"SELECT * FROM {$this->table} WHERE group_id IN ( {$placeholders} ) ORDER BY group_id ASC, language_code ASC",
					...$missing
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

			// See find_for_objects(): only cache a successful query's result,
			// so a missing/broken table cannot poison the cache (issue #446).
			$ok            = $this->last_query_ok();
			$rows_by_group = array();

			foreach ( $rows as $row ) {
				if ( ! array_key_exists( 'group_id', $row ) ) {
					continue;
				}

				$rows_by_group[ $row['group_id'] ][] = $row;
			}

			foreach ( $missing as $group_id ) {
				$group_rows = isset( $rows_by_group[ $group_id ] ) ? $rows_by_group[ $group_id ] : array();

				if ( $ok ) {
					wp_cache_set( $this->group_cache_key( $group_id ), $group_rows, self::CACHE_GROUP );
				}
				$result[ $group_id ] = $this->links_from_rows( $group_rows );
			}
		}

		$ordered = array();
		foreach ( $ids as $group_id ) {
			if ( isset( $result[ $group_id ] ) && ! empty( $result[ $group_id ] ) ) {
				$ordered[ $group_id ] = $result[ $group_id ];
			}
		}

		return $ordered;
	}

	/**
	 * All links sharing a group id.
	 *
	 * Delegates to {@see find_for_groups()} (issue #433) so the two methods
	 * share one query/cache implementation instead of duplicating it: a lone
	 * `translations_in_group()` call still costs a single query, while a
	 * caller that needs several groups can call `find_for_groups()` directly
	 * to batch them into one `IN (...)` query instead of calling this once per
	 * group.
	 *
	 * @param string $group_id Group id.
	 * @return TranslationLink[]
	 */
	public function translations_in_group( $group_id ) {
		$group_id = (string) $group_id;
		$groups   = $this->find_for_groups( array( $group_id ) );

		return isset( $groups[ $group_id ] ) ? $groups[ $group_id ] : array();
	}

	/**
	 * Every link in the table (maintenance scans only — the Tools screen).
	 *
	 * Full-table scan, uncached: the maintenance screen needs an exhaustive view
	 * and runs rarely, so it deliberately bypasses the per-object/per-group cache
	 * the hot read paths use. Not for front-end requests.
	 *
	 * @return TranslationLink[]
	 */
	public function all_links() {
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table; name is a trusted constant; maintenance-only full scan.
		$rows = $this->wpdb->get_results( "SELECT * FROM {$this->table} ORDER BY id ASC", ARRAY_A );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return $this->links_from_rows( $rows );
	}

	/**
	 * The link occupying a (group, object_type, language) slot, or null.
	 *
	 * Derived from the (cached) group membership, so the unique slot lookup never
	 * issues a query of its own once the group is warm.
	 *
	 * @param string $group_id      Group id.
	 * @param string $object_type   Object type.
	 * @param string $language_code Language code.
	 * @return TranslationLink|null
	 */
	public function find_in_group_by_language( $group_id, $object_type, $language_code ) {
		$object_type   = (string) $object_type;
		$language_code = (string) $language_code;

		foreach ( $this->translations_in_group( $group_id ) as $link ) {
			if ( $link->object_type() === $object_type && $link->language_code() === $language_code ) {
				return $link;
			}
		}

		return null;
	}

	/**
	 * Map raw rows to TranslationLink objects.
	 *
	 * @param array<int,mixed> $rows Database rows.
	 * @return TranslationLink[]
	 */
	private function links_from_rows( array $rows ) {
		$links = array();

		foreach ( $rows as $row ) {
			$links[] = TranslationLink::from_row( (array) $row );
		}

		return $links;
	}

	/**
	 * Link an object to a translation group for a language.
	 *
	 * Inserts a new row, or updates the object's existing row. A new group id is
	 * generated when $group_id is null.
	 *
	 * @param string      $object_type          Object type.
	 * @param int         $object_id            Object id.
	 * @param string      $language_code        Language code.
	 * @param string|null $group_id             Group id, or null for a new group.
	 * @param string|null $object_subtype       Object subtype (post type), or null.
	 * @param string|null $source_language_code Source language, or null.
	 * @return string|null Group id on success, or null on a constraint violation/failure.
	 * @phpstan-impure
	 */
	public function link( $object_type, $object_id, $language_code, $group_id = null, $object_subtype = null, $source_language_code = null ) {
		$object_type = (string) $object_type;
		$object_id   = (int) $object_id;
		$language    = (string) $language_code;
		$group       = ( null === $group_id || '' === $group_id ) ? TranslationLink::new_group_id() : (string) $group_id;
		$subtype     = ( null === $object_subtype || '' === $object_subtype ) ? null : (string) $object_subtype;
		$source      = ( null === $source_language_code || '' === $source_language_code ) ? null : (string) $source_language_code;

		// group_language_unique: another object must not already hold this slot.
		$occupant = $this->find_in_group_by_language( $group, $object_type, $language );
		if ( null !== $occupant && $occupant->object_id() !== $object_id ) {
			return null;
		}

		$now      = current_time( 'mysql', true );
		$existing = $this->find_for_object( $object_type, $object_id );

		$previous_suppression = $this->wpdb->suppress_errors( true );

		if ( null === $existing ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
			$ok = $this->wpdb->insert(
				$this->table,
				array(
					'group_id'             => $group,
					'object_type'          => $object_type,
					'object_subtype'       => $subtype,
					'object_id'            => $object_id,
					'language_code'        => $language,
					'source_language_code' => $source,
					'translation_status'   => 'manual',
					'content_hash'         => null,
					'needs_update'         => 0,
					'needs_update_since'   => null,
					'created_at'           => $now,
					'updated_at'           => $now,
				),
				array( '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s' )
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
			$ok = $this->wpdb->update(
				$this->table,
				array(
					'group_id'             => $group,
					'object_subtype'       => $subtype,
					'language_code'        => $language,
					'source_language_code' => $source,
					'updated_at'           => $now,
				),
				array(
					'object_type' => $object_type,
					'object_id'   => $object_id,
				),
				array( '%s', '%s', '%s', '%s', '%s' ),
				array( '%s', '%d' )
			);
		}

		$this->wpdb->suppress_errors( $previous_suppression );

		if ( false === $ok ) {
			return null;
		}

		$this->forget_object( $object_type, $object_id );
		$this->forget_any();
		$this->forget_group( $group );
		if ( null !== $existing && $existing->group_id() !== $group ) {
			// The object moved out of its previous group; refresh that group too.
			$this->forget_group( $existing->group_id() );
		}

		$this->announce_group( $group );
		$this->invalidate_map_cache();

		return $group;
	}

	/**
	 * Remove an object's link.
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object id.
	 * @return bool
	 */
	public function unlink( $object_type, $object_id ) {
		return $this->delete_for_object( $object_type, $object_id );
	}

	/**
	 * Delete an object's link (used by the post-deletion cascade and unlink()).
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object id.
	 * @return bool
	 */
	public function delete_for_object( $object_type, $object_id ) {
		$existing = $this->find_for_object( (string) $object_type, (int) $object_id );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
		$deleted = $this->wpdb->delete(
			$this->table,
			array(
				'object_type' => (string) $object_type,
				'object_id'   => (int) $object_id,
			),
			array( '%s', '%d' )
		);

		if ( false === $deleted || $deleted < 1 ) {
			return false;
		}

		$this->forget_object( (string) $object_type, (int) $object_id );
		$this->forget_any();

		if ( null !== $existing ) {
			$this->forget_group( $existing->group_id() );
			$this->announce_group( $existing->group_id() );

			/**
			 * Fires after a translation link is removed.
			 *
			 * `$group_id` and `$language_code` are the values the row had
			 * before it was deleted. Does not fire when the delete affected
			 * 0 rows. `wakalang_translation_group_updated` still fires for
			 * the surviving group.
			 *
			 * @since 0.6.24
			 *
			 * @param string $object_type    Object type.
			 * @param int    $object_id      Object id.
			 * @param string $group_id       Group id before the delete.
			 * @param string $language_code  Language code before the delete.
			 */
			do_action(
				'wakalang_translation_unlinked',
				(string) $object_type,
				(int) $object_id,
				$existing->group_id(),
				$existing->language_code()
			);
		}
		$this->invalidate_map_cache();

		return true;
	}

	/**
	 * Store the content hash baseline for an object.
	 *
	 * @param string $object_type  Object type.
	 * @param int    $object_id    Object id.
	 * @param string $content_hash SHA-256 content hash.
	 * @return bool
	 */
	public function update_content_hash( $object_type, $object_id, $content_hash ) {
		$existing = $this->find_for_object( (string) $object_type, (int) $object_id );
		if ( null === $existing ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
		$updated = $this->wpdb->update(
			$this->table,
			array(
				'content_hash' => (string) $content_hash,
				'updated_at'   => current_time( 'mysql', true ),
			),
			array(
				'object_type' => (string) $object_type,
				'object_id'   => (int) $object_id,
			),
			array( '%s', '%s' ),
			array( '%s', '%d' )
		);

		if ( false === $updated ) {
			return false;
		}

		$this->forget_object( (string) $object_type, (int) $object_id );
		$this->forget_group( $existing->group_id() );
		$this->invalidate_map_cache();

		return true;
	}

	/**
	 * Store a backfilled source-language value for an object whose link already
	 * exists (issue #725's `wp wakalang translation backfill-source` and the
	 * Tools "Translation records" consistency check).
	 *
	 * @param string $object_type          Object type.
	 * @param int    $object_id            Object id.
	 * @param string $source_language_code Source language to record.
	 * @return bool
	 */
	public function update_source_language( $object_type, $object_id, $source_language_code ) {
		$existing = $this->find_for_object( (string) $object_type, (int) $object_id );
		if ( null === $existing ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
		$updated = $this->wpdb->update(
			$this->table,
			array(
				'source_language_code' => (string) $source_language_code,
				'updated_at'           => current_time( 'mysql', true ),
			),
			array(
				'object_type' => (string) $object_type,
				'object_id'   => (int) $object_id,
			),
			array( '%s', '%s' ),
			array( '%s', '%d' )
		);

		if ( false === $updated ) {
			return false;
		}

		$this->forget_object( (string) $object_type, (int) $object_id );
		$this->forget_group( $existing->group_id() );
		$this->invalidate_map_cache();

		return true;
	}

	/**
	 * Set the translation-status provenance field ('manual' | 'ai' |
	 * 'ai_reviewed' | 'imported', PRODUCT_SPEC §5.3) on an existing link,
	 * independent of the freshness fields above.
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object id.
	 * @param string $status      New translation-status value.
	 * @return bool
	 */
	public function set_status( $object_type, $object_id, $status ) {
		$existing = $this->find_for_object( (string) $object_type, (int) $object_id );
		if ( null === $existing ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
		$updated = $this->wpdb->update(
			$this->table,
			array(
				'translation_status' => (string) $status,
				'updated_at'         => current_time( 'mysql', true ),
			),
			array(
				'object_type' => (string) $object_type,
				'object_id'   => (int) $object_id,
			),
			array( '%s', '%s' ),
			array( '%s', '%d' )
		);

		if ( false === $updated ) {
			return false;
		}

		$this->forget_object( (string) $object_type, (int) $object_id );
		$this->forget_group( $existing->group_id() );
		$this->invalidate_map_cache();

		return true;
	}

	/**
	 * Mark same-group sibling objects as needing a translation update.
	 *
	 * @param string $group_id         Translation group id.
	 * @param string $object_type      Object type.
	 * @param int    $source_object_id Source object id to exclude.
	 * @return int Number of sibling rows marked.
	 */
	public function mark_group_siblings_needs_update( $group_id, $object_type, $source_object_id ) {
		$count       = 0;
		$object_type = (string) $object_type;
		$source_id   = (int) $source_object_id;
		$now         = current_time( 'mysql', true );

		foreach ( $this->translations_in_group( (string) $group_id ) as $link ) {
			if ( $link->object_type() !== $object_type || $link->object_id() === $source_id ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
			$updated = $this->wpdb->update(
				$this->table,
				array(
					'needs_update'       => 1,
					'needs_update_since' => $now,
					'updated_at'         => $now,
				),
				array(
					'object_type' => $object_type,
					'object_id'   => $link->object_id(),
				),
				array( '%d', '%s', '%s' ),
				array( '%s', '%d' )
			);

			if ( false !== $updated ) {
				++$count;
				$this->forget_object( $object_type, $link->object_id() );
			}
		}

		if ( $count > 0 ) {
			$this->forget_group( (string) $group_id );
			$this->invalidate_map_cache();
		}

		return $count;
	}

	/**
	 * Atomically clear only the confirmed source/link state.
	 *
	 * A joined UPDATE uses current locked rows, closing the gap between the
	 * application's nonce check and a concurrent source save. A later source
	 * save raises its marker after this update; an earlier save fails the guard.
	 *
	 * @param TranslationLink $expected Confirmed stale link.
	 * @param \WP_Post|null   $source Confirmed source post.
	 * @param string          $source_language Source language code.
	 * @param string          $target_type Confirmed live target post type.
	 * @return string Resolved, skipped or failed.
	 */
	public function clear_confirmed_needs_update( TranslationLink $expected, $source, $source_language, $target_type ) {
		if ( null === $source ) {
			return 'skipped';
		}
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- trusted table identifiers only; values are prepared.
		$sql = $this->wpdb->prepare(
			"UPDATE %i t
			INNER JOIN %i s ON s.group_id = t.group_id AND s.object_type = t.object_type AND s.language_code = %s
			INNER JOIN %i p ON p.ID = s.object_id
			INNER JOIN %i target ON target.ID = t.object_id
			SET t.needs_update = 0, t.needs_update_since = NULL, t.updated_at = %s
			WHERE t.id = %d AND t.object_type = 'post' AND t.object_id = %d
			AND t.group_id = %s AND t.language_code = %s AND t.needs_update = 1
			AND t.needs_update_since = %s AND COALESCE(t.content_hash, '') = %s
			AND s.object_id = %d AND BINARY p.post_title = BINARY %s AND BINARY p.post_content = BINARY %s
			AND p.post_modified_gmt = %s AND target.post_status = 'publish' AND target.post_type = %s",
			$this->table,
			$this->table,
			$source_language,
			$this->wpdb->posts,
			$this->wpdb->posts,
			current_time( 'mysql', true ),
			$expected->id(),
			$expected->object_id(),
			$expected->group_id(),
			$expected->language_code(),
			$expected->needs_update_since(),
			(string) $expected->content_hash(),
			$source->ID,
			$source->post_title,
			$source->post_content,
			$source->post_modified_gmt,
			$target_type
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( null === $sql ) {
			return 'failed';
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- prepared above; invalidate caches on success below.
		$updated = $this->wpdb->query( $sql );
		if ( false === $updated ) {
			return 'failed';
		}
		if ( 0 === $updated ) {
			return 'skipped';
		}
		$this->forget_object( 'post', $expected->object_id() );
		$this->forget_group( $expected->group_id() );
		$this->invalidate_map_cache();
		return 'resolved';
	}

	/**
	 * Clear the manual update marker for one object.
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object id.
	 * @return bool
	 */
	public function clear_needs_update( $object_type, $object_id ) {
		$existing = $this->find_for_object( (string) $object_type, (int) $object_id );
		if ( null === $existing ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
		$updated = $this->wpdb->update(
			$this->table,
			array(
				'needs_update'       => 0,
				'needs_update_since' => null,
				'updated_at'         => current_time( 'mysql', true ),
			),
			array(
				'object_type' => (string) $object_type,
				'object_id'   => (int) $object_id,
			),
			array( '%d', '%s', '%s' ),
			array( '%s', '%d' )
		);

		if ( false === $updated ) {
			return false;
		}

		$this->forget_object( (string) $object_type, (int) $object_id );
		$this->forget_group( $existing->group_id() );
		$this->invalidate_map_cache();

		return true;
	}

	/**
	 * Merge one translation group into another.
	 *
	 * Every member of the source group is moved into the target group. The move
	 * is refused as a whole (no partial merge) when the two groups would collide
	 * on the `group_language_unique` slot — i.e. both hold the same
	 * (object_type, language_code) — so no link is silently dropped.
	 *
	 * @param string $source_group_id Group whose members move (emptied on success).
	 * @param string $target_group_id Group that gains the members.
	 * @return bool True when merged (or a no-op same-group call); false on a slot
	 *              collision, an empty source, or a write failure.
	 */
	public function merge_groups( $source_group_id, $target_group_id ) {
		$source = (string) $source_group_id;
		$target = (string) $target_group_id;

		if ( '' === $source || '' === $target ) {
			return false;
		}

		if ( $source === $target ) {
			return true;
		}

		$source_links = $this->translations_in_group( $source );
		if ( empty( $source_links ) ) {
			return false;
		}

		// Refuse the merge if any source member would collide with a target slot.
		$occupied = array();
		foreach ( $this->translations_in_group( $target ) as $link ) {
			$occupied[ $link->object_type() . '|' . $link->language_code() ] = true;
		}
		foreach ( $source_links as $link ) {
			if ( isset( $occupied[ $link->object_type() . '|' . $link->language_code() ] ) ) {
				return false;
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
		$moved = $this->wpdb->update(
			$this->table,
			array(
				'group_id'   => $target,
				'updated_at' => current_time( 'mysql', true ),
			),
			array( 'group_id' => $source ),
			array( '%s', '%s' ),
			array( '%s' )
		);

		if ( false === $moved ) {
			return false;
		}

		$this->forget_group( $source );
		$this->forget_group( $target );
		foreach ( $source_links as $link ) {
			$this->forget_object( $link->object_type(), $link->object_id() );
		}

		$this->announce_group( $target );
		$this->invalidate_map_cache();

		return true;
	}

	/**
	 * Fire the group-updated action with the group's current member object ids.
	 *
	 * @param string $group_id Group id.
	 * @return void
	 */
	private function announce_group( $group_id ) {
		// Skip the member lookup entirely when nothing is listening.
		if ( ! has_action( 'wakalang_translation_group_updated' ) ) {
			return;
		}

		$object_ids = array_map(
			static function ( TranslationLink $link ) {
				return $link->object_id();
			},
			$this->translations_in_group( $group_id )
		);

		/**
		 * Fires when a translation group's membership changes.
		 *
		 * @since 0.1.0
		 *
		 * @param string $group_id   Group id.
		 * @param int[]  $object_ids Object ids currently in the group.
		 */
		do_action( 'wakalang_translation_group_updated', $group_id, $object_ids );
	}

	/**
	 * Cache key for an object's link.
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object id.
	 * @return string
	 */
	private function object_cache_key( $object_type, $object_id ) {
		return 'object:' . $object_type . ':' . (int) $object_id;
	}

	/**
	 * Cache key for a group's membership.
	 *
	 * @param string $group_id Group id.
	 * @return string
	 */
	private function group_cache_key( $group_id ) {
		return 'group:' . $group_id;
	}

	/**
	 * Drop the cached link for an object.
	 *
	 * @param string $object_type Object type.
	 * @param int    $object_id   Object id.
	 * @return void
	 */
	private function forget_object( $object_type, $object_id ) {
		wp_cache_delete( $this->object_cache_key( $object_type, $object_id ), self::CACHE_GROUP );
	}

	/**
	 * Drop the cached membership for a group.
	 *
	 * @param string $group_id Group id.
	 * @return void
	 */
	private function forget_group( $group_id ) {
		wp_cache_delete( $this->group_cache_key( $group_id ), self::CACHE_GROUP );
	}

	/**
	 * Drop the cached table-existence sentinel after membership changes.
	 *
	 * @return void
	 */
	private function forget_any() {
		wp_cache_delete( self::CACHE_ANY, self::CACHE_GROUP );
	}

	/**
	 * Invalidate the non-persistent-cache fallback map after a successful write.
	 *
	 * @return void
	 */
	private function invalidate_map_cache() {
		update_option( self::MAP_GENERATION_OPTION, $this->new_generation(), true );
		delete_transient( self::MAP_TRANSIENT );
		$this->full_map_primed     = false;
		$this->full_map_generation = '';
	}

	/**
	 * Current persistent generation, with zero as the read-only empty-site seed.
	 *
	 * @return string
	 */
	private function map_generation() {
		$generation = (string) get_option( self::MAP_GENERATION_OPTION, '0' );

		return '' !== $generation ? $generation : '0';
	}

	/**
	 * A generation that remains unique for writes in the same microsecond.
	 *
	 * @return string
	 */
	private function new_generation() {
		return sprintf( '%.6F-%s', microtime( true ), wp_generate_uuid4() );
	}

	/**
	 * Run a read query with wpdb error output suppressed, returning its rows
	 * (or an empty array on failure).
	 *
	 * Shared by every read method below, all of which otherwise repeated the
	 * same suppress/query/unsuppress sequence around their own query. Callers
	 * must check {@see last_query_ok()} afterwards to tell a genuinely empty
	 * result apart from a failed one (issue #446) before caching it.
	 *
	 * @param string $query Fully-built SQL SELECT (already prepare()d if needed).
	 * @return array<int,array<string,mixed>>
	 */
	private function select( $query ) {
		$this->wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- custom table; $query is built (and prepare()d/escaped where needed) by each caller.
		$rows = $this->wpdb->get_results( $query, ARRAY_A );
		$this->wpdb->suppress_errors( false );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Whether the most recently issued query succeeded.
	 *
	 * A missing/broken table (e.g. issue #446) returns the same empty result
	 * as a table with no matching rows, so every read method must check this
	 * before caching a negative/empty result — otherwise a schema problem
	 * would poison the object cache with a false answer that outlives the
	 * problem itself, even after the table is restored.
	 *
	 * @return bool
	 */
	private function last_query_ok() {
		return '' === (string) $this->wpdb->last_error;
	}
}
