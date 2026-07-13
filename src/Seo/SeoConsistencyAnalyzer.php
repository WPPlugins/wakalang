<?php
/**
 * Compares parsed SEO signals against a language's expectation.
 *
 * @package WakaLang
 */

namespace WakaLang\Seo;

defined( 'ABSPATH' ) || exit;

/**
 * The heart of the multilingual SEO consistency diagnostic (issue #289).
 *
 * Given the {@see SeoHeadSignals} a page emitted and the {@see SeoExpectation}
 * for its language, it returns a normalised list of issues — each a complete,
 * presentation-ready record carrying the kind, a headline label, the target URL,
 * the detected value, the expected value, a severity and human-readable evidence
 * — regardless of which SEO plugin produced the markup (acceptance:
 * "provider/plugin別ではなく正規化したdiagnostic result"). Pure: no I/O, no side
 * effects, and it owns the whole issue vocabulary so a consumer never needs
 * per-kind knowledge.
 *
 * A canonical that points at a different language is `critical` (search engines
 * would collapse `/en/…` and `/ja/…` into one indexed URL); every other
 * mismatch is `recommended`.
 */
class SeoConsistencyAnalyzer {

	const CRITICAL    = 'critical';
	const RECOMMENDED = 'recommended';

	/**
	 * Analyse one page's signals.
	 *
	 * @param SeoHeadSignals $signals  Parsed head signals.
	 * @param SeoExpectation $expected Language expectation.
	 * @return array<int,array<string,string>> List of issue arrays.
	 */
	public function analyze( SeoHeadSignals $signals, SeoExpectation $expected ) {
		$issues = array();

		$this->check_canonical( $signals, $expected, $issues );
		$this->check_og( $signals, $expected, $issues );
		$this->check_twitter( $signals, $expected, $issues );
		$this->check_schema( $signals, $expected, $issues );

		return $issues;
	}

	/**
	 * Canonical: exactly one, and it must keep this language's prefix.
	 *
	 * @param SeoHeadSignals                  $signals  Signals.
	 * @param SeoExpectation                  $expected Expectation.
	 * @param array<int,array<string,string>> $issues   Accumulator (by reference).
	 * @return void
	 */
	private function check_canonical( SeoHeadSignals $signals, SeoExpectation $expected, array &$issues ) {
		$canonicals = $signals->canonical_urls();

		if ( empty( $canonicals ) ) {
			$issues[] = $this->issue(
				'canonical_missing',
				self::RECOMMENDED,
				__( 'Canonical URL missing', 'wakalang' ),
				$expected->page_url(),
				'',
				$expected->page_url(),
				__( 'No canonical URL was found. Add a self-canonical so each language has its own indexed URL.', 'wakalang' )
			);

			return;
		}

		if ( count( $canonicals ) > 1 ) {
			$issues[] = $this->issue(
				'canonical_duplicate',
				self::RECOMMENDED,
				__( 'Conflicting canonical URLs', 'wakalang' ),
				$expected->page_url(),
				implode( ', ', $canonicals ),
				__( 'a single canonical URL', 'wakalang' ),
				__( 'Multiple canonical URLs were found. Conflicting canonicals confuse search engines; keep exactly one per page.', 'wakalang' )
			);
		}

		$this->check_url_language(
			$canonicals,
			$expected,
			$issues,
			'canonical_language',
			self::CRITICAL,
			__( 'Canonical URL in the wrong language', 'wakalang' ),
			/* translators: 1: detected canonical URL, 2: expected language code. */
			__( 'The canonical URL %1$s is not in the %2$s language. Search engines may merge the translations into one indexed URL.', 'wakalang' )
		);
	}

	/**
	 * Open Graph: og:url language, og:locale and og:locale:alternate.
	 *
	 * @param SeoHeadSignals                  $signals  Signals.
	 * @param SeoExpectation                  $expected Expectation.
	 * @param array<int,array<string,string>> $issues   Accumulator (by reference).
	 * @return void
	 */
	private function check_og( SeoHeadSignals $signals, SeoExpectation $expected, array &$issues ) {
		$this->check_url_language(
			$signals->og_urls(),
			$expected,
			$issues,
			'og_url_language',
			self::RECOMMENDED,
			__( 'og:url in the wrong language', 'wakalang' ),
			/* translators: 1: detected og:url, 2: expected language code. */
			__( 'og:url %1$s is not in the %2$s language, so shares link to the wrong language version.', 'wakalang' )
		);

		$locale = $signals->og_locale();
		if ( '' !== $locale && ! $expected->locale_matches( $locale ) ) {
			$issues[] = $this->issue(
				'og_locale',
				self::RECOMMENDED,
				__( 'og:locale mismatch', 'wakalang' ),
				$expected->page_url(),
				$locale,
				$expected->expected_locale(),
				sprintf(
					/* translators: 1: detected og:locale, 2: expected locale. */
					__( 'og:locale is %1$s but this page is in %2$s.', 'wakalang' ),
					$locale,
					$expected->expected_locale()
				)
			);
		}

		// og:locale:alternate should list the OTHER languages, never the page's own
		// locale — self-listing is a common Yoast misconfiguration.
		foreach ( $signals->og_locale_alternates() as $alternate ) {
			if ( $expected->locale_matches( $alternate ) ) {
				$issues[] = $this->issue(
					'og_locale_self_alternate',
					self::RECOMMENDED,
					__( 'og:locale:alternate lists this page’s own locale', 'wakalang' ),
					$expected->page_url(),
					$alternate,
					$expected->expected_locale(),
					sprintf(
						/* translators: 1: detected og:locale:alternate, 2: expected locale. */
						__( 'og:locale:alternate lists %1$s, which is this page’s own locale (%2$s). Alternates should name the other languages only.', 'wakalang' ),
						$alternate,
						$expected->expected_locale()
					)
				);
			}
		}
	}

