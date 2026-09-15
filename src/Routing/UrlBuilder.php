<?php
/**
 * Builds language-prefixed URLs.
 *
 * @package WakaLang
 */

namespace WakaLang\Routing;

use WakaLang\Frontend\HomeUrlFilter;
use WakaLang\Infrastructure\Options;
use WakaLang\Language\LanguagePrefix;
use WakaLang\Language\LanguageRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Produces a URL that points at a given language version (prefix_all mode).
 */
class UrlBuilder {

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $repository;

	/**
	 * Options gateway.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Constructor.
	 *
	 * @param LanguageRepository $repository Language registry.
	 * @param Options|null       $options    Options gateway.
	 */
	public function __construct( LanguageRepository $repository, ?Options $options = null ) {
		$this->repository = $repository;
		$this->options    = $options ? $options : new Options();
	}

	/**
	 * Return $url rewritten to carry the prefix of $language_code.
	 *
	 * Any existing known language prefix is replaced. Unknown/disabled target
	 * languages return the original URL unchanged.
	 *
	 * @param string $url           Source URL or path.
	 * @param string $language_code Target language code.
	 * @return string
	 */
	public function build( $url, $language_code ) {
		$language = $this->repository->get( $language_code );

		if ( null === $language || ! $language->is_enabled() ) {
			return $url;
		}

		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) ) {
			return $url;
		}

		$path = isset( $parts['path'] ) ? $parts['path'] : '/';
		$path = $this->strip_known_prefix( $path );

		if ( $this->is_unprefixed_default( $language->code() ) ) {
			return $this->rebuild( $parts, $path );
		}

		$rest = ( '/' === $path ) ? '/' : $path;
		$path = '/' . LanguagePrefix::for_language( $language ) . $rest;

		return $this->rebuild( $parts, $path );
	}

	/**
	 * The home URL of a language (`/{prefix}/`), or '' for an unknown/disabled one.
	 *
	 * Shared by the switcher fallback and the internal-link fallback so both
	 * resolve a "language home" identically (PRODUCT_SPEC §4.1 / §7.3).
	 *
	 * Built via {@see HomeUrlFilter::raw_home_url()}, not a plain `home_url()`
	 * call: {@see HomeUrlFilter} re-localizes any *unprefixed* path it is given
	 * to the current visitor's language, which is exactly wrong here when the
	 * caller is asking for a *different* language's home (e.g. resolving the
	 * hidden-default-prefix language's `/` home while browsing `/en/` — see
	 * Issue #679). The already-correct target prefix built below must reach
	 * `home_url()` verbatim.
	 *
	 * @param string $language_code Target language code.
	 * @return string
	 */
	public function home( $language_code ) {
		$language = $this->repository->get( $language_code );

		if ( null === $language || ! $language->is_enabled() ) {
			return '';
		}

		$prefix = LanguagePrefix::for_language( $language );
		$path   = $this->is_unprefixed_default( $language->code() )
			? '/'
			: '/' . ( '' !== $prefix ? $prefix . '/' : '' );

		return HomeUrlFilter::raw_home_url( $path );
	}

	/**
	 * Remove a leading known language prefix from a path.
	 *
	 * @param string $path Path beginning with '/'.
	 * @return string
	 */
	private function strip_known_prefix( $path ) {
		$trimmed = ltrim( (string) $path, '/' );
		$parts   = explode( '/', $trimmed );
		$first   = $parts[0];

		if ( '' !== $first && null !== $this->prefixed_language_for_segment( $first ) ) {
			array_shift( $parts );

			return '/' . implode( '/', $parts );
		}

		return $path;
	}

	/**
	 * Whether a target language should be represented without a prefix.
	 *
	 * @param string $code Language code.
	 * @return bool
	 */
	private function is_unprefixed_default( $code ) {
		return $this->options->hides_default_prefix() && $code === $this->repository->default_code();
	}

	/**
	 * Find a prefix-routable language for a URL segment.
	 *
	 * @param string $segment First path segment.
	 * @return \WakaLang\Language\Language|null
	 */
	private function prefixed_language_for_segment( $segment ) {
		$language = $this->repository->get_by_prefix( $segment );

		if ( ! $language ) {
			return null;
		}

		if ( $this->is_unprefixed_default( $language->code() ) ) {
			return null;
		}

		return $language;
	}

	/**
	 * Reassemble a URL from wp_parse_url() parts with a replaced path.
	 *
	 * @param array<string,mixed> $parts Parsed URL parts.
	 * @param string              $path  New path.
	 * @return string
	 */
	private function rebuild( array $parts, $path ) {
		$scheme   = isset( $parts['scheme'] ) ? $parts['scheme'] . '://' : '';
		$host     = isset( $parts['host'] ) ? $parts['host'] : '';
		$port     = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		$query    = isset( $parts['query'] ) ? '?' . $parts['query'] : '';
		$fragment = isset( $parts['fragment'] ) ? '#' . $parts['fragment'] : '';
		$origin   = ( '' !== $scheme || '' !== $host ) ? $scheme . $host . $port : '';

		return $origin . $path . $query . $fragment;
	}
}
