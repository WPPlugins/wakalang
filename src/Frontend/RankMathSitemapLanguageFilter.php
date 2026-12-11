<?php
/**
 * Scopes Rank Math's sitemap entries to the current language.
 *
 * @package WakaLang
 */

namespace WakaLang\Frontend;

use WakaLang\Infrastructure\Options;
use WakaLang\Language\LanguageRepository;
use WakaLang\Routing\UrlBuilder;
use WakaLang\Routing\UrlPrefixParser;
use WakaLang\Translation\LanguageQueryClauses;
use WakaLang\Translation\PostLanguageScope;
use WakaLang\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps Rank Math's `/sitemap_index.xml` and `/en/sitemap_index.xml` language
 * separated (Issue #891, PRODUCT_SPEC §8.3).
 *
 * Rank Math builds its own sitemaps and never runs the `wp_sitemaps_*` query
 * filters {@see SitemapLanguageFilter} relies on, so with Rank Math active every
 * language's sitemap listed every language's posts, pages and terms (an English
 * post appeared in the Japanese sitemap under a URL without `/en/`).
 *
 * Rank Math exposes `rank_math/sitemap/entry` for every URL it is about to
 * write (`$type` is `post` or `term`, `$object` the WP_Post / WP_Term); a
 * `false` return drops the entry. The current language comes from the URL prefix
 * ({@see UrlPrefixParser}), as for the core sitemap. Unassigned content follows
 * the same policy as the archive filter. The `fail-open` rule applies: anything
 * that is not a recognisable post/term entry passes through untouched.
 *
 * A post that an integration serves in several languages itself (Markdown
 * Renderer for GitHub's per-post variants, `wakalang_post_served_in_language`)
 * is also listed in each of those languages' sitemaps, under that language's
 * URL (Issue #1121): `/en/<slug>/` of a Japanese post with an English variant
 * is a real, self-canonical page, and without a sitemap entry search engines
 * could only find it through hreflang. The URL is rewritten as early as
 * `rank_math/sitemap/xml_post_url` (Issue #1129): Rank Math classifies each
 * permalink against `get_home_url()`, which on `/en/` is `/en/`, and drops a
 * `/<slug>/` URL as external before `rank_math/sitemap/entry` ever runs.
 *
 * Rank Math caches generated sitemap files per type/page; the cache is bypassed
 * on a multi-language site so one language's file is never served for another.
 */
class RankMathSitemapLanguageFilter {

	use FrontRequestGuard;

	/**
	 * Translation links.
	 *
	 * @var TranslationRepository
	 */
	private $translations;

	/**
	 * URL prefix parser.
	 *
	 * @var UrlPrefixParser
	 */
	private $parser;

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $repository;

	/**
	 * Plugin options.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Which languages a post is served in (null: only its own language).
	 *
	 * @var PostLanguageScope|null
	 */
	private $scope;

	/**
	 * Builds the URL of a post served in another language.
	 *
	 * @var UrlBuilder|null
	 */
	private $builder;

	/**
	 * Constructor.
	 *
	 * @param TranslationRepository  $translations Translation links.
	 * @param UrlPrefixParser        $parser       URL prefix parser.
	 * @param LanguageRepository     $repository   Language registry.
	 * @param Options                $options      Plugin options.
	 * @param PostLanguageScope|null $scope        Post language scope (multi-language posts).
	 * @param UrlBuilder|null        $builder      URL builder for those posts' per-language URL.
	 */
	public function __construct( TranslationRepository $translations, UrlPrefixParser $parser, LanguageRepository $repository, Options $options, $scope = null, $builder = null ) {
		$this->translations = $translations;
		$this->parser       = $parser;
		$this->repository   = $repository;
		$this->options      = $options;
		$this->scope        = $scope instanceof PostLanguageScope ? $scope : null;
		$this->builder      = $builder instanceof UrlBuilder ? $builder : null;
	}

	/**
	 * Register on front-end requests only.
	 *
	 * @return void
	 */
	public function register() {
		if ( ! $this->is_front_request() ) {
			return;
		}

		add_filter( 'rank_math/sitemap/xml_post_url', array( $this, 'filter_post_url' ), 10, 2 );
		add_filter( 'rank_math/sitemap/entry', array( $this, 'filter_entry' ), 10, 3 );
		add_filter( 'rank_math/sitemap/enable_caching', array( $this, 'filter_enable_caching' ) );
	}

	/**
	 * Give a post served in the current language, although it belongs to another
	 * one, its current-language URL before Rank Math classifies the URL.
	 *
	 * Rank Math drops a URL outside `get_home_url()` (here the current language's
	 * home) as external, so the rewrite in {@see self::filter_entry()} alone would
	 * never be reached for such a post (Issue #1129). Every other URL is returned
	 * unchanged and handled by {@see self::filter_entry()} as before.
	 *
	 * @param string|mixed $url  The permalink Rank Math is about to list.
	 * @param object|mixed $post The WP_Post behind it.
	 * @return string|mixed
	 */
	public function filter_post_url( $url, $post = null ) {
		if ( ! is_string( $url ) || '' === $url || null === $this->scope || null === $this->builder || ! $this->options->query_filter_enabled() ) {
			return $url;
		}

		$object_id = $this->object_id( LanguageQueryClauses::OBJECT_TYPE, $post );

		if ( $object_id <= 0 ) {
			return $url;
		}

		$link    = $this->translations->find_for_object( LanguageQueryClauses::OBJECT_TYPE, $object_id );
		$current = $this->current_language();

		if ( null === $link || $link->language_code() === $current || ! $this->scope->is_served_in( $object_id, $current ) ) {
			return $url;
		}

		return $this->builder->build( $url, $current );
	}

	/**
	 * Drop a sitemap entry that belongs to another language.
	 *
	 * @param array<string,mixed>|false $url    The entry (or false if already removed).
	 * @param string                    $type   `post` or `term`.
	 * @param object|mixed              $entry_object The WP_Post / WP_Term behind the entry.
	 * @return array<string,mixed>|false
	 */
	public function filter_entry( $url, $type = '', $entry_object = null ) {
		if ( ! is_array( $url ) || ! $this->options->query_filter_enabled() ) {
			return $url;
		}

		$object_type = $this->object_type( $type );
		$object_id   = $this->object_id( $object_type, $entry_object );

		if ( null === $object_type || $object_id <= 0 ) {
			return $url;
		}

		$current = $this->current_language();
		$link    = $this->translations->find_for_object( $object_type, $object_id );

		if ( null !== $link ) {
			if ( $link->language_code() === $current ) {
				return $url;
			}

			return $this->served_elsewhere_entry( $url, $object_type, $object_id, $current );
		}

		return $this->unassigned_visible( $current ) ? $url : false;
	}

	/**
	 * The entry of a post served in the current language although it belongs to
	 * another one, rewritten to the current language's URL; false otherwise.
	 *
	 * @param array<string,mixed> $url         The entry.
	 * @param string              $object_type Translation object type.
	 * @param int                 $object_id   Post id.
	 * @param string              $current     Current language code.
	 * @return array<string,mixed>|false
	 */
	private function served_elsewhere_entry( array $url, $object_type, $object_id, $current ) {
		if ( LanguageQueryClauses::OBJECT_TYPE !== $object_type || null === $this->scope || null === $this->builder ) {
			return false;
		}

		if ( empty( $url['loc'] ) || ! is_string( $url['loc'] ) || ! $this->scope->is_served_in( $object_id, $current ) ) {
			return false;
		}

		$url['loc'] = $this->builder->build( $url['loc'], $current );

		return $url;
	}

	/**
	 * Disable Rank Math's sitemap file cache when more than one language is enabled.
	 *
	 * @param bool $enabled Whether caching is enabled.
	 * @return bool
	 */
	public function filter_enable_caching( $enabled ) {
		if ( ! $enabled || ! $this->options->query_filter_enabled() ) {
			return $enabled;
		}

		return count( $this->repository->enabled() ) < 2;
	}

	/**
	 * Map Rank Math's entry type to a translation object type.
	 *
	 * @param mixed $type Rank Math entry type.
	 * @return string|null
	 */
	private function object_type( $type ) {
		if ( 'post' === $type ) {
			return LanguageQueryClauses::OBJECT_TYPE;
		}

		if ( 'term' === $type ) {
			return LanguageQueryClauses::OBJECT_TYPE_TERM;
		}

		return null;
	}

	/**
	 * Id of the WP_Post / WP_Term behind an entry.
	 *
	 * @param string|null $object_type Translation object type.
	 * @param mixed       $entry        Entry object.
	 * @return int
	 */
	private function object_id( $object_type, $entry ) {
		if ( ! is_object( $entry ) ) {
			return 0;
		}

		if ( LanguageQueryClauses::OBJECT_TYPE_TERM === $object_type ) {
			return isset( $entry->term_id ) ? (int) $entry->term_id : 0;
		}

		return isset( $entry->ID ) ? (int) $entry->ID : 0;
	}

	/**
	 * Whether content with no language row belongs in this language's sitemap.
	 *
	 * @param string $language Current language code.
	 * @return bool
	 */
	private function unassigned_visible( $language ) {
		switch ( $this->options->query_filter_untagged_policy() ) {
			case LanguageQueryClauses::POLICY_SHOW_EVERYWHERE:
				return true;
			case LanguageQueryClauses::POLICY_SHOW_IN_DEFAULT:
				return $language === $this->repository->default_code();
			default:
				return false;
		}
	}

	/**
	 * The current language, from the URL prefix (default language without one).
	 *
	 * @return string
	 */
	private function current_language() {
		$code = $this->parser->parse_from_request();

		return ( null !== $code ) ? $code : $this->repository->default_code();
	}
}
