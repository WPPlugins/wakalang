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

	// Minimal translation permission model (Issue #304). Literal role slugs /
	// capability / user-meta key — this file has no autoloader, so these mirror
	// (and are regression-tested against) WakaLang\Permissions\TranslationRoles
	// and WakaLang\Permissions\TranslationPermissionService.
	//
	// Strip the marker capability from every role that carries it (not only the
	// two bundled roles below) before deleting those two roles outright, so a
	// role a third-party role-management plugin granted it to is cleaned up too
	// without deleting that role itself.
	if ( function_exists( 'wp_roles' ) ) {
		foreach ( wp_roles()->role_objects as $wakalang_role ) {
			if ( $wakalang_role->has_cap( 'wakalang_translate' ) ) {
				$wakalang_role->remove_cap( 'wakalang_translate' );
			}
		}
	}
	remove_role( 'wakalang_translation_contributor' );
	remove_role( 'wakalang_translation_editor' );
	delete_metadata( 'user', 0, 'wakalang_allowed_languages', '', true );

	// Delete the settings option LAST so the opt-in decision survives until the
	// rest of the data is gone.
	delete_option( 'wakalang_settings' );
}