	/**
	 * Twitter Card: twitter:url language.
	 *
	 * @param SeoHeadSignals                  $signals  Signals.
	 * @param SeoExpectation                  $expected Expectation.
	 * @param array<int,array<string,string>> $issues   Accumulator (by reference).
	 * @return void
	 */
	private function check_twitter( SeoHeadSignals $signals, SeoExpectation $expected, array &$issues ) {
		$this->check_url_language(
			$signals->twitter_urls(),
			$expected,
			$issues,
			'twitter_url_language',
			self::RECOMMENDED,
			__( 'twitter:url in the wrong language', 'wakalang' ),
			/* translators: 1: detected twitter:url, 2: expected language code. */
			__( 'twitter:url %1$s is not in the %2$s language.', 'wakalang' )
		);
	}

	/**
	 * Schema.org: url language, inLanguage and availableLanguage.
	 *
	 * @param SeoHeadSignals                  $signals  Signals.
	 * @param SeoExpectation                  $expected Expectation.
	 * @param array<int,array<string,string>> $issues   Accumulator (by reference).
	 * @return void
	 */
	private function check_schema( SeoHeadSignals $signals, SeoExpectation $expected, array &$issues ) {
		$this->check_url_language(
			$signals->schema_urls(),
			$expected,
			$issues,
			'schema_url_language',
			self::RECOMMENDED,
			__( 'Schema.org url in the wrong language', 'wakalang' ),
			/* translators: 1: detected schema url, 2: expected language code. */
			__( 'A Schema.org url %1$s is not in the %2$s language.', 'wakalang' )
		);

		foreach ( $signals->schema_in_languages() as $in_language ) {
			if ( ! $expected->locale_matches( $in_language ) ) {
				$issues[] = $this->issue(
					'schema_in_language',
					self::RECOMMENDED,
					__( 'Schema.org inLanguage mismatch', 'wakalang' ),
					$expected->page_url(),
					$in_language,
					$expected->expected_locale(),
					sprintf(
						/* translators: 1: detected inLanguage, 2: expected locale. */
						__( 'Schema.org inLanguage is %1$s but this page is in %2$s.', 'wakalang' ),
						$in_language,
						$expected->expected_locale()
					)
				);
			}
		}

		// If a schema declares the languages it offers, this page's own language
		// should be among them.
		$available = $signals->schema_available_languages();
		if ( ! empty( $available ) && ! $this->any_matches_language( $available, $expected ) ) {
			$issues[] = $this->issue(
				'schema_available_language_missing',
				self::RECOMMENDED,
				__( 'Schema.org availableLanguage omits this page’s language', 'wakalang' ),
				$expected->page_url(),
				implode( ', ', $available ),
				$expected->expected_locale(),
				sprintf(
					/* translators: 1: detected availableLanguage list, 2: expected language code. */
					__( 'Schema.org availableLanguage lists %1$s but not this page’s language (%2$s).', 'wakalang' ),
					implode( ', ', $available ),
					$expected->language_code()
				)
			);
		}
	}

	/**
	 * Flag every URL in a list that is not in this language.
	 *
	 * @param string[]                        $urls     URLs to classify.
	 * @param SeoExpectation                  $expected Expectation.
	 * @param array<int,array<string,string>> $issues   Accumulator (by reference).
	 * @param string                          $kind     Issue kind slug.
	 * @param string                          $severity Severity constant.
	 * @param string                          $label    Headline.
	 * @param string                          $template `sprintf` message: %1$s = URL, %2$s = language.
	 * @return void
	 */
	private function check_url_language( array $urls, SeoExpectation $expected, array &$issues, $kind, $severity, $label, $template ) {
		foreach ( $urls as $url ) {
			if ( ! $expected->url_matches_language( $url ) ) {
				$issues[] = $this->issue(
					$kind,
					$severity,
					$label,
					$expected->page_url(),
					$url,
					$expected->page_url(),
					sprintf( $template, $url, $expected->language_code() )
				);
			}
		}
	}

	/**
	 * Whether any language tag in a list is consistent with the expectation.
	 *
	 * @param string[]       $tags     Language tags.
	 * @param SeoExpectation $expected Expectation.
	 * @return bool
	 */
	private function any_matches_language( array $tags, SeoExpectation $expected ) {
		foreach ( $tags as $tag ) {
			if ( $expected->locale_matches( $tag ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Build one complete, presentation-ready issue record.
	 *
	 * @param string $kind     Stable issue slug.
	 * @param string $severity Severity constant.
	 * @param string $label    Short headline.
	 * @param string $target   Target URL.
	 * @param string $detected Detected value.
	 * @param string $expected Expected value.
	 * @param string $message  Human-readable evidence.
	 * @return array<string,string>
	 */
	private function issue( $kind, $severity, $label, $target, $detected, $expected, $message ) {
		return array(
			'kind'     => $kind,
			'severity' => $severity,
			'label'    => $label,
			'target'   => $target,
			'detected' => (string) $detected,
			'expected' => (string) $expected,
			'message'  => $message,
		);
	}
}
