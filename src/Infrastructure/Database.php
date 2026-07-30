<?php
/**
 * Custom-table schema management for translation links.
 *
 * @package WakaLang
 */

namespace WakaLang\Infrastructure;

defined( 'ABSPATH' ) || exit;

/**
 * Creates, migrates and drops the `wakalang_translations` table.
 *
 * Per-site only (`$wpdb->prefix`); WakaLang does not support multisite network
 * configurations (PRODUCT_SPEC §2.5), so install/uninstall act on the current
 * site and never fatal on a multisite install. Additive schema changes use
 * dbDelta; destructive changes belong in the version-keyed steps below.
 */
class Database {

	/**
	 * Unprefixed table base name.
	 */
	const TABLE = 'wakalang_translations';

	/**
	 * The prefixed table name for the current site.
	 *
	 * @param \wpdb $wpdb WordPress database access.
	 * @return string
	 */
	public static function table( \wpdb $wpdb ) {
		return $wpdb->prefix . self::TABLE;
	}

	/**
	 * Create (or update) the table and stamp the DB version.
	 *
	 * The version is stamped only after the table is confirmed to exist, so a
	 * failed CREATE (e.g. missing privileges) does not lock maybe_upgrade() out
	 * of retrying. On failure the triggering database error is recorded
	 * (issue #446) instead of being silently discarded, so
	 * {@see \WakaLang\Admin\TableInstallNotice} and the Multilingual Doctor's
	 * {@see \WakaLang\Diagnostics\Checks\TableExistenceCheck} can explain why.
	 * The error is read right after dbDelta() — the exists() probe below issues
	 * its own (successful) query, which would otherwise overwrite it.
	 *
	 * @return void
	 */
	public static function install() {
		global $wpdb;

		$table   = self::table( $wpdb );
		$collate = $wpdb->get_charset_collate();

		$options = new Options();

		if ( self::install_schema( $table, $collate ) ) {
			$options->update_db_version( WAKALANG_DB_VERSION );
			$options->clear_table_install_error();
		}
	}

	/**
	 * Run install() when the stored DB version is behind the code, or when the
	 * table itself is missing.
	 *
	 * The table-existence check (issue #446) closes the one real repair path
	 * this method offers: without it, a table dropped after a successful
	 * install (whose version stamp still matches) is never retried here, since
	 * the version check alone never trips again.
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		global $wpdb;

		$options = new Options();
		$stored  = $options->get_db_version();

		if ( WAKALANG_DB_VERSION === $stored && self::exists( $wpdb ) ) {
			return;
		}

		if ( self::run_migrations( $stored, $options ) ) {
			return;
		}

		// An empty or unrecognised version is an incomplete/legacy install. The
		// declarative schema remains the safe recovery path for those sites.
		if ( WAKALANG_DB_VERSION !== $stored || ! self::exists( $wpdb ) ) {
			self::install();
		}
	}

	/**
	 * Apply every known migration after a stored version, in order.
	 *
	 * A step owns only the transition named by its array key. It must be
	 * idempotent and return false on failure; that leaves the stored version at
	 * the last completed step so the next request retries safely.
	 *
	 * @param string  $stored  Installed schema version.
	 * @param Options $options Version option store.
	 * @return bool Whether this was a recognised migration path.
	 */
	private static function run_migrations( $stored, Options $options ) {
		$steps = self::migration_steps();

		if ( ! isset( $steps[ $stored ] ) ) {
			return false;
		}

		while ( WAKALANG_DB_VERSION !== $stored ) {
			if ( ! isset( $steps[ $stored ] ) ) {
				return false;
			}

			$step = $steps[ $stored ];
			if ( ! self::run_migration( $stored ) ) {
				return true;
			}

			$stored = $step;
			$options->update_db_version( $stored );
		}

		$options->clear_table_install_error();

		return true;
	}

	/**
	 * From-version keyed migration definitions.
	 *
	 * The original 1 -> 2 release was additive. Replaying dbDelta makes that
	 * historic transition explicit; future rename/drop/index changes add their
	 * own callback here instead of relying on dbDelta.
	 *
	 * @return array<int|string,string>
	 */
	private static function migration_steps() {
		return array(
			'1' => '2',
		);
	}

	/**
	 * Run the callback for one known from-version.
	 *
	 * Kept as an explicit dispatch rather than a dynamic callable so PHPStan can
	 * verify every migration method is reachable.
	 *
	 * @param string $from Installed schema version.
	 * @return bool
	 */
	private static function run_migration( $from ) {
		if ( '1' === $from ) {
			return self::migrate_1_to_2();
		}

		return false;
	}

	/**
	 * Upgrade the original translations schema with the v2 freshness columns.
	 *
	 * @return bool
	 */
	private static function migrate_1_to_2() {
		global $wpdb;

		return self::install_schema( self::table( $wpdb ), $wpdb->get_charset_collate() );
	}

	/**
	 * Apply the declarative schema without changing the version option.
	 *
	 * @param string $table   Prefixed table name.
	 * @param string $collate Charset/collate clause.
	 * @return bool
	 */
	private static function install_schema( $table, $collate ) {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php'; // @phpstan-ignore-line -- runtime WordPress path resolved at install time.

		dbDelta( self::schema( $table, $collate ) );
		$db_error = (string) $wpdb->last_error;

		if ( self::exists( $wpdb ) ) {
			return true;
		}

		( new Options() )->record_table_install_error( $db_error );

		return false;
	}

	/**
	 * Drop the table (uninstall only).
	 *
	 * @param \wpdb $wpdb WordPress database access.
	 * @return void
	 */
	public static function drop( \wpdb $wpdb ) {
		$table = self::table( $wpdb );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- one-off teardown; table name is a trusted constant derived from $wpdb->prefix.
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
	}

	/**
	 * Whether the table currently exists.
	 *
	 * Public (unlike the private per-install probe this replaced) so the
	 * Multilingual Doctor, Site Health, the install-failure admin notice and
	 * WP-CLI can all probe live table presence without duplicating the query
	 * (issue #446) — mirroring the same pattern used by the Pro add-on's own
	 * budget-table existence probe.
	 *
	 * @param \wpdb $wpdb WordPress database access.
	 * @return bool
	 */
	public static function exists( \wpdb $wpdb ) {
		$table = self::table( $wpdb );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- schema probe.
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );

		return $table === $found;
	}

	/**
	 * The CREATE TABLE statement in dbDelta's expected format.
	 *
	 * @param string $table   Prefixed table name.
	 * @param string $collate Charset/collate clause.
	 * @return string
	 */
	private static function schema( $table, $collate ) {
		return "CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  group_id char(36) NOT NULL,
  object_type varchar(50) NOT NULL,
  object_subtype varchar(100) DEFAULT NULL,
  object_id bigint(20) unsigned NOT NULL,
  language_code varchar(20) NOT NULL,
  source_language_code varchar(20) DEFAULT NULL,
  translation_status varchar(20) NOT NULL DEFAULT 'manual',
  content_hash char(64) DEFAULT NULL,
  needs_update tinyint(1) NOT NULL DEFAULT 0,
  needs_update_since datetime DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY object_unique (object_type,object_id),
  UNIQUE KEY group_language_unique (group_id,language_code,object_type),
  KEY group_id (group_id),
  KEY language_code (language_code),
  KEY freshness_lookup (object_type,language_code,needs_update),
  KEY object_lookup (object_type,object_subtype,language_code)
) {$collate};";
	}
}
