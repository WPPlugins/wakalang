<?php
/**
 * Uninstall routine.
 *
 * Removes WakaLang (free) options only — and only when the administrator opted
 * in via the "delete data on uninstall" setting. Runs in a minimal context, so
 * it stays dependency-free (no autoloader, plain Options API).
 *
 * @package WakaLang
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$wakalang_settings = get_option( 'wakalang_settings' );

$wakalang_should_delete = is_array( $wakalang_settings )
	&& ! empty( $wakalang_settings['delete_data_on_uninstall'] );

if ( $wakalang_should_delete ) {
	global $wpdb;

	// Drop the custom table (current site only). The instanceof guard keeps the
	// DB-less unit test — which includes this file — from fataling when $wpdb is
	// not present.
	if ( $wpdb instanceof \wpdb ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one-off teardown; table name is a trusted constant.
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}wakalang_translations" );
	}

	delete_option( 'wakalang_languages' );
	delete_option( 'wakalang_string_translations' );
	delete_option( 'wakalang_menu_locations' );
	delete_option( 'wakalang_seo_consistency' );
	delete_option( 'wakalang_db_version' );

	// Delete the settings option LAST so the opt-in decision survives until the
	// rest of the data is gone.
	delete_option( 'wakalang_settings' );
}
