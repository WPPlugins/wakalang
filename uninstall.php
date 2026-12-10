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

		// ToolsPage stores one relations-report transient per user. Transients are
		// options, so delete both values and timeout rows without loading users.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one-off teardown; table name and LIKE prefixes are trusted constants.
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_wakalang\\_relations\\_report\\_%' OR option_name LIKE '\\_transient\\_timeout\\_wakalang\\_relations\\_report\\_%'" );
	}

	// Dashboard widget summary cache (Issue #636) — a single site-wide key, so
	// delete_transient() (not the per-user LIKE query above) is enough.
	delete_transient( 'wakalang_dashboard_coverage_summary' );
	delete_transient( 'wakalang_translation_target_map' );

	delete_option( 'wakalang_languages' );
	delete_option( 'wakalang_content_schema' );
	delete_option( 'wakalang_string_translations' );
	delete_option( 'wakalang_option_translations' );
	delete_option( 'wakalang_wpml_switcher' );
	delete_option( 'wakalang_wpml_footprint' );
	delete_option( 'wakalang_menu_locations' );
	delete_option( 'wakalang_navigation_refs' );
	delete_option( 'wakalang_block_refs' );
	delete_option( 'wakalang_seo_consistency' );
	delete_option( 'wakalang_wizard_state' );
	delete_option( 'wakalang_migration_backup' );
	delete_option( 'wakalang_migration_prep_state' );
	delete_option( 'wakalang_db_version' );
	delete_option( 'wakalang_translation_map_last_changed' );
	delete_post_meta_by_key( '_wakalang_seo_title' );
	delete_post_meta_by_key( '_wakalang_meta_description' );
	delete_post_meta_by_key( '_wakalang_structure_check' );
	delete_metadata( 'term', 0, '_wakalang_archive_excluded', '', true );

	// Do not fall back to wp_cache_flush(): a persistent cache can be shared by
	// other plugins/sites. Without group support, cache keys cannot be safely
	// enumerated, while the dropped table remains the source of truth.
	if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
		wp_cache_flush_group( 'wakalang_translations' );
		wp_cache_flush_group( 'wakalang_languages' );
	}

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
