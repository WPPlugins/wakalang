<?php
/**
 * Projects old-URL to WakaLang-planned-URL pairs for a migration source.
 *
 * @package WakaLang
 */

namespace WakaLang\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Projects "old URL -> WakaLang planned URL" pairs for a migration source's
 * relationships. Works off a plain language-prefix map (existing registry +
 * languages the pending import would add) rather than the live
 * {@see \WakaLang\Language\LanguageRepository} / {@see \WakaLang\Routing\UrlBuilder},
 * so it can project the correct target URL for a language the dry run has not
 * (yet) persisted — UrlBuilder would silently leave that URL unprefixed because
 * LanguageRepository::get() would miss it. The prefix-rebuild algorithm itself
 * mirrors UrlBuilder's.
 */
class UrlDiffBuilder {

	/**
	 * Language code => URL prefix map (existing registry + projected imports).
	 *
	 * @var array<string,string>
	 */
	private $prefixes;

	/**
	 * Default language code.
	 *
	 * @var string
	 */
	private $default_code;

	/**
	 * Whether the default language is served unprefixed.
	 *
	 * @var bool
	 */
	private $hide_default_prefix;

	/**
	 * Constructor.
	 *
	 * @param array<string,string> $prefixes            Language code => URL prefix map.
	 * @param string               $default_code        Default language code.
	 * @param bool                 $hide_default_prefix Whether the default language is unprefixed.
	 */
	public function __construct( array $prefixes, $default_code, $hide_default_prefix ) {
		$this->prefixes            = $prefixes;
		$this->default_code        = (string) $default_code;
		$this->hide_default_prefix = (bool) $hide_default_prefix;
	}

	/**
	 * Build the old->new URL diff list for a source's relationships.
	 *
	 * A member is skipped (not reported) when its object no longer resolves to a
	 * URL (orphaned — see {@see IntegrityChecker}) or its language is not in the
	 * prefix map; this builder only reports pairs it can actually compute.
	 *
	 * @param array<int,array<int,array<string,mixed>>> $relationships Migration source groups.
	 * @return array<int,array<string,mixed>> Each: object_type, object_subtype, object_id, language_code, old_url, new_url, changed.
	 */
	public function build( array $relationships ) {
		$diffs = array();

		foreach ( $relationships as $group ) {
			foreach ( $group as $row ) {
				$member = MigrationMember::from_row( $row );

				if ( ! $member->is_identifiable() || ! isset( $this->prefixes[ $member->language_code ] ) ) {
					continue;
				}

				$old_url = $this->permalink( $member->object_type, $member->object_subtype, $member->object_id );

				if ( null === $old_url ) {
					continue;
				}

				$new_url = $this->apply_prefix( $old_url, $member->language_code );

				$diffs[] = array(
					'object_type'    => $member->object_type,
					'object_subtype' => $member->object_subtype,
					'object_id'      => $member->object_id,
					'language_code'  => $member->language_code,
					'old_url'        => $old_url,
					'new_url'        => $new_url,
					'changed'        => $old_url !== $new_url,
				);
			}
		}

		return $diffs;
	}

	/**
	 * The current permalink of a migration source member, or null when unresolvable.
	 *
	 * @param string $type    'post' or 'term'.
	 * @param string $subtype Post type or taxonomy.
	 * @param int    $id      Object id.
	 * @return string|null
	 */
	private function permalink( $type, $subtype, $id ) {
		if ( 'term' === $type ) {
			$link = get_term_link( $id, $subtype );

			return is_wp_error( $link ) ? null : (string) $link;
		}

		$link = get_permalink( $id );

		return false === $link ? null : (string) $link;
	}

	/**
	 * Rebuild a URL under the target language's prefix.
	 *
	 * @param string $url      Source URL.
	 * @param string $language Target language code.
	 * @return string
	 */
	private function apply_prefix( $url, $language ) {
		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) ) {
			return $url;
		}

		$path = isset( $parts['path'] ) ? $parts['path'] : '/';
		$path = $this->strip_known_prefix( $path );

		if ( $this->hide_default_prefix && $language === $this->default_code ) {
			return $this->rebuild( $parts, $path );
		}

		$rest = ( '/' === $path ) ? '/' : $path;

		return $this->rebuild( $parts, '/' . $this->prefixes[ $language ] . $rest );
	}

	/**
	 * Remove a leading known language prefix segment from a path.
	 *
	 * @param string $path Path beginning with '/'.
	 * @return string
	 */
	private function strip_known_prefix( $path ) {
		$trimmed = ltrim( (string) $path, '/' );
		$parts   = explode( '/', $trimmed );
		$first   = $parts[0];

		if ( '' !== $first && in_array( $first, $this->prefixes, true ) ) {
			array_shift( $parts );

			return '/' . implode( '/', $parts );
		}

		return $path;
	}

	/**
	 * Reassemble a URL from wp_parse_url() parts with a replaced path.
	 *
	 * @param array<string,mixed> $parts Parsed URL parts.
	 * @param string              $path  New path.
	 * @return string
	 */
	private function rebuild( array $parts, $path ) {
		$scheme   = isset( $parts['scheme'] ) ? $parts['scheme'] . '://' : '';
		$host     = isset( $parts['host'] ) ? $parts['host'] : '';
		$port     = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		$query    = isset( $parts['query'] ) ? '?' . $parts['query'] : '';
		$fragment = isset( $parts['fragment'] ) ? '#' . $parts['fragment'] : '';
		$origin   = ( '' !== $scheme || '' !== $host ) ? $scheme . $host . $port : '';

		return $origin . $path . $query . $fragment;
	}
}
