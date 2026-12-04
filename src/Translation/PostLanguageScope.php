<?php
/**
 * Which language a single post is served in.
 *
 * @package WakaLang
 */

namespace WakaLang\Translation;


defined( 'ABSPATH' ) || exit;

/**
 * Answers "is this post served under that language's URL prefix?" for singular
 * requests, links and hreflang (Issue #878).
 *
 * A post belongs to the language of its translation row. A post with no row
 * (unassigned) is not scoped to any language and is served under every prefix,
 * as before; assign the default language to existing content (Tools, or
 * `wp wakalang content assign-default-language`) to scope it.
 *
 * An integration that serves one post in several languages itself (Markdown
 * Renderer for GitHub's per-post variants) declares that through the
 * `wakalang_post_served_in_language` filter.
 */
class PostLanguageScope {

	/**
	 * Translation repository.
	 *
	 * @var TranslationRepository
	 */
	private $translations;

	/**
	 * Constructor.
	 *
	 * @param TranslationRepository $translations Translation repository.
	 */
	public function __construct( TranslationRepository $translations ) {
		$this->translations = $translations;
	}

	/**
	 * The language a post belongs to, or null when it is not scoped to one.
	 *
	 * @param int $post_id Post id.
	 * @return string|null
	 */
	public function language_of( $post_id ) {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 ) {
			return null;
		}

		$link = $this->translations->find_for_object( 'post', $post_id );

		return null !== $link ? $link->language_code() : null;
	}

	/**
	 * Whether the post is served under the given language's URL prefix.
	 *
	 * @param int    $post_id  Post id.
	 * @param string $language Language code of the URL prefix.
	 * @return bool
	 */
	public function is_served_in( $post_id, $language ) {
		$own = $this->language_of( $post_id );
		if ( null === $own || $own === (string) $language ) {
			return true;
		}

		/**
		 * Filter whether a post is served under another language's URL prefix.
		 *
		 * Posts belong to one language; requesting them under a different
		 * language prefix is a 404 and the other language is not advertised in
		 * hreflang. An integration that renders one post in several languages
		 * itself returns true for those languages. (Provisional — the signature
		 * may change before 1.0.)
		 *
		 * @since 0.6.26
		 *
		 * @param bool   $served   Whether the post is served in $language. Default false.
		 * @param int    $post_id  Post id.
		 * @param string $language Language code of the URL prefix.
		 */
		return (bool) apply_filters( 'wakalang_post_served_in_language', false, (int) $post_id, (string) $language );
	}
}
