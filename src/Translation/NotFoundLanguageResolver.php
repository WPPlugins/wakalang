<?php
/**
 * Resolves a 404'd request path to an existing translation in another language.
 *
 * @package WakaLang
 */

namespace WakaLang\Translation;

use WakaLang\Frontend\HomeUrlFilter;
use WakaLang\Frontend\LinkFilter;
use WakaLang\Infrastructure\TranslatablePostTypes;
use WakaLang\Language\LanguageRepository;
use WakaLang\Routing\UrlBuilder;

defined( 'ABSPATH' ) || exit;

/**
 * Backs the 404 cross-language fallback notice (Issue #348): a visitor on
 * `/en/foo/` may find nothing because "foo" was only ever translated into
 * another language, or because an ancestor page segment differs per language
 * (WordPress's own routing does not scope singular resolution by language —
 * see QueryLanguageFilter — so a strict same-path lookup already 404'd before
 * this class runs).
 *
 * Matching is deliberately a single, cheap `post_name` lookup on the request's
 * last path segment, not a per-language rewrite scan: WordPress enforces
 * post_name uniqueness within a post type/parent, so a real translation often
 * keeps the same leaf slug even when an ancestor segment is localized (e.g.
 * `/ja/service/plan-a/` vs. the English page's own `/en/services/plan-a/`).
 * This is a best-effort suggestion, not a guarantee that the match is the
 * visitor's intended page.
 */
class NotFoundLanguageResolver {

	/**
	 * Translation links repository.
	 *
	 * @var TranslationRepository
	 */
	private $translations;

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $languages;

	/**
	 * Translatable post type resolver.
	 *
	 * @var TranslatablePostTypes
	 */
	private $post_types;

	/**
	 * URL builder (applies the target language's prefix).
	 *
	 * @var UrlBuilder
	 */
	private $builder;

	/**
	 * Constructor.
	 *
	 * @param TranslationRepository $translations Translation links repository.
	 * @param LanguageRepository    $languages    Language registry.
	 * @param TranslatablePostTypes $post_types   Translatable post type resolver.
	 * @param UrlBuilder            $builder      URL builder.
	 */
	public function __construct( TranslationRepository $translations, LanguageRepository $languages, TranslatablePostTypes $post_types, UrlBuilder $builder ) {
		$this->translations = $translations;
		$this->languages    = $languages;
		$this->post_types   = $post_types;
		$this->builder      = $builder;
	}

	/**
	 * Try to resolve a 404'd path to a published translation in a different,
	 * enabled language.
	 *
	 * @param string $path             The 404'd request path (with or without a
	 *                                 language prefix; only the last segment is used).
	 * @param string $current_language The current request's language code.
	 * @return array{language_code:string,language_label:string,url:string}|null
	 */
	public function resolve( $path, $current_language ) {
		$slug = $this->leaf_slug( $path );
		if ( '' === $slug ) {
			return null;
		}

		$post_id = $this->find_post_id_by_slug( $slug );
		if ( 0 === $post_id ) {
			return null;
		}

		$link = $this->translations->find_for_object( 'post', $post_id );
		if ( null === $link || $link->language_code() === (string) $current_language ) {
			return null;
		}

		$language = $this->languages->get( $link->language_code() );
		if ( null === $language || ! $language->is_enabled() ) {
			return null;
		}

		// The bare, un-prefixed permalink of $post_id itself. A plain get_permalink()
		// would not stay bare: it builds the URL via home_url(), and HomeUrlFilter
		// re-resolves *any* path it sees back to a post id and cross-references the
		// translation group for the *current* (404'd) request's language — before
		// post_link (LinkFilter) even runs — so without suppressing both filters
		// this would silently substitute a *different* group member's URL rather
		// than $post_id's own.
		$url = HomeUrlFilter::without(
			static function () use ( $post_id ) {
				return LinkFilter::without(
					static function () use ( $post_id ) {
						return get_permalink( $post_id );
					}
				);
			}
		);
		if ( ! is_string( $url ) || '' === $url ) {
			return null;
		}

		return array(
			'language_code'  => $language->code(),
			'language_label' => $language->display_name(),
			'url'            => $this->builder->build( $url, $language->code() ),
		);
	}

	/**
	 * The last non-empty path segment, decoded and slugified for a post_name match.
	 *
	 * @param string $path Request path.
	 * @return string
	 */
	private function leaf_slug( $path ) {
		$only_path = wp_parse_url( (string) $path, PHP_URL_PATH );
		$trimmed   = trim( is_string( $only_path ) ? $only_path : (string) $path, '/' );

		if ( '' === $trimmed ) {
			return '';
		}

		$segments = explode( '/', $trimmed );

		return sanitize_title( rawurldecode( (string) end( $segments ) ) );
	}

	/**
	 * A single, bounded lookup for a published post with the given slug, among
	 * the translatable post types.
	 *
	 * @param string $slug post_name to match.
	 * @return int Post id, or 0 when nothing matches.
	 */
	private function find_post_id_by_slug( $slug ) {
		$posts = get_posts(
			array(
				'name'             => $slug,
				'post_type'        => $this->post_types->all(),
				'post_status'      => 'publish',
				'posts_per_page'   => 1,
				'no_found_rows'    => true,
				'suppress_filters' => false,
			)
		);

		return isset( $posts[0]->ID ) ? (int) $posts[0]->ID : 0;
	}
}
