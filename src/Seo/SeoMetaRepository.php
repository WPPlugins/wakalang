<?php
/**
 * WakaLang-owned SEO meta storage.
 *
 * @package WakaLang
 */

namespace WakaLang\Seo;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes SEO title / meta description values for translated posts.
 *
 * Values are intentionally stored under WakaLang-owned keys. Yoast / Rank Math
 * meta keys remain untouched; front-end integrations read these values and feed
 * them into public SEO-plugin filters.
 */
class SeoMetaRepository {

	const TITLE_KEY       = '_wakalang_seo_title';
	const DESCRIPTION_KEY = '_wakalang_meta_description';

	/**
	 * SEO title for a post.
	 *
	 * @param int $post_id Post id.
	 * @return string
	 */
	public function title( $post_id ) {
		$value = get_post_meta( (int) $post_id, self::TITLE_KEY, true );
		$title = is_scalar( $value ) ? (string) $value : '';

		/**
		 * Filter the WakaLang SEO title for a translated post.
		 *
		 * @since 0.1.0
		 *
		 * @param string $title   Stored WakaLang SEO title.
		 * @param int    $post_id Post id.
		 */
		return (string) apply_filters( 'wakalang_seo_meta_title', $title, (int) $post_id );
	}

	/**
	 * Meta description for a post.
	 *
	 * @param int $post_id Post id.
	 * @return string
	 */
	public function description( $post_id ) {
		$value       = get_post_meta( (int) $post_id, self::DESCRIPTION_KEY, true );
		$description = is_scalar( $value ) ? (string) $value : '';

		/**
		 * Filter the WakaLang meta description for a translated post.
		 *
		 * @since 0.1.0
		 *
		 * @param string $description Stored WakaLang meta description.
		 * @param int    $post_id     Post id.
		 */
		return (string) apply_filters( 'wakalang_seo_meta_description', $description, (int) $post_id );
	}

	/**
	 * Persist SEO meta fields for a post.
	 *
	 * @param int    $post_id     Post id.
	 * @param string $title       Raw SEO title.
	 * @param string $description Raw meta description.
	 * @return void
	 */
	public function save( $post_id, $title, $description ) {
		$this->save_value( (int) $post_id, self::TITLE_KEY, sanitize_text_field( $title ) );
		$this->save_value( (int) $post_id, self::DESCRIPTION_KEY, sanitize_textarea_field( $description ) );
	}

	/**
	 * Update or delete a single meta value.
	 *
	 * @param int    $post_id Post id.
	 * @param string $key     Meta key.
	 * @param string $value   Sanitized value.
	 * @return void
	 */
	private function save_value( $post_id, $key, $value ) {
		if ( '' === $value ) {
			delete_post_meta( (int) $post_id, (string) $key );
			return;
		}

		update_post_meta( (int) $post_id, (string) $key, (string) $value );
	}
}
