<?php
/**
 * Normalised SEO signals extracted from a page's HTML head.
 *
 * @package WakaLang
 */

namespace WakaLang\Seo;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable, provider-agnostic value object holding the SEO signals a page emits
 * in its `<head>` — regardless of whether WordPress core, Yoast, Rank Math or an
 * unknown plugin produced them (issue #289 acceptance: "provider/plugin別ではなく
 * 正規化したdiagnostic resultを返す").
 *
 * Every list is de-duplicated on construction so a caller can tell "one canonical"
 * from "two conflicting canonicals" by counting. Values are stored verbatim (URLs
 * and language tags only — no page content), so this object is safe to serialise
 * onto every diagnostic surface.
 */
class SeoHeadSignals {

	/**
	 * Canonical hrefs (`<link rel="canonical">`).
	 *
	 * @var string[]
	 */
	private $canonical_urls;

	/**
	 * `og:url` values.
	 *
	 * @var string[]
	 */
	private $og_urls;

	/**
	 * `og:locale` value, or '' when absent.
	 *
	 * @var string
	 */
	private $og_locale;

	/**
	 * `og:locale:alternate` values.
	 *
	 * @var string[]
	 */
	private $og_locale_alternates;

	/**
	 * `twitter:url` values.
	 *
	 * @var string[]
	 */
	private $twitter_urls;

	/**
	 * Schema.org `url` values (from JSON-LD).
	 *
	 * @var string[]
	 */
	private $schema_urls;

	/**
	 * Schema.org `inLanguage` values (from JSON-LD).
	 *
	 * @var string[]
	 */
	private $schema_in_languages;

	/**
	 * Schema.org `availableLanguage` values (from JSON-LD).
	 *
	 * @var string[]
	 */
	private $schema_available_languages;

	/**
	 * Constructor.
	 *
	 * @param array<string,string[]|string> $data Signal lists keyed by name.
	 */
	public function __construct( array $data = array() ) {
		$this->canonical_urls             = $this->normalize_list( $data, 'canonical_urls' );
		$this->og_urls                    = $this->normalize_list( $data, 'og_urls' );
		$this->og_locale                  = isset( $data['og_locale'] ) ? trim( (string) $data['og_locale'] ) : '';
		$this->og_locale_alternates       = $this->normalize_list( $data, 'og_locale_alternates' );
		$this->twitter_urls               = $this->normalize_list( $data, 'twitter_urls' );
		$this->schema_urls                = $this->normalize_list( $data, 'schema_urls' );
		$this->schema_in_languages        = $this->normalize_list( $data, 'schema_in_languages' );
		$this->schema_available_languages = $this->normalize_list( $data, 'schema_available_languages' );
	}

	/**
	 * Canonical hrefs.
	 *
	 * @return string[]
	 */
	public function canonical_urls() {
		return $this->canonical_urls;
	}

	/**
	 * `og:url` values.
	 *
	 * @return string[]
	 */
	public function og_urls() {
		return $this->og_urls;
	}

	/**
	 * `og:locale` value ('' when absent).
	 *
	 * @return string
	 */
	public function og_locale() {
		return $this->og_locale;
	}

	/**
	 * `og:locale:alternate` values.
	 *
	 * @return string[]
	 */
	public function og_locale_alternates() {
		return $this->og_locale_alternates;
	}

	/**
	 * `twitter:url` values.
	 *
	 * @return string[]
	 */
	public function twitter_urls() {
		return $this->twitter_urls;
	}

	/**
	 * Schema.org `url` values.
	 *
	 * @return string[]
	 */
	public function schema_urls() {
		return $this->schema_urls;
	}

	/**
	 * Schema.org `inLanguage` values.
	 *
	 * @return string[]
	 */
	public function schema_in_languages() {
		return $this->schema_in_languages;
	}

	/**
	 * Schema.org `availableLanguage` values.
	 *
	 * @return string[]
	 */
	public function schema_available_languages() {
		return $this->schema_available_languages;
	}

	/**
	 * Trim, drop empties and de-duplicate a named list from the input array.
	 *
	 * @param array<string,mixed> $data Input.
	 * @param string              $key  List key.
	 * @return string[]
	 */
	private function normalize_list( array $data, $key ) {
		if ( ! isset( $data[ $key ] ) || ! is_array( $data[ $key ] ) ) {
			return array();
		}

		$out = array();
		foreach ( $data[ $key ] as $value ) {
			$value = trim( (string) $value );
			if ( '' !== $value && ! in_array( $value, $out, true ) ) {
				$out[] = $value;
			}
		}

		return $out;
	}
}
