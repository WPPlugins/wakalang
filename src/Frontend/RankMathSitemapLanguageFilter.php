<?php
/**
 * Scopes Rank Math's sitemap entries to the current language.
 *
 * @package WakaLang
 */

namespace WakaLang\Frontend;

use WakaLang\Infrastructure\Options;
use WakaLang\Language\LanguageRepository;
use WakaLang\Routing\UrlPrefixParser;
use WakaLang\Translation\LanguageQueryClauses;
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
	 * Constructor.
	 *
	 * @param TranslationRepository $translations Translation links.
	 * @param UrlPrefixParser       $parser       URL prefix parser.
	 * @param LanguageRepository    $repository   Language registry.
	 * @param Options               $options      Plugin options.
	 */
	public function __construct( TranslationRepository $translations, UrlPrefixParser $parser, LanguageRepository $repository, Options $options ) {
		$this->translations = $translations;
		$this->parser       = $parser;
		$this->repository   = $repository;
		$this->options      = $options;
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

		add_filter( 'rank_math/sitemap/entry', array( $this, 'filter_entry' ), 10, 3 );
		add_filter( 'rank_math/sitemap/enable_caching', array( $this, 'filter_enable_caching' ) );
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
			return $link->language_code() === $current ? $url : false;
		}

		return $this->unassigned_visible( $current ) ? $url : false;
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
