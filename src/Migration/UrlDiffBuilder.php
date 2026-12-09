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
 *
 * When the source describes its plugin's URL format ({@see LegacyUrlScheme},
 * e.g. WPML's directory / domain / parameter setting), the old URL is rebuilt
 * from that format off the bare permalink, so it no longer depends on whether
 * the source plugin (or WakaLang's own link filters) happen to be filtering
 * `get_permalink()` at preflight time (W8). Only objects with a public URL are
 * reported: published posts of a viewable post type (never attachments, whose
 * media URLs WakaLang does not route) and terms of a viewable taxonomy.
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
	 * The source plugin's URL format, or null to report the current permalink.
	 *
	 * @var LegacyUrlScheme|null
	 */
	private $legacy;

	/**
	 * Constructor.
	 *
	 * @param array<string,string> $prefixes            Language code => URL prefix map.
	 * @param string               $default_code        Default language code.
	 * @param bool                 $hide_default_prefix Whether the default language is unprefixed.
	 * @param LegacyUrlScheme|null $legacy              Source plugin's URL format (old-URL rebuild), or null.
	 */
	public function __construct( array $prefixes, $default_code, $hide_default_prefix, ?LegacyUrlScheme $legacy = null ) {
		$this->prefixes            = $prefixes;
		$this->default_code        = (string) $default_code;
		$this->hide_default_prefix = (bool) $hide_default_prefix;
		$this->legacy              = $legacy;
	}

	/**
	 * Build the old->new URL diff list for a source's relationships.
	 *
	 * A member is skipped (not reported) when its object no longer resolves to a
	 * URL (orphaned — see {@see IntegrityChecker}), has no public URL (draft,
	 * attachment, non-viewable post type or taxonomy), its language is not in
	 * the prefix map, or the source's URL format cannot express it (a `domain`
	 * format language with no configured host); this builder only reports pairs
	 * it can actually compute.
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

				if ( ! $this->has_public_url( $member->object_type, $member->object_subtype, $member->object_id ) ) {
					continue;
				}

				$permalink = $this->permalink( $member->object_type, $member->object_subtype, $member->object_id );

				if ( null === $permalink ) {
					continue;
				}

				$parts = wp_parse_url( $permalink );

				if ( ! is_array( $parts ) ) {
					continue;
				}

				$parts   = $this->bare_parts( $parts );
				$new_url = $this->apply_prefix( $parts, $member->language_code );
				$old_url = null === $this->legacy ? $permalink : $this->legacy_url( $parts, $member->language_code );

				if ( null === $old_url ) {
					continue;
				}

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
	 * Whether a member's object has a public URL worth redirecting: a published
	 * post of a viewable post type other than `attachment` (WakaLang never
	 * routes media URLs, PRODUCT_SPEC §4.1), or a term of a viewable taxonomy.
	 *
	 * `is_post_publicly_viewable()` rather than a raw `publicly_queryable`
	 * check, so core's `page` (public but not publicly_queryable) still counts.
	 *
	 * @param string $type    'post' or 'term'.
	 * @param string $subtype Post type or taxonomy.
	 * @param int    $id      Object id.
	 * @return bool
	 */
	private function has_public_url( $type, $subtype, $id ) {
		if ( 'term' === $type ) {
			return is_taxonomy_viewable( $subtype );
		}

		return 'attachment' !== $subtype && is_post_publicly_viewable( $id );
	}

	/**
	 * Reduce parsed permalink parts to the language-neutral URL: no leading
	 * language directory, no source `lang` query parameter, and (for a `domain`
	 * format source) the site's own host.
	 *
	 * @param array<string,mixed> $parts Parsed URL parts.
	 * @return array<string,mixed>
	 */
	private function bare_parts( array $parts ) {
		$parts['path'] = $this->strip_known_prefix( isset( $parts['path'] ) ? (string) $parts['path'] : '/' );

		if ( null === $this->legacy ) {
			return $parts;
		}

		if ( LegacyUrlScheme::PARAMETER === $this->legacy->mode() && isset( $parts['query'] ) ) {
			$query = $this->without_query_var( (string) $parts['query'], LegacyUrlScheme::QUERY_VAR );

			if ( '' === $query ) {
				unset( $parts['query'] );
			} else {
				$parts['query'] = $query;
			}
		}

		if ( LegacyUrlScheme::DOMAIN === $this->legacy->mode() ) {
			$home = wp_parse_url( (string) get_option( 'home' ) );

			if ( is_array( $home ) && isset( $home['host'] ) ) {
				$parts['host'] = $home['host'];
				unset( $parts['port'] );

				if ( isset( $home['port'] ) ) {
					$parts['port'] = $home['port'];
				}
			}
		}

		return $parts;
	}

	/**
	 * The URL the source plugin served a language-neutral URL at.
	 *
	 * @param array<string,mixed> $parts    Language-neutral URL parts ({@see bare_parts()}).
	 * @param string              $language Language code.
	 * @return string|null Null when the format cannot express the language.
	 */
	private function legacy_url( array $parts, $language ) {
		$legacy = $this->legacy;

		if ( null === $legacy ) {
			return null;
		}

		$default = $legacy->is_default( $language );

		if ( LegacyUrlScheme::PARAMETER === $legacy->mode() ) {
			if ( ! $default ) {
				$pair           = LegacyUrlScheme::QUERY_VAR . '=' . rawurlencode( $language );
				$parts['query'] = isset( $parts['query'] ) && '' !== $parts['query'] ? $parts['query'] . '&' . $pair : $pair;
			}

			return $this->rebuild( $parts, (string) $parts['path'] );
		}

		if ( LegacyUrlScheme::DOMAIN === $legacy->mode() ) {
			if ( ! $default ) {
				$host = $legacy->domain( $language );

				if ( null === $host ) {
					return null;
				}

				$port          = strrpos( $host, ':' );
				$parts['host'] = false === $port ? $host : substr( $host, 0, $port );
				unset( $parts['port'] );

				if ( false !== $port ) {
					$parts['port'] = (int) substr( $host, $port + 1 );
				}
			}

			return $this->rebuild( $parts, (string) $parts['path'] );
		}

		$path = (string) $parts['path'];

		if ( $default && ! $legacy->prefixes_default() ) {
			return $this->rebuild( $parts, $path );
		}

		return $this->rebuild( $parts, '/' . $language . ( '/' === $path ? '/' : $path ) );
	}

	/**
	 * Remove one variable from a raw query string, keeping the others verbatim.
	 *
	 * @param string $query    Raw query string (no leading '?').
	 * @param string $variable Variable name.
	 * @return string
	 */
	private function without_query_var( $query, $variable ) {
		$kept = array();

		foreach ( explode( '&', $query ) as $pair ) {
			$name = explode( '=', $pair, 2 );

			if ( '' === $pair || rawurldecode( $name[0] ) === $variable ) {
				continue;
			}

			$kept[] = $pair;
		}

		return implode( '&', $kept );
	}

	/**
	 * Rebuild language-neutral URL parts under the target language's prefix.
	 *
	 * @param array<string,mixed> $parts    Language-neutral URL parts ({@see bare_parts()}).
	 * @param string              $language Target language code.
	 * @return string
	 */
	private function apply_prefix( array $parts, $language ) {
		$path = isset( $parts['path'] ) ? (string) $parts['path'] : '/';

		if ( $this->hide_default_prefix && $language === $this->default_code ) {
			return $this->rebuild( $parts, $path );
		}

		$rest = ( '/' === $path ) ? '/' : $path;

		return $this->rebuild( $parts, '/' . $this->prefixes[ $language ] . $rest );
	}

	/**
	 * Remove a leading known language prefix segment from a path: a WakaLang
	 * prefix, or (for a `directory` format source) one of the source's codes.
	 *
	 * @param string $path Path beginning with '/'.
	 * @return string
	 */
	private function strip_known_prefix( $path ) {
		$trimmed = ltrim( (string) $path, '/' );
		$parts   = explode( '/', $trimmed );
		$first   = $parts[0];
		$known   = array_values( $this->prefixes );

		if ( null !== $this->legacy && LegacyUrlScheme::DIRECTORY === $this->legacy->mode() ) {
			$known = array_merge( $known, $this->legacy->codes() );
		}

		if ( '' !== $first && in_array( $first, $known, true ) ) {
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
