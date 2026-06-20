<?php
/**
 * Invalidates the WordPress posts query cache when translation links change.
 *
 * @package WakaLang
 */

namespace WakaLang\Translation;

defined( 'ABSPATH' ) || exit;

/**
 * Bumps the `posts` group's `last_changed` marker whenever a translation group's
 * membership changes (PRODUCT_SPEC §14.4).
 *
 * `WP_Query` keys its cached result sets on `wp_cache_get_last_changed('posts')`.
 * The language-filter clauses ({@see LanguageQueryClauses}) make a query's result
 * depend on `wakalang_translations`, but that table is invisible to core's cache
 * key — so linking/unlinking a post would otherwise let a persistent object cache
 * keep serving a stale `/en/` listing. Bumping `last_changed` forces those cached
 * queries to be recomputed.
 */
class PostsCacheInvalidator {

	/**
	 * Hook into translation-group changes.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'wakalang_translation_group_updated', array( $this, 'bump' ), 10, 2 );
	}

	/**
	 * Invalidate cached posts queries.
	 *
	 * @param string $group_id   Group id (unused; the whole posts group is bumped).
	 * @param int[]  $object_ids Object ids in the group (unused).
	 * @return void
	 */
	public function bump( $group_id = '', $object_ids = array() ) {
		unset( $group_id, $object_ids );

		wp_cache_set_last_changed( 'posts' );
	}
}
