<?php
/**
 * Keeps theme/core home_url() output on the current language.
 *
 * @package WakaLang
 */

namespace WakaLang\Frontend;

use WakaLang\Language\LanguageContext;
use WakaLang\Routing\LinkLocalizer;

defined( 'ABSPATH' ) || exit;

/**
 * Filters `home_url` so links a theme builds straight from it — the site
 * logo/title, "Home" custom-menu links, the search form action — carry the
 * current language prefix (PRODUCT_SPEC §1.3 / §7.4 / §7.5). The exclusion policy
 * (external hosts, reserved paths such as wp-json / wp-admin, already-prefixed
 * URLs) lives in LinkLocalizer; this class only wires the hook and supplies the
 * current language.
 *
 * Two properties make this safe where the sibling permalink filters are trivial:
 *
 * - home_url() with no path returns the bare origin ("https://site"), which the
 *   site logo/title link uses verbatim. LinkLocalizer would skip a path-less URL,
 *   so this class first gives the bare origin a root path, then localizes it — the
 *   logo then carries the prefix like every other home link.
 * - A re-entrancy guard is essential: LinkLocalizer resolves this site's host via
 *   home_url( '/' ), which re-fires this very filter. Without the guard that call
 *   would recurse without bound (the host cache is only set once it returns).
 *
 * Callers that need the raw (un-prefixed) home URL — most notably url_to_postid(),
 * which uses home_url() to strip the site root from an arbitrary URL before
 * matching it against rewrite rules — must wrap the call with the static
 * suppress/restore helpers so translation-target resolution is not broken.
 */
class HomeUrlFilter {

	use FrontRequestGuard;

	/**
	 * Whether the filter is globally suppressed (e.g. inside url_to_postid()).
	 *
	 * Callers set this to true, run the code that needs the raw home URL, then
	 * set it back to false. It is static so any instance of the filter (there is
	 * only one in production, but tests may construct several) honours the flag.
	 *
	 * @var bool
	 */
	private static $suppressed = false;

	/**
	 * Suppress the home_url filter for the duration of a callable.
	 *
	 * Usage:
	 *   $result = HomeUrlFilter::without( static function () { return url_to_postid( $url ); } );
	 *
	 * @param callable $callback Code to run with the filter suppressed.
	 * @return mixed Return value of $callback.
	 */
	public static function without( $callback ) {
		// Calls nest: url_to_postid() runs inside without() and a url_to_postid
		// filter may ask for the raw home URL again (Issue #1123). Restore the
		// outer state instead of switching the filter back on halfway.
		$previous         = self::$suppressed;
		self::$suppressed = true;
		try {
			return $callback();
		} finally {
			self::$suppressed = $previous;
		}
	}

	/**
	 * Reset the class's static state (test seam, Issue #721).
	 *
	 * `without()` clears its own flag in a `finally`, but a fatal/failed test
	 * could still leave it stuck; `WakaLang\Testing\StateReset` clears it in
	 * every test's `set_up()` regardless.
	 *
	 * @return void
	 */
	public static function reset_for_tests() {
		self::$suppressed = false;
	}

	/**
	 * The site's raw `home_url( $path )`, immune to this filter's own
	 * relocalization — for a caller that has already built a specific target
	 * language's path itself (e.g. {@see \WakaLang\Routing\UrlBuilder::home()}),
	 * where relocalizing to the *current visitor's* language would silently
	 * overwrite the intended target (Issue #679).
	 *
	 * @param string $path Path to resolve (default the bare site root).
	 * @return string
	 */
	public static function raw_home_url( $path = '/' ) {
		return (string) self::without(
			static function () use ( $path ) {
				return home_url( $path );
			}
		);
	}

	/**
	 * URL localizer (prefix + exclusion policy).
	 *
	 * @var LinkLocalizer
	 */
	private $localizer;

	/**
	 * Current-language context.
	 *
	 * @var LanguageContext
	 */
	private $context;

	/**
	 * Whether a localization is in progress (re-entrancy guard).
	 *
	 * @var bool
	 */
	private $localizing = false;

	/**
	 * Constructor.
	 *
	 * @param LinkLocalizer   $localizer URL localizer.
	 * @param LanguageContext $context   Current-language context.
	 */
	public function __construct( LinkLocalizer $localizer, LanguageContext $context ) {
		$this->localizer = $localizer;
		$this->context   = $context;
	}

	/**
	 * Register the home_url filter (front-end requests only).
	 *
	 * @return void
	 */
	public function register() {
		if ( ! $this->is_front_request() ) {
			return;
		}

		add_filter( 'home_url', array( $this, 'filter' ), 10, 1 );
	}

	/**
	 * Localize a home_url() value to the current language.
	 *
	 * Registered with accepted_args=1: only the resolved URL is needed for a
	 * prefix swap, and WordPress passes it first.
	 *
	 * @param string $url Home URL produced by home_url().
	 * @return string
	 */
	public function filter( $url ) {
		// Callers that need the raw home URL (e.g. url_to_postid()) suppress the
		// filter via the static flag; pass through immediately so their host-
		// stripping logic sees the unmodified site root.
		if ( self::$suppressed ) {
			return $url;
		}

		// LinkLocalizer calls home_url( '/' ) to learn this site's host, which
		// re-enters here; short-circuit so resolution cannot recurse.
		if ( $this->localizing ) {
			return $url;
		}

		$this->localizing = true;

		try {
			$source    = $this->with_home_path( $url );
			$language  = $this->context->get_current_language();
			$localized = $this->is_front_page_permalink( $source )
				? $this->localizer->localize( $source, $language )
				: $this->localizer->localize_prefix( $source, $language );

			// home_url() underpins most of WordPress; never hand back an empty value
			// if a third-party `wakalang_localized_url` filter blanks it — fall back
			// to the original so the site home stays addressable.
			return ( '' === $localized && '' !== $url ) ? $url : $localized;
		} finally {
			$this->localizing = false;
		}
	}

	/**
	 * Give a bare site origin a root path so it is localized as the site home.
	 *
	 * A path-less home_url() returns just "scheme://host[:port]" (the form the
	 * logo/title link uses). Appending '/' lets LinkLocalizer prefix it instead of
	 * skipping it as path-less. Only an origin with no path/query/fragment matches,
	 * and home_url() never yields an external origin, so the rewrite is safe.
	 *
	 * @param string $url Home URL.
	 * @return string
	 */
	private function with_home_path( $url ) {
		if ( 1 === preg_match( '~^https?://[^/?#]+$~i', $url ) ) {
			return $url . '/';
		}

		return $url;
	}

	/**
	 * Whether a URL is the queried static front page's own slug permalink.
	 *
	 * This narrow compatibility path keeps WordPress canonical handling stable
	 * without reverse-resolving every home_url() call on the page (Issue #719).
	 *
	 * @param string $url Candidate home URL.
	 * @return bool
	 */
	private function is_front_page_permalink( $url ) {
		if ( ! function_exists( 'is_front_page' ) || ! is_front_page() || ! function_exists( 'get_queried_object' ) ) {
			return false;
		}

		$object = get_queried_object();
		if ( ! is_object( $object ) || empty( $object->post_name ) ) {
			return false;
		}

		$path = wp_parse_url( (string) $url, PHP_URL_PATH );

		return is_string( $path ) && 0 === strcmp( (string) $object->post_name, basename( rtrim( $path, '/' ) ) );
	}
}
