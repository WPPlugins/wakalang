<?php
/**
 * Localizes arbitrary front-end URLs to the current language prefix.
 *
 * @package WakaLang
 */

namespace WakaLang\Routing;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the current language's URL prefix to internal links (theme permalinks
 * and menu items), while leaving anything that must not be rewritten untouched.
 *
 * Unlike UrlBuilder (a pure prefix swapper that the switcher/hreflang feed with
 * self-origin URLs), this layer receives arbitrary URLs — external links, mail
 * and tel schemes, anchors, REST/admin paths, menu custom links — so it owns the
 * exclusion policy. UrlBuilder stays unaware of it. prefix_all mode, pretty
 * permalinks assumed; sub-directory installs / IDN normalization are out of scope.
 */
class LinkLocalizer {

	/**
	 * URL builder (prefix swapper).
	 *
	 * @var UrlBuilder
	 */
	private $builder;

	/**
	 * URL prefix parser (detects an already-prefixed URL).
	 *
	 * @var UrlPrefixParser
	 */
	private $parser;

	/**
	 * Cached host of this site (lazy; '' until resolved).
	 *
	 * @var string|null
	 */
	private $home_host = null;

	/**
	 * Reserved first path segments that must never be prefixed.
	 *
	 * @var string[]
	 */
	private const RESERVED_SEGMENTS = array(
		'wp-admin',
		'wp-login.php',
		'wp-json',
		'xmlrpc.php',
		'wp-cron.php',
		'index.php',
		'wp-content',
		'wp-includes',
	);

	/**
	 * Constructor.
	 *
	 * @param UrlBuilder      $builder URL builder.
	 * @param UrlPrefixParser $parser  URL prefix parser.
	 */
	public function __construct( UrlBuilder $builder, UrlPrefixParser $parser ) {
		$this->builder = $builder;
		$this->parser  = $parser;
	}

	/**
	 * Return $url with the current language prefix, or $url unchanged when it is
	 * not a rewritable internal link.
	 *
	 * @param string $url  Source URL (absolute permalink, relative path, or menu link).
	 * @param string $code Target language code.
	 * @return string
	 */
	public function localize( $url, $code ) {
		$original  = (string) $url;
		$localized = $this->localize_prefix( $original, (string) $code );

		/**
		 * Filter the language-localized URL. (Provisional — the signature may
		 * change before 1.0.) Lets Pro / the future translation table redirect an
		 * internal link to its real translated target. $original_url is the URL
		 * before localization (also passed through when the URL was excluded).
		 *
		 * @since 0.1.0
		 *
		 * @param string $url          Localized (or unchanged) URL.
		 * @param string $original_url  Original URL.
		 * @param string $code          Target language code.
		 */
		return (string) apply_filters( 'wakalang_localized_url', $localized, $original, $code );
	}

	/**
	 * Apply only the language-prefix policy, without object translation filters.
	 *
	 * WordPress builds post permalinks from home_url() before its typed permalink
	 * filters receive the source post. HomeUrlFilter uses this method so that
	 * inner home_url() call does not reverse-resolve the URL and duplicate the
	 * post-aware translation lookup that follows (Issue #719).
	 *
	 * @param string $url  Source URL.
	 * @param string $code Target language code.
	 * @return string
	 */
	public function localize_prefix( $url, $code ) {
		return $this->apply_prefix( (string) $url, (string) $code );
	}

	/**
	 * Localize a core permalink while preserving its already-known source post.
	 *
	 * Unlike {@see localize()}, this takes the post-aware path directly so the
	 * translation resolver does not need to reverse-map a unique permalink with
	 * url_to_postid().
	 *
	 * @param string            $url  Source permalink.
	 * @param string            $code Target language code.
	 * @param \WP_Post|int|null $post Source post object (or page id).
	 * @return string
	 */
	public function localize_post( $url, $code, $post = null ) {
		$original  = (string) $url;
		$localized = $this->apply_prefix( $original, (string) $code );

		/**
		 * Filter a localized URL. Core permalink callers pass the known source
		 * post as a fourth argument, preserving the existing extension point while
		 * letting WakaLang avoid a url_to_postid() reverse lookup.
		 *
		 * @since 0.1.0
		 *
		 * @param string            $url          Localized URL.
		 * @param string            $original_url Original URL.
		 * @param string            $code         Target language code.
		 * @param \WP_Post|int|null $post         Source post object (or page id).
		 */
		return (string) apply_filters( 'wakalang_localized_url', $localized, $original, (string) $code, $post );
	}

