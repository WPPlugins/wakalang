<?php
/**
 * Detects the visitor's preferred language from the Accept-Language header.
 *
 * @package WakaLang
 */

namespace WakaLang\Language;

defined( 'ABSPATH' ) || exit;

/**
 * Negotiates an enabled language from a browser's `Accept-Language` header.
 *
 * Used to decide the language for a root (`/`) visit when there is no URL prefix
 * to read (PRODUCT_SPEC §2.1 / §7.2). The URL prefix always wins when present;
 * this detector is only consulted for the prefix-less landing, after an explicit
 * switch / cookie and before the site default.
 *
 * Matching honours the header's quality (`q`) ordering, prefers an exact code or
 * locale match over a primary-subtag match, and only ever returns an *enabled*
 * language. A missing/unmatched header yields '' so the caller falls through to
 * the site default.
 */
class BrowserLanguageDetector {

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $repository;

	/**
	 * Constructor.
	 *
	 * @param LanguageRepository $repository Language registry.
	 */
	public function __construct( LanguageRepository $repository ) {
		$this->repository = $repository;
	}

	/**
	 * The best enabled language code for an `Accept-Language` header value.
	 *
	 * @param string $header Raw Accept-Language header value.
	 * @return string Enabled language code, or '' when none is acceptable.
	 */
	public function detect( $header ) {
		$enabled = $this->repository->enabled();
		if ( empty( $enabled ) ) {
			return '';
		}

		foreach ( $this->parse_accepted( (string) $header ) as $tag ) {
			$match = $this->match_tag( $tag, $enabled );

			if ( '' !== $match ) {
				return $match;
			}
		}

		return '';
	}

	/**
	 * The best enabled language code for the current request's header.
	 *
	 * @return string Enabled language code, or '' when none is acceptable.
	 */
	public function detect_from_request() {
		$header = isset( $_SERVER['HTTP_ACCEPT_LANGUAGE'] )
			? sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) )
			: '';

		return $this->detect( $header );
	}

	/**
	 * Parse a header into accepted language tags, highest quality first.
	 *
	 * Tags with `q=0` are dropped (explicitly not acceptable). Equal-quality tags
	 * keep their listed order — PHP's usort is not stable before 8.0, so the
	 * original index is the tiebreaker. Tags are returned lower-cased.
	 *
	 * @param string $header Raw header value.
	 * @return string[] Accepted tags (lower-case), most preferred first.
	 */
	private function parse_accepted( $header ) {
		$ranked = array();
		$index  = 0;

		foreach ( explode( ',', $header ) as $part ) {
			$segments = explode( ';', $part );
			$tag      = strtolower( trim( array_shift( $segments ) ) );

			if ( '' === $tag ) {
				continue;
			}

			$quality = $this->quality_of( $segments );
			if ( $quality <= 0.0 ) {
				continue;
			}

			$ranked[] = array(
				'tag'     => $tag,
				'quality' => $quality,
				'index'   => $index++,
			);
		}

		usort(
			$ranked,
			static function ( array $a, array $b ) {
				if ( $a['quality'] === $b['quality'] ) {
					return $a['index'] <=> $b['index'];
				}

				return $b['quality'] <=> $a['quality'];
			}
		);

		return array_column( $ranked, 'tag' );
	}

	/**
	 * The quality weight from a tag's parameters (default 1.0).
	 *
	 * An absent or unparseable `q` is treated as the default 1.0.
	 *
	 * @param string[] $segments Parameter segments after the tag (e.g. "q=0.8").
	 * @return float Quality in the range [0.0, 1.0].
	 */
	private function quality_of( array $segments ) {
		foreach ( $segments as $segment ) {
			$pair = explode( '=', $segment, 2 );

			if ( 2 === count( $pair ) && 'q' === strtolower( trim( $pair[0] ) ) ) {
				$value = trim( $pair[1] );

				if ( is_numeric( $value ) ) {
					return min( 1.0, max( 0.0, (float) $value ) );
				}

				return 1.0;
			}
		}

		return 1.0;
	}

	/**
	 * Resolve a single accepted tag to an enabled language code, or ''.
	 *
	 * An exact code/locale match is preferred over a primary-subtag match; a
	 * wildcard (`*`) falls back to the site default.
	 *
	 * @param string     $tag     Lower-case accepted tag.
	 * @param Language[] $enabled Enabled languages.
	 * @return string Language code, or '' when the tag matches nothing.
	 */
	private function match_tag( $tag, array $enabled ) {
		if ( '*' === $tag ) {
			return $this->repository->default_code();
		}

		// Exact: the tag equals a code or a normalised locale ("en_US" → "en-us").
		foreach ( $enabled as $language ) {
			if ( strtolower( $language->code() ) === $tag || $this->normalize_locale( $language->locale() ) === $tag ) {
				return $language->code();
			}
		}

		// Primary subtag: "en-gb" → "en" matches the "en" code or locale primary.
		$primary = $this->primary_subtag( $tag );

		foreach ( $enabled as $language ) {
			$code           = strtolower( $language->code() );
			$locale_primary = $this->primary_subtag( $this->normalize_locale( $language->locale() ) );

			if ( $primary === $code || $primary === $locale_primary ) {
				return $language->code();
			}
		}

		return '';
	}

	/**
	 * Lower-case a WordPress locale with hyphen separators ("en_US" → "en-us").
	 *
	 * @param string $locale WordPress locale.
	 * @return string
	 */
	private function normalize_locale( $locale ) {
		return strtolower( str_replace( '_', '-', (string) $locale ) );
	}

	/**
	 * The primary subtag of a language tag ("en-gb" → "en").
	 *
	 * @param string $tag Language tag.
	 * @return string
	 */
	private function primary_subtag( $tag ) {
		$parts = explode( '-', (string) $tag );

		return $parts[0];
	}
}
