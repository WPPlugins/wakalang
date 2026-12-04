<?php
/**
 * Splits qTranslate-XT multilingual strings (Issue #739).
 *
 * @package WakaLang
 */

namespace WakaLang\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Pure parser for the three language-tag syntaxes qTranslate-XT stores inside a
 * single field: `[:ja]…[:en]…[:]`, `{:ja}…{:en}…{:}` and the legacy
 * `<!--:ja-->…<!--:--><!--:en-->…<!--:-->`.
 *
 * It follows qTranslate-XT's own block split: text inside a language block
 * belongs to that language only, and text outside any block (before the first
 * tag, or after a closing `[:]`) is shared by every language. Language codes are
 * the two lowercase letters qTranslate-XT uses. A Gutenberg block comment
 * (`<!-- wp:… -->`) is never a tag, since a tag starts with `<!--:`.
 */
class QTranslateParser {

	/**
	 * Every opening or closing tag, captured so preg_split() keeps it.
	 */
	const TAG_PATTERN = '/(<!--:[a-z]{2}-->|<!--:-->|\[:[a-z]{2}\]|\[:\]|\{:[a-z]{2}\}|\{:\})/';

	/**
	 * An opening tag; group 1/2/3 carries the code.
	 */
	const OPEN_PATTERN = '/^(?:<!--:([a-z]{2})-->|\[:([a-z]{2})\]|\{:([a-z]{2})\})$/';

	/**
	 * A closing tag.
	 */
	const CLOSE_PATTERN = '/^(?:<!--:-->|\[:\]|\{:\})$/';

	/**
	 * Whether a value carries at least one qTranslate language tag.
	 *
	 * @param string $text Field value.
	 * @return bool
	 */
	public static function has_tags( $text ) {
		return 1 === preg_match( '/<!--:[a-z]{2}-->|\[:[a-z]{2}\]|\{:[a-z]{2}\}/', (string) $text );
	}

	/**
	 * The language codes that open a block in a value, in first-seen order.
	 *
	 * @param string $text Field value.
	 * @return string[]
	 */
	public static function languages( $text ) {
		$codes = array();

		if ( preg_match_all( '/<!--:([a-z]{2})-->|\[:([a-z]{2})\]|\{:([a-z]{2})\}/', (string) $text, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $match ) {
				$code = self::code_from_match( $match );
				if ( '' !== $code && ! in_array( $code, $codes, true ) ) {
					$codes[] = $code;
				}
			}
		}

		return $codes;
	}

	/**
	 * Split a value into one string per language.
	 *
	 * A value without tags is returned unchanged for every language.
	 *
	 * @param string   $text  Field value.
	 * @param string[] $codes Languages to produce (codes not in the value get the shared text only).
	 * @return array<string,string> Language code => text.
	 */
	public static function split( $text, array $codes ) {
		$text   = (string) $text;
		$result = array();
		foreach ( $codes as $code ) {
			$result[ (string) $code ] = '';
		}

		if ( ! self::has_tags( $text ) ) {
			foreach ( $result as $code => $unused ) {
				$result[ $code ] = $text;
			}

			return $result;
		}

		$blocks = preg_split( self::TAG_PATTERN, $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
		if ( false === $blocks ) {
			foreach ( $result as $code => $unused ) {
				$result[ $code ] = $text;
			}

			return $result;
		}
		$current = '';

		foreach ( $blocks as $block ) {
			if ( preg_match( self::OPEN_PATTERN, $block, $match ) ) {
				$current = self::code_from_match( $match );
				continue;
			}

			if ( preg_match( self::CLOSE_PATTERN, $block ) ) {
				$current = '';
				continue;
			}

			if ( '' !== $current ) {
				if ( array_key_exists( $current, $result ) ) {
					$result[ $current ] .= $block;
				}
				continue;
			}

			foreach ( $result as $code => $unused ) {
				$result[ $code ] .= $block;
			}
		}

		return $result;
	}

	/**
	 * The code captured by an opening-tag match.
	 *
	 * @param array<int|string,string> $groups preg match groups.
	 * @return string
	 */
	private static function code_from_match( array $groups ) {
		for ( $i = 1; $i <= 3; $i++ ) {
			if ( isset( $groups[ $i ] ) && '' !== $groups[ $i ] ) {
				return (string) $groups[ $i ];
			}
		}

		return '';
	}
}
