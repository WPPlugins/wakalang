<?php
/**
 * Parses SEO signals out of a page's HTML head.
 *
 * @package WakaLang
 */

namespace WakaLang\Seo;

defined( 'ABSPATH' ) || exit;

/**
 * Turns raw `<head>` HTML into a normalised {@see SeoHeadSignals} (issue #289).
 *
 * Read-only: it inspects markup only, never rewrites front-end output. It reads
 * canonical / Open Graph / Twitter Card `<meta>`/`<link>` tags and Schema.org
 * `application/ld+json` blocks, so it works for any provider — WordPress core,
 * Yoast, Rank Math or an unknown SEO plugin. Attribute order is irrelevant
 * (DOM parsing, not regex). JSON-LD is decoded as JSON, never as XML, so no
 * external-entity (XXE) surface is introduced.
 */
class SeoHeadParser {

	/**
	 * Parse a chunk of head HTML into normalised signals.
	 *
	 * @param string $html Head HTML (a full document is also accepted).
	 * @return SeoHeadSignals
	 */
	public function parse( $html ) {
		$html = (string) $html;
		if ( '' === trim( $html ) ) {
			return new SeoHeadSignals();
		}

		$dom     = $this->load( $html );
		$signals = array(
			'canonical_urls'             => array(),
			'og_urls'                    => array(),
			'og_locale'                  => '',
			'og_locale_alternates'       => array(),
			'twitter_urls'               => array(),
			'schema_urls'                => array(),
			'schema_in_languages'        => array(),
			'schema_available_languages' => array(),
		);

		if ( null === $dom ) {
			return new SeoHeadSignals( $signals );
		}

		foreach ( $dom->getElementsByTagName( 'link' ) as $link ) {
			if ( 'canonical' === strtolower( trim( $link->getAttribute( 'rel' ) ) ) ) {
				$signals['canonical_urls'][] = $link->getAttribute( 'href' );
			}
		}

		foreach ( $dom->getElementsByTagName( 'meta' ) as $meta ) {
			$property = strtolower( trim( $meta->getAttribute( 'property' ) ) );
			$name     = strtolower( trim( $meta->getAttribute( 'name' ) ) );
			$content  = $meta->getAttribute( 'content' );

			if ( 'og:url' === $property ) {
				$signals['og_urls'][] = $content;
			} elseif ( 'og:locale' === $property ) {
				if ( '' === $signals['og_locale'] ) {
					$signals['og_locale'] = trim( $content );
				}
			} elseif ( 'og:locale:alternate' === $property ) {
				$signals['og_locale_alternates'][] = $content;
			} elseif ( 'twitter:url' === $name || 'twitter:url' === $property ) {
				$signals['twitter_urls'][] = $content;
			}
		}

		$this->collect_json_ld( $dom, $signals );

		return new SeoHeadSignals( $signals );
	}

	/**
	 * Load head HTML into a DOM document, suppressing malformed-markup warnings.
	 *
	 * @param string $html Head HTML.
	 * @return \DOMDocument|null
	 */
	private function load( $html ) {
		if ( ! class_exists( '\DOMDocument' ) ) {
			return null;
		}

		$previous = libxml_use_internal_errors( true );
		$dom      = new \DOMDocument();
		// The XML encoding hint keeps UTF-8 intact; loadHTML wraps a fragment in
		// html/body so getElementsByTagName still reaches every link/meta/script.
		$loaded = $dom->loadHTML( '<?xml encoding="utf-8"?>' . $html );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		return $loaded ? $dom : null;
	}

	/**
	 * Decode every JSON-LD block and collect url / inLanguage / availableLanguage.
	 *
	 * @param \DOMDocument                  $dom     Parsed document.
	 * @param array<string,string[]|string> $signals Signal accumulator (by reference).
	 * @return void
	 */
	private function collect_json_ld( \DOMDocument $dom, array &$signals ) {
		foreach ( $dom->getElementsByTagName( 'script' ) as $script ) {
			if ( 'application/ld+json' !== strtolower( trim( $script->getAttribute( 'type' ) ) ) ) {
				continue;
			}

			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- textContent is a native DOMNode property.
			$decoded = json_decode( (string) $script->textContent, true );
			if ( null === $decoded ) {
				continue;
			}

			$this->walk_json_ld( $decoded, $signals );
		}
	}

	/**
	 * Recursively collect the language-bearing keys from a decoded JSON-LD node.
	 *
	 * @param mixed                         $node    Decoded value.
	 * @param array<string,string[]|string> $signals Signal accumulator (by reference).
	 * @return void
	 */
	private function walk_json_ld( $node, array &$signals ) {
		if ( ! is_array( $node ) ) {
			return;
		}

		if ( isset( $node['url'] ) && is_string( $node['url'] ) ) {
			$signals['schema_urls'][] = $node['url'];
		}

		if ( isset( $node['inLanguage'] ) ) {
			foreach ( $this->language_values( $node['inLanguage'] ) as $value ) {
				$signals['schema_in_languages'][] = $value;
			}
		}

		if ( isset( $node['availableLanguage'] ) ) {
			foreach ( $this->language_values( $node['availableLanguage'] ) as $value ) {
				$signals['schema_available_languages'][] = $value;
			}
		}

		foreach ( $node as $child ) {
			if ( is_array( $child ) ) {
				$this->walk_json_ld( $child, $signals );
			}
		}
	}

	/**
	 * Extract language-tag strings from an inLanguage/availableLanguage value,
	 * which may be a string, a Language object, or a list of either.
	 *
	 * @param mixed $value Raw value.
	 * @return string[]
	 */
	private function language_values( $value ) {
		if ( is_string( $value ) ) {
			return array( $value );
		}

		if ( ! is_array( $value ) ) {
			return array();
		}

		// A single Language object: {"@type":"Language","name":"en"} or alternateName.
		foreach ( array( 'name', 'alternateName' ) as $key ) {
			if ( isset( $value[ $key ] ) && is_string( $value[ $key ] ) ) {
				return array( $value[ $key ] );
			}
		}

		$out = array();
		foreach ( $value as $item ) {
			foreach ( $this->language_values( $item ) as $sub ) {
				$out[] = $sub;
			}
		}

		return $out;
	}
}