	/**
	 * Localize a taxonomy-term permalink while preserving its already-known source term.
	 *
	 * Mirrors {@see localize_post()} for the term case: a term id lives in a
	 * different namespace than a post id, so it cannot be resolved through
	 * `localize_post()`. This fires the same `wakalang_localized_term_url` filter
	 * {@see \WakaLang\Frontend\LinkFilter::filter_term()} uses for `term_link`,
	 * letting a caller with an already-known term (e.g. a taxonomy nav menu item)
	 * skip both the generic post-oriented resolution and its url_to_postid()
	 * fallback, which never matches a term archive URL to begin with.
	 *
	 * Unlike {@see localize()} / {@see localize_post()}, this does **not** also
	 * fire `wakalang_localized_url` — a listener that needs to see every
	 * localized URL (post, term, and otherwise) must hook both filters.
	 *
	 * @param string          $url      Source term permalink.
	 * @param string          $code     Target language code.
	 * @param \WP_Term|object $term     Source term.
	 * @param string          $taxonomy Taxonomy name.
	 * @return string
	 */
	public function localize_term( $url, $code, $term, $taxonomy = '' ) {
		$original  = (string) $url;
		$localized = $this->apply_prefix( $original, (string) $code );

		/**
		 * Filter a localized term URL with term context. Also fired by
		 * `LinkFilter::filter_term()` for every `term_link`; this second call
		 * site (a taxonomy nav menu item resolved via its known term, Issue #431)
		 * shares the exact same signature so both consumers agree.
		 *
		 * @since 0.1.0
		 *
		 * @param string          $url          Localized URL.
		 * @param string          $original_url Original URL.
		 * @param string          $code         Target language code.
		 * @param \WP_Term|object $term         Source term.
		 * @param string          $taxonomy     Taxonomy name.
		 */
		return (string) apply_filters( 'wakalang_localized_term_url', $localized, $original, (string) $code, $term, (string) $taxonomy );
	}

	/**
	 * The exclusion policy. Returns the prefixed URL, or the original unchanged.
	 *
	 * @param string $url  Source URL.
	 * @param string $code Target language code.
	 * @return string
	 */
	private function apply_prefix( $url, $code ) {
		if ( '' === trim( $url ) ) {
			return $url;
		}

		// Pure anchor.
		if ( '#' === $url[0] ) {
			return $url;
		}

		// Protocol-relative (//host) or backslash spoofing (\/\/host, /\host):
		// browsers resolve these to an external origin, so never prefix them.
		if ( 0 === strpos( $url, '//' ) || 0 === strpos( $url, '\\' ) || 0 === strpos( $url, '/\\' ) ) {
			return $url;
		}

		// Parse once; the component pieces drive every remaining check.
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return $url;
		}

		$scheme = isset( $parts['scheme'] ) ? (string) $parts['scheme'] : '';
		$host   = isset( $parts['host'] ) ? (string) $parts['host'] : '';
		$path   = isset( $parts['path'] ) ? (string) $parts['path'] : '';

		// Non-http(s) scheme (mailto:, tel:, javascript:, …) — allow-list.
		if ( '' !== $scheme && ! in_array( strtolower( $scheme ), array( 'http', 'https' ), true ) ) {
			return $url;
		}

		// External host.
		if ( '' !== $host && 0 !== strcasecmp( $host, $this->home_host() ) ) {
			return $url;
		}

		// Scheme present but no host (http:///x) — malformed.
		if ( '' === $host && '' !== $scheme ) {
			return $url;
		}

		// Query-only / rootless URLs (?q=1) and plain-permalink URLs whose path is
		// just '/' with a query (?p=123, ?rest_route=…) cannot carry a prefix.
		if ( '' === $path ) {
			return $url;
		}
		if ( '/' === $path && ( isset( $parts['query'] ) || isset( $parts['fragment'] ) ) ) {
			return $url;
		}

		if ( $this->is_reserved_path( $path ) ) {
			return $url;
		}

		// Already carries a known language prefix — respect the explicit choice (§7.4).
		if ( null !== $this->parser->parse( $url ) ) {
			return $url;
		}

		return $this->builder->build( $url, $code );
	}

	/**
	 * Whether the path is a reserved WordPress path or a feed.
	 *
	 * @param string $path URL path.
	 * @return bool
	 */
	private function is_reserved_path( $path ) {
		// Encoded slash/backslash could smuggle a reserved segment past the check.
		if ( false !== stripos( $path, '%2f' ) || false !== stripos( $path, '%5c' ) ) {
			return true;
		}

		$segments = explode( '/', ltrim( $path, '/' ) );
		$first    = strtolower( $segments[0] );

		if ( in_array( $first, self::RESERVED_SEGMENTS, true ) ) {
			return true;
		}

		// Feeds by segment: /feed/, /feed/atom/, /sample/feed/, /sample/feed/rss2/
		// — but not /news/feeders/.
		return 1 === preg_match( '#(^|/)feed(/|$)#', $path );
	}

	/**
	 * This site's host (lazy-resolved, origin-pinned).
	 *
	 * @return string
	 */
	private function home_host() {
		if ( null === $this->home_host ) {
			$host            = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
			$this->home_host = is_string( $host ) ? $host : '';
		}

		return $this->home_host;
	}
}
