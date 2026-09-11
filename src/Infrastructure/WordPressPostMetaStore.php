<?php
/**
 * WordPress-backed post-meta store.
 *
 * @package WakaLang
 */

namespace WakaLang\Infrastructure;

defined( 'ABSPATH' ) || exit;

/**
 * {@see PostMetaStore} backed by WordPress core post-meta functions. The single
 * place in WakaLang that calls get_post_meta() / update_post_meta() /
 * delete_post_meta() for the SEO-meta repository and the structure-check store.
 */
class WordPressPostMetaStore implements PostMetaStore {

	/**
	 * Read a single meta value for a post.
	 *
	 * @param int    $post_id Post id.
	 * @param string $key     Meta key.
	 * @return mixed
	 */
	public function get( $post_id, $key ) {
		return get_post_meta( (int) $post_id, (string) $key, true );
	}

	/**
	 * Create or update a single meta value for a post.
	 *
	 * @param int    $post_id Post id.
	 * @param string $key     Meta key.
	 * @param mixed  $value   Value to store.
	 * @return void
	 */
	public function update( $post_id, $key, $value ) {
		update_post_meta( (int) $post_id, (string) $key, $value );
	}

	/**
	 * Delete a meta value for a post.
	 *
	 * @param int    $post_id Post id.
	 * @param string $key     Meta key.
	 * @return void
	 */
	public function delete( $post_id, $key ) {
		delete_post_meta( (int) $post_id, (string) $key );
	}
}
