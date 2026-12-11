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
	 * Base key of the per-language post title (`_wakalang_post_title_<code>`)
	 * of a post that serves several languages itself (Issue #1124). There is no
	 * plain key: the default language uses the post's own `post_title`.
	 */
	const POST_TITLE_KEY = '_wakalang_post_title';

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
	 * Per-language SEO title for a post that serves several languages itself.
	 *
	 * Used only for languages reported by `wakalang_seo_meta_language_variants`
	 * (e.g. a Markdown Renderer for GitHub self-translating post, Issue #1094).
	 * No fallback to the default-language value: that would be the wrong language.
	 *
	 * @param int    $post_id       Post id.
	 * @param string $language_code Language code.
	 * @return string
	 */
	public function title_for_language( $post_id, $language_code ) {
		$key = self::language_key( self::TITLE_KEY, $language_code );
		if ( '' === $key ) {
			return '';
		}

		$value = $this->meta->get( (int) $post_id, $key );
		$title = is_scalar( $value ) ? (string) $value : '';

		return $title;
	}

	/**
	 * Per-language meta description for a post that serves several languages itself.
	 *
	 * @param int    $post_id       Post id.
	 * @param string $language_code Language code.
	 * @return string
	 */
	public function description_for_language( $post_id, $language_code ) {
		$key = self::language_key( self::DESCRIPTION_KEY, $language_code );
		if ( '' === $key ) {
			return '';
		}

		$value       = $this->meta->get( (int) $post_id, $key );
		$description = is_scalar( $value ) ? (string) $value : '';

		return $description;
	}

	/**
	 * Per-language post title for a post that serves several languages itself
	 * (Issue #1124), e.g. the English heading of a GFMR self-translating post.
	 * No fallback to the post's own title: that is the default language.
	 *
	 * @param int    $post_id       Post id.
	 * @param string $language_code Language code.
	 * @return string
	 */
	public function post_title_for_language( $post_id, $language_code ) {
		$key = self::language_key( self::POST_TITLE_KEY, $language_code );
		if ( '' === $key ) {
			return '';
		}

		$value = $this->meta->get( (int) $post_id, $key );

		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Persist the per-language post title of a post (empty deletes it).
	 *
	 * @param int    $post_id       Post id.
	 * @param string $language_code Language code.
	 * @param string $title         Raw post title.
	 * @return void
	 */
	public function save_post_title_for_language( $post_id, $language_code, $title ) {
		$key = self::language_key( self::POST_TITLE_KEY, $language_code );
		if ( '' === $key ) {
			return;
		}

		$this->save_value( (int) $post_id, $key, sanitize_text_field( $title ) );
	}

	/**
	 * Persist per-language SEO meta fields for a post.
	 *
	 * @param int    $post_id       Post id.
	 * @param string $language_code Language code.
	 * @param string $title         Raw SEO title.
	 * @param string $description   Raw meta description.
	 * @return void
	 */
	public function save_for_language( $post_id, $language_code, $title, $description ) {
		$title_key       = self::language_key( self::TITLE_KEY, $language_code );
		$description_key = self::language_key( self::DESCRIPTION_KEY, $language_code );
		if ( '' === $title_key || '' === $description_key ) {
			return;
		}

		$this->save_value( (int) $post_id, $title_key, sanitize_text_field( $title ) );
		$this->save_value( (int) $post_id, $description_key, sanitize_textarea_field( $description ) );
	}

	/**
	 * Language codes for which a post carries its own per-language SEO fields.
	 *
	 * Empty by default: an ordinary post is one language, and its translations
	 * are separate posts with their own `_wakalang_seo_*` values.
	 *
	 * @param int $post_id Post id.
	 * @return string[]
	 */
	public function language_variants( $post_id ) {
		/**
		 * Filter the languages a single post serves itself and therefore needs
		 * per-language SEO title / meta description for (Issue #1094).
		 *
		 * Return non-default language codes. The default language keeps the
		 * plain `_wakalang_seo_title` / `_wakalang_meta_description` values.
		 *
		 * @since 0.9.6
		 *
		 * @param mixed $codes   Language codes as `string[]` (default empty);
		 *                        anything else is ignored.
		 * @param int      $post_id Post id.
		 */
		$codes = apply_filters( 'wakalang_seo_meta_language_variants', array(), (int) $post_id );
		if ( ! is_array( $codes ) ) {
			return array();
		}

		$out = array();
		foreach ( $codes as $code ) {
			if ( is_string( $code ) && '' !== self::normalize_code( $code ) ) {
				$out[] = self::normalize_code( $code );
			}
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * Per-language meta key, e.g. `_wakalang_meta_description_en`, or '' for an
	 * invalid code.
	 *
	 * @param string $base          Base meta key.
	 * @param string $language_code Language code.
	 * @return string
	 */
	public static function language_key( $base, $language_code ) {
		$code = self::normalize_code( $language_code );

		return '' === $code ? '' : $base . '_' . $code;
	}

	/**
	 * Lower-case a language code, or '' when it is not a plain language code.
	 *
	 * @param mixed $code Language code.
	 * @return string
	 */
	private static function normalize_code( $code ) {
		$code = strtolower( is_scalar( $code ) ? (string) $code : '' );

		return preg_match( '/^[a-z]{2,3}(-[a-z]{2,4})?$/', $code ) ? $code : '';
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
