<?php
/**
 * Turns one language's captured `<head>` into a recorded consistency observation.
 *
 * @package WakaLang
 */

namespace WakaLang\Seo;

use WakaLang\Language\LanguageRepository;
use WakaLang\Routing\UrlBuilder;

defined( 'ABSPATH' ) || exit;

/**
 * The request-agnostic half of the multilingual SEO consistency diagnostic
 * (issue #289): given a language code and the HTML that language's front-end
 * page emitted in its `<head>`, it parses the signals, compares them against the
 * language's expectation and records the result in {@see SeoConsistencyStore}.
 *
 * It deliberately knows nothing about *which* request supplied the head. That is
 * what let the update trigger move off the front end (issue #436): the head is
 * now fetched by the admin's own browser while an administrator looks at a
 * screen that displays the diagnostic (see
 * {@see \WakaLang\Admin\SeoConsistencyScanController}), so an ordinary front-end
 * GET runs none of this code and writes no option — the old front-end probe
 * charged the whole capture-parse-write cost to whichever visitor happened to
 * cross the refresh interval, and under a full-page cache that visitor might
 * never arrive.
 *
 * The observed page is each language's home URL, resolved server-side from the
 * language registry ({@see UrlBuilder::home()}) rather than taken from the
 * caller, so a posted head can never be attributed to an off-site URL.
 *
 * No external network request: the head arrives from a same-origin fetch made by
 * the administrator's browser (PRODUCT_SPEC §2.3).
 */
class SeoConsistencyObserver {

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $languages;

	/**
	 * Language-aware URL builder (no I/O — it only builds URLs).
	 *
	 * @var UrlBuilder
	 */
	private $url_builder;

	/**
	 * Observation store.
	 *
	 * @var SeoConsistencyStore
	 */
	private $store;

	/**
	 * Head parser.
	 *
	 * @var SeoHeadParser
	 */
	private $parser;

	/**
	 * Consistency analyzer.
	 *
	 * @var SeoConsistencyAnalyzer
	 */
	private $analyzer;

	/**
	 * Constructor.
	 *
	 * @param LanguageRepository          $languages   Language registry.
	 * @param UrlBuilder                  $url_builder Language-aware URL builder.
	 * @param SeoConsistencyStore         $store       Observation store.
	 * @param SeoHeadParser|null          $parser      Head parser.
	 * @param SeoConsistencyAnalyzer|null $analyzer    Consistency analyzer.
	 */
	public function __construct( LanguageRepository $languages, UrlBuilder $url_builder, SeoConsistencyStore $store, ?SeoHeadParser $parser = null, ?SeoConsistencyAnalyzer $analyzer = null ) {
		$this->languages   = $languages;
		$this->url_builder = $url_builder;
		$this->store       = $store;
		$this->parser      = $parser ? $parser : new SeoHeadParser();
		$this->analyzer    = $analyzer ? $analyzer : new SeoConsistencyAnalyzer();
	}

	/**
	 * The languages whose observation is missing or older than the refresh
	 * interval, each with the front-end URL to observe.
	 *
	 * Empty on a single-language site: consistency between languages is the whole
	 * point of the diagnostic.
	 *
	 * @return array<int,array<string,string>> List of `language` / `url` pairs.
	 */
	public function due_targets() {
		$enabled = $this->languages->enabled();

		if ( count( $enabled ) < 2 ) {
			return array();
		}

		$targets = array();

		foreach ( $enabled as $language ) {
			if ( $this->store->page_is_fresh( $language->code() ) ) {
				continue;
			}

			$url = $this->url_builder->home( $language->code() );

			if ( '' === $url ) {
				continue;
			}

			$targets[] = array(
				'language' => $language->code(),
				'url'      => $url,
			);
		}

		return $targets;
	}

	/**
	 * Parse, analyse and record one language's head.
	 *
	 * @param string $language_code Language code the head was fetched for.
	 * @param string $head          Captured head HTML.
	 * @return bool Whether an observation was recorded.
	 */
	public function observe( $language_code, $head ) {
		$language = $this->languages->get( (string) $language_code );

		if ( null === $language || ! $language->is_enabled() ) {
			return false;
		}

		$url = $this->url_builder->home( $language->code() );

		if ( '' === $url ) {
			return false;
		}

		$signals     = $this->parser->parse( (string) $head );
		$expectation = new SeoExpectation( $language->code(), $language->locale(), $url, $this->prefix_map() );

		$this->store->record( $language->code(), $this->analyzer->analyze( $signals, $expectation ) );

		return true;
	}

	/**
	 * URL first-path-segment → language-code map for every enabled language,
	 * derived from each language's home URL so classification uses UrlBuilder's
	 * exact prefix algorithm. No I/O — it only builds URLs.
	 *
	 * @return array<string,string>
	 */
	private function prefix_map() {
		$map = array();

		foreach ( $this->languages->enabled() as $language ) {
			$segment         = SeoExpectation::first_path_segment( $this->url_builder->home( $language->code() ) );
			$map[ $segment ] = $language->code();
		}

		return $map;
	}
}
