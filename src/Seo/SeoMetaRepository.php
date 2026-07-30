<?php
/**
 * WakaLang-owned SEO meta storage.
 *
 * @package WakaLang
 */

namespace WakaLang\Seo;

use WakaLang\Infrastructure\PostMetaStore;
use WakaLang\Infrastructure\WordPressPostMetaStore;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes SEO title / meta description values for translated posts.
 *
 * Values are intentionally stored under WakaLang-owned keys. Yoast / Rank Math
 * meta keys remain untouched; front-end integrations read these values and feed
 * them into public SEO-plugin filters.
 *
 * Post meta is reached through an injected {@see PostMetaStore} seam (defaulting
 * to the WordPress-backed implementation) so the repository follows the same
 * injection style as the other repositories and stays unit-testable without the
 * global meta functions.
 */
class SeoMetaRepository {

	const TITLE_KEY       = '_wakalang_seo_title';
	const DESCRIPTION_KEY = '_wakalang_meta_description';

	/**
	 * Post-meta storage seam.
	 *
	 * @var PostMetaStore
	 */
	private $meta;

	/**
	 * Constructor.
	 *
	 * @param PostMetaStore|null $meta Post-meta storage seam; defaults to the
	 *                                 WordPress-backed implementation.
	 */
	public function __construct( ?PostMetaStore $meta = null ) {
		$this->meta = null !== $meta ? $meta : new WordPressPostMetaStore();
	}

	/**
	 * SEO title for a post.
	 *
	 * @param int $post_id Post id.
	 * @return string
	 */
	public function title( $post_id ) {
		$value = $this->meta->get( (int) $post_id, self::TITLE_KEY );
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
		$value       = $this->meta->get( (int) $post_id, self::DESCRIPTION_KEY );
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
			$this->meta->delete( (int) $post_id, (string) $key );
			return;
		}

		$this->meta->update( (int) $post_id, (string) $key, (string) $value );
	}
}
