<?php
/**
 * The SEO signals a single language's page is expected to carry.
 *
 * @package WakaLang
 */

namespace WakaLang\Seo;

defined( 'ABSPATH' ) || exit;

/**
 * Describes, for one language, what a page's SEO output should say so
 * {@see SeoConsistencyAnalyzer} can compare detected vs expected (issue #289).
 *
 * The `prefix_map` (URL first-path-segment → language code) is the single source
 * of truth for deciding which language a URL "belongs to"; it is built from
 * {@see \WakaLang\Routing\UrlBuilder}'s own home URLs so the classification uses
 * the exact prefix algorithm the front end uses (prefix_all vs hide-default). A
 * bare-root URL (no leading language segment) is attributed to the language whose
 * segment is '' — the unprefixed default when that mode is on.
 */
class SeoExpectation {

	/**
	 * Language code this page targets.
	 *
	 * @var string
	 */
	private $language_code;

	/**
	 * Expected locale for `og:locale` (e.g. `en_US`).
	 *
	 * @var string
	 */
	private $expected_locale;

	/**
	 * The absolute URL that was fetched (the diagnostic target).
	 *
	 * @var string
	 */
	private $page_url;

	/**
	 * URL first-path-segment → language code, for every enabled language.
	 *
	 * @var array<string,string>
	 */
	private $prefix_map;

	/**
	 * Constructor.
	 *
	 * @param string               $language_code   Target language code.
	 * @param string               $expected_locale Expected `og:locale` (e.g. `en_US`).
	 * @param string               $page_url        Absolute fetched URL.
	 * @param array<string,string> $prefix_map      Segment → language-code map.
	 */
	public function __construct( $language_code, $expected_locale, $page_url, array $prefix_map ) {
		$this->language_code   = (string) $language_code;
		$this->expected_locale = (string) $expected_locale;
		$this->page_url        = (string) $page_url;
		$this->prefix_map      = $prefix_map;
	}

	/**
	 * Target language code.
	 *
	 * @return string
	 */
	public function language_code() {
		return $this->language_code;
	}

	/**
	 * Expected locale.
	 *
	 * @return string
	 */
	public function expected_locale() {
		return $this->expected_locale;
	}

	/**
	 * The fetched URL (diagnostic target).
	 *
	 * @return string
	 */
	public function page_url() {
		return $this->page_url;
	}

	/**
	 * The language a URL belongs to, by its first path segment, or '' if unknown.
	 *
	 * @param string $url URL (absolute or relative).
	 * @return string
	 */
	public function language_of_url( $url ) {
		$segment = self::first_path_segment( $url );

		if ( isset( $this->prefix_map[ $segment ] ) ) {
			return $this->prefix_map[ $segment ];
		}

		// A path whose first segment is not a language prefix belongs to the
		// unprefixed default language, when one exists.
		return isset( $this->prefix_map[''] ) ? $this->prefix_map[''] : '';
	}

	/**
	 * The first path segment of a URL ('' for a bare root), used to classify the
	 * URL's language prefix. Shared with {@see SeoConsistencyObserver::prefix_map()}
	 * so both build the segment key the same way.
	 *
	 * @param string $url URL (absolute or relative).
	 * @return string
	 */
	public static function first_path_segment( $url ) {
		$path    = (string) wp_parse_url( (string) $url, PHP_URL_PATH );
		$trimmed = trim( $path, '/' );

		return '' === $trimmed ? '' : explode( '/', $trimmed )[0];
	}

	/**
	 * Whether a URL is in this expectation's language.
	 *
	 * @param string $url URL to classify.
	 * @return bool
	 */
	public function url_matches_language( $url ) {
		if ( '' === trim( (string) $url ) ) {
			return false;
		}

		return $this->language_of_url( $url ) === $this->language_code;
	}

	/**
	 * Whether a locale/language tag is consistent with this language.
	 *
	 * Comparison is lenient: `en`, `en-US`, `en_US` all match an expected `en_US`,
	 * because SEO plugins vary between BCP-47 (`en-US`) and gettext (`en_US`) and
	 * some emit only the primary subtag.
	 *
	 * @param string $tag Detected locale or language tag.
	 * @return bool
	 */
	public function locale_matches( $tag ) {
		$detected = $this->primary_subtag( $tag );
		if ( '' === $detected ) {
			return false;
		}

		return $detected === $this->primary_subtag( $this->expected_locale )
			|| $detected === $this->primary_subtag( $this->language_code );
	}

	/**
	 * Lower-cased primary subtag of a locale/language tag (`en_US`/`en-us` → `en`).
	 *
	 * @param string $tag Locale or language tag.
	 * @return string
	 */
	private function primary_subtag( $tag ) {
		$tag = strtolower( str_replace( '-', '_', trim( (string) $tag ) ) );
		if ( '' === $tag ) {
			return '';
		}

		$parts = explode( '_', $tag );

		return $parts[0];
	}
}
