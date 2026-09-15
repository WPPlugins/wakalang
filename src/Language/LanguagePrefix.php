<?php
/**
 * Public URL-prefix resolution seam.
 *
 * @package WakaLang
 */

namespace WakaLang\Language;

defined( 'ABSPATH' ) || exit;

/**
 * The single choke point for the prefix used to generate and parse language
 * URLs ({@see \WakaLang\Routing\UrlBuilder}, rewrite rules, REST / Abilities /
 * GraphQL `url_prefix`).
 *
 * The Languages screen still stores the registry value; this class never
 * writes. An empty or unsanitary filter return falls back to the stored
 * prefix. Flush permalinks after a filter that changes a prefix.
 */
class LanguagePrefix {

	/**
	 * Resolve the public URL prefix for a language.
	 *
	 * @param string $stored Stored registry prefix.
	 * @param string $code   Language code.
	 * @return string Sanitised prefix; empty only when stored is empty and the
	 *                filter did not supply a usable replacement.
	 */
	public static function resolve( $stored, $code ) {
		$stored = (string) $stored;

		/**
		 * Filter the URL prefix used when generating and parsing language URLs.
		 *
		 * Does not change the stored registry value. Return an empty string to
		 * keep the stored prefix. Flush rewrite rules after a change.
		 *
		 * @since 0.6.24
		 *
		 * @param string $prefix        Stored URL prefix.
		 * @param string $language_code Language code.
		 */
		$filtered = apply_filters( 'wakalang_language_url_prefix', $stored, (string) $code );
		$clean    = LanguageValidator::sanitize_prefix( (string) $filtered );

		return '' !== $clean ? $clean : LanguageValidator::sanitize_prefix( $stored );
	}

	/**
	 * Resolve the public URL prefix of a language object.
	 *
	 * @param Language $language Language.
	 * @return string
	 */
	public static function for_language( Language $language ) {
		return self::resolve( $language->url_prefix(), $language->code() );
	}

	/**
	 * Stored and resolved prefixes that should be treated as this language
	 * inbound (unique, non-empty, stored first).
	 *
	 * Matching both keeps pre-filter URLs working when a filter only remaps
	 * generation, and makes a remapped prefix routable without a 404.
	 *
	 * @param string $stored Stored registry prefix.
	 * @param string $code   Language code.
	 * @return string[]
	 */
	public static function routable( $stored, $code ) {
		$stored   = LanguageValidator::sanitize_prefix( (string) $stored );
		$resolved = self::resolve( (string) $stored, $code );
		$out      = array();

		foreach ( array( $stored, $resolved ) as $prefix ) {
			if ( '' !== $prefix ) {
				$out[ $prefix ] = $prefix;
			}
		}

		return array_values( $out );
	}
}
