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
 * site and never fatal on a multisite install. dbDelta is additive — a breaking
 * schema change will need a version-keyed migration step (see docs/ARCHITECTURE.md).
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
	 * of retrying.
	 *
	 * @return void
	 */
	public static function install() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php'; // @phpstan-ignore-line -- runtime WordPress path resolved at install time.

		$table   = self::table( $wpdb );
		$collate = $wpdb->get_charset_collate();

		dbDelta( self::schema( $table, $collate ) );

		if ( self::table_exists( $wpdb, $table ) ) {
			( new Options() )->update_db_version( WAKALANG_DB_VERSION );
		}
	}

	/**
	 * Run install() when the stored DB version is behind the code.
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		if ( WAKALANG_DB_VERSION !== ( new Options() )->get_db_version() ) {
			self::install();
		}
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
	 * @param \wpdb  $wpdb  WordPress database access.
	 * @param string $table Prefixed table name.
	 * @return bool
	 */
	private static function table_exists( \wpdb $wpdb, $table ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- schema probe right after dbDelta.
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
