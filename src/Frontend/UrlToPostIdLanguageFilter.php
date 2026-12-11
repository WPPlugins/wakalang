<?php
/**
 * Resolves a language-prefixed URL to that language's post in url_to_postid().
 *
 * @package WakaLang
 */

namespace WakaLang\Frontend;

use WakaLang\Routing\UrlPrefixParser;

defined( 'ABSPATH' ) || exit;

/**
 * Plugins and themes look a post up from a URL with `url_to_postid()`. VK Blocks
 * Pro's "selected post list" does this for every card. On the front end core
 * strips the language prefix (home_url() carries it) and matches the rest of
 * the path by slug alone, so `/zh-hans/menu/appetizers/` found the Japanese
 * page that shares the slug: the card linked to the Chinese URL but showed the
 * Japanese title, excerpt and image. WPML answered the language's post through
 * its own `url_to_postid` filter (Issue #1123).
 *
 * The main query already solves this with {@see SingularSlugLanguageResolver}
 * (Issue #884). This filter asks the same question for `url_to_postid()`: when
 * the URL carries a language prefix, the slug is shared, and exactly one of the
 * posts sharing it is in that language, the URL becomes `?p=<id>`, which core
 * answers before any rewrite matching. Every other URL (no prefix, so the
 * default language under `hide_default_prefix`; a unique slug; no post in that
 * language) is handed back unchanged, so core resolves it as before.
 */
class UrlToPostIdLanguageFilter {

	use FrontRequestGuard;

	/**
	 * Shared-slug resolver (the main query's counterpart).
	 *
	 * @var SingularSlugLanguageResolver
	 */
	private $resolver;

	/**
	 * URL prefix parser.
	 *
	 * @var UrlPrefixParser
	 */
	private $parser;

	/**
	 * Constructor.
	 *
	 * @param SingularSlugLanguageResolver $resolver Shared-slug resolver.
	 * @param UrlPrefixParser              $parser   URL prefix parser.
	 */
	public function __construct( SingularSlugLanguageResolver $resolver, UrlPrefixParser $parser ) {
		$this->resolver = $resolver;
		$this->parser   = $parser;
	}

	/**
	 * Register the url_to_postid filter (front-end requests only).
	 *
	 * @return void
	 */
	public function register() {
		if ( ! $this->is_front_request() ) {
			return;
		}

		add_filter( 'url_to_postid', array( $this, 'filter' ) );
	}

	/**
	 * Point a language-prefixed URL at the post of that language.
	 *
	 * @param mixed $url URL url_to_postid() is about to resolve.
	 * @return mixed
	 */
	public function filter( $url ) {
		if ( ! is_string( $url ) || '' === $url ) {
			return $url;
		}

		$id = $this->post_id( $url );
		if ( $id <= 0 ) {
			return $url;
		}

		return add_query_arg( 'p', $id, HomeUrlFilter::raw_home_url( '/' ) );
	}

	/**
	 * The post a prefixed URL names in its language, or 0 when core decides.
	 *
	 * @param string $url URL.
	 * @return int
	 */
	private function post_id( $url ) {
		// A URL that already names a post by id is core's to answer.
		if ( preg_match( '#[?&](p|page_id|attachment_id)=\d+#', $url ) ) {
			return 0;
		}

		$path = $this->site_path( $url );
		if ( null === $path ) {
			return 0;
		}

		$language = $this->parser->parse( '/' . $path );
		if ( null === $language ) {
			return 0;
		}

		$segments = explode( '/', $path );
		array_shift( $segments );
		$rest = implode( '/', $segments );
		if ( '' === $rest ) {
			return 0;
		}

		$id = $this->resolver->post_for_path( $rest, $language );

		return null === $id ? 0 : $id;
	}

	/**
	 * The URL's path below the site root, without slashes at either end, or
	 * null for a URL of another host or outside the site's path.
	 *
	 * @param string $url URL.
	 * @return string|null
	 */
	private function site_path( $url ) {
		$home = HomeUrlFilter::raw_home_url( '/' );
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( is_string( $host ) && '' !== $host && $this->bare_host( $host ) !== $this->bare_host( (string) wp_parse_url( $home, PHP_URL_HOST ) ) ) {
			return null;
		}

		$path = wp_parse_url( $url, PHP_URL_PATH );
		if ( ! is_string( $path ) ) {
			return null;
		}

		$base = trim( (string) wp_parse_url( $home, PHP_URL_PATH ), '/' );
		$path = trim( $path, '/' );
		if ( '' !== $base ) {
			if ( $path !== $base && 0 !== strpos( $path, $base . '/' ) ) {
				return null;
			}
			$path = trim( (string) substr( $path, strlen( $base ) ), '/' );
		}

		return '' === $path ? null : $path;
	}

	/**
	 * A host without a leading `www.`, lower-cased, as core compares them.
	 *
	 * @param string $host Host.
	 * @return string
	 */
	private function bare_host( $host ) {
		return (string) preg_replace( '|^www\.|', '', strtolower( $host ) );
	}
}
