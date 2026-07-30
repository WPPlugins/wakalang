<?php
/**
 * Front-end observer of the page's real SEO output (no external requests).
 *
 * @package WakaLang
 */

namespace WakaLang\Seo;

use WakaLang\Language\LanguageContext;
use WakaLang\Language\LanguageRepository;
use WakaLang\Routing\UrlBuilder;

defined( 'ABSPATH' ) || exit;

/**
 * Observes the SEO tags the current front-end page actually emits and records
 * whether they match the current language (issue #289).
 *
 * It captures the site's own `<head>` with output buffering during `wp_head`
 * (bracketing every other `wp_head` callback), so it works for any provider —
 * WordPress core, Yoast, Rank Math or an unknown SEO plugin — and makes **no
 * external network request** (PRODUCT_SPEC §2.3; enforced by the security
 * invariants test). It is strictly read-only: the captured buffer is echoed back
 * byte-for-byte; only a secrets-free {@see SeoConsistencyStore} observation is
 * written.
 *
 * A language is re-observed at most once per {@see SeoConsistencyStore::REFRESH_TTL},
 * so all but the first request per language per interval skips capturing entirely
 * — one `get_transient`, then nothing (PRODUCT_SPEC §14.4).
 */
class SeoConsistencyProbe {

	/**
	 * Current-language context.
	 *
	 * @var LanguageContext
	 */
	private $context;

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $languages;

	/**
	 * Language-aware URL builder (used to derive the prefix map — no I/O).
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
	 * Whether the head buffer is currently open (guards finish_capture()).
	 *
	 * @var bool
	 */
	private $capturing = false;

	/**
	 * Constructor.
	 *
	 * @param LanguageContext             $context     Current-language context.
	 * @param LanguageRepository          $languages   Language registry.
	 * @param UrlBuilder                  $url_builder Language-aware URL builder.
	 * @param SeoConsistencyStore         $store       Observation store.
	 * @param SeoHeadParser|null          $parser      Head parser.
	 * @param SeoConsistencyAnalyzer|null $analyzer    Consistency analyzer.
	 */
	public function __construct( LanguageContext $context, LanguageRepository $languages, UrlBuilder $url_builder, SeoConsistencyStore $store, ?SeoHeadParser $parser = null, ?SeoConsistencyAnalyzer $analyzer = null ) {
		$this->context     = $context;
		$this->languages   = $languages;
		$this->url_builder = $url_builder;
		$this->store       = $store;
		$this->parser      = $parser ? $parser : new SeoHeadParser();
		$this->analyzer    = $analyzer ? $analyzer : new SeoConsistencyAnalyzer();
	}

	/**
	 * Register the front-end capture (no-op in admin).
	 *
	 * @return void
	 */
	public function register() {
		if ( is_admin() ) {
			return;
		}

		add_action( 'wp_head', array( $this, 'start_capture' ), PHP_INT_MIN );
		add_action( 'wp_head', array( $this, 'finish_capture' ), PHP_INT_MAX );
	}

	/**
	 * Open a buffer around wp_head when this language is due for re-observation.
	 *
	 * @return void
	 */
	public function start_capture() {
		if ( ! $this->should_sample() ) {
			return;
		}

		$this->capturing = true;
		ob_start();
	}

	/**
	 * Close the buffer, echo it unchanged, and record the observation.
	 *
	 * @return void
	 */
	public function finish_capture() {
		if ( ! $this->capturing ) {
			return;
		}

		$this->capturing = false;
		$head            = (string) ob_get_clean();

		// Read-only: emit the captured head verbatim.
		echo $head; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- passthrough of the site's own already-escaped head output.

		$this->observe( $head );
	}

	/**
	 * Whether the current request should be sampled.
	 *
	 * @return bool
	 */
	private function should_sample() {
		$enabled = $this->languages->enabled();
		if ( count( $enabled ) < 2 ) {
			return false;
		}

		$current = $this->context->get_current_language();

		return ! $this->store->page_is_fresh( $current );
	}

	/**
	 * Parse, analyse and record the captured head for the current language.
	 *
	 * @param string $head Captured head HTML.
	 * @return void
	 */
	private function observe( $head ) {
		$current  = $this->context->get_current_language();
		$language = $this->languages->get( $current );
		if ( null === $language ) {
			return;
		}

		$signals     = $this->parser->parse( $head );
		$url         = $this->current_url();
		$expectation = new SeoExpectation( $current, $language->locale(), $url, $this->prefix_map() );
		$issues      = $this->analyzer->analyze( $signals, $expectation );

		$this->store->record( $current, $issues );
	}

	/**
	 * The current request URL (host + path only), for the observation target.
	 *
	 * @return string
	 */
	private function current_url() {
		$request = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/';
		$path    = (string) wp_parse_url( (string) $request, PHP_URL_PATH );

		return esc_url_raw( home_url( '' === $path ? '/' : $path ) );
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
