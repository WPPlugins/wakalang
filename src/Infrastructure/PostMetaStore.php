<?php
/**
 * Post-meta storage seam.
 *
 * @package WakaLang
 */

namespace WakaLang\Infrastructure;

defined( 'ABSPATH' ) || exit;

/**
 * A minimal read / update / delete seam over WordPress single-value post meta.
 *
 * Repositories depend on this interface instead of calling the global
 * get_post_meta() / update_post_meta() / delete_post_meta() functions directly,
 * matching how {@see \WakaLang\Language\LanguageRepository} takes {@see Options}
 * and {@see \WakaLang\Translation\TranslationRepository} takes $wpdb. The
 * production implementation ({@see WordPressPostMetaStore}) delegates to those
 * globals; tests inject an in-memory double.
 */
interface PostMetaStore {

	/**
	 * Read a single meta value for a post.
	 *
	 * Mirrors get_post_meta( $post_id, $key, true ): returns the stored value,
	 * or an empty string when the key is absent.
	 *
	 * @param int    $post_id Post id.
	 * @param string $key     Meta key.
	 * @return mixed
	 */
	public function get( $post_id, $key );

	/**
	 * Create or update a single meta value for a post.
	 *
	 * @param int    $post_id Post id.
	 * @param string $key     Meta key.
	 * @param mixed  $value   Value to store.
	 * @return void
	 */
	public function update( $post_id, $key, $value );

	/**
	 * Delete a meta value for a post.
	 *
	 * @param int    $post_id Post id.
	 * @param string $key     Meta key.
	 * @return void
	 */
	public function delete( $post_id, $key );
}
