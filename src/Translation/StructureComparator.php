<?php
/**
 * Deterministic structure fingerprint for a pair of post contents.
 *
 * @package WakaLang
 */

namespace WakaLang\Translation;

defined( 'ABSPATH' ) || exit;

/**
 * Compares two content strings for the Free structure-mismatch check
 * (issue #715). WordPress-free so it is directly unit-testable, like
 * {@see SourceChangeDiffBuilder}.
 *
 * Deliberately smaller than WakaLang Pro's `Qa\QaEngine` (glossary, language
 * residue, AI structural integrity): this only reports heading outline, link
 * count and href set, image count, Gutenberg block-type sequence, and code-block
 * count. Findings are warnings — callers must not block publish.
 */
class StructureComparator {

	/**
	 * Finding: the translation has fewer `<a href>` / markdown links than the source.
	 */
	const CODE_MISSING_LINKS = 'missing_links';

	/**
	 * Finding: the translation has more links than the source.
	 */
	const CODE_EXTRA_LINKS = 'extra_links';

	/**
	 * Finding: link counts match but the normalised href sets differ.
	 */
	const CODE_LINK_TARGETS = 'link_targets';

	/**
	 * Finding: heading-level sequences differ.
	 */
	const CODE_HEADING_MISMATCH = 'heading_mismatch';

	/**
	 * Finding: the translation has fewer images than the source.
	 */
	const CODE_MISSING_IMAGES = 'missing_images';

	/**
	 * Finding: the translation has more images than the source.
	 */
	const CODE_EXTRA_IMAGES = 'extra_images';

	/**
	 * Finding: Gutenberg block-name sequences differ.
	 */
	const CODE_BLOCK_SEQUENCE = 'block_sequence';

	/**
	 * Finding: the translation has fewer code blocks than the source.
	 */
	const CODE_MISSING_CODE_BLOCKS = 'missing_code_blocks';

	/**
	 * Finding: the translation has more code blocks than the source.
	 */
	const CODE_EXTRA_CODE_BLOCKS = 'extra_code_blocks';

	/**
	 * Compare source content to translation content.
	 *
	 * @param string   $source       Source (default-language) post_content.
	 * @param string   $target       Translation post_content.
	 * @param string[] $url_prefixes Language URL prefixes to strip from paths
	 *                               so `/en/about` and `/ja/about` compare equal.
	 * @return array<int,array<string,mixed>> Empty when the fingerprints match.
	 */
	public function compare( $source, $target, array $url_prefixes = array() ) {
		$source_fp = $this->fingerprint( (string) $source, $url_prefixes );
		$target_fp = $this->fingerprint( (string) $target, $url_prefixes );

		$findings = array();

		$link_delta = $source_fp['link_count'] - $target_fp['link_count'];
		if ( $link_delta > 0 ) {
			$findings[] = array(
				'code'   => self::CODE_MISSING_LINKS,
				'source' => $source_fp['link_count'],
				'target' => $target_fp['link_count'],
			);
		} elseif ( $link_delta < 0 ) {
			$findings[] = array(
				'code'   => self::CODE_EXTRA_LINKS,
				'source' => $source_fp['link_count'],
				'target' => $target_fp['link_count'],
			);
		} elseif ( $source_fp['hrefs'] !== $target_fp['hrefs'] ) {
			$findings[] = array(
				'code' => self::CODE_LINK_TARGETS,
			);
		}

		$image_delta = $source_fp['images'] - $target_fp['images'];
		if ( $image_delta > 0 ) {
			$findings[] = array(
				'code'   => self::CODE_MISSING_IMAGES,
				'source' => $source_fp['images'],
				'target' => $target_fp['images'],
			);
		} elseif ( $image_delta < 0 ) {
			$findings[] = array(
				'code'   => self::CODE_EXTRA_IMAGES,
				'source' => $source_fp['images'],
				'target' => $target_fp['images'],
			);
		}

		if ( $source_fp['headings'] !== $target_fp['headings'] ) {
			$findings[] = array(
				'code' => self::CODE_HEADING_MISMATCH,
			);
		}

		if ( $source_fp['blocks'] !== $target_fp['blocks'] ) {
			$findings[] = array(
				'code' => self::CODE_BLOCK_SEQUENCE,
			);
		}

		$code_delta = $source_fp['code_blocks'] - $target_fp['code_blocks'];
		if ( $code_delta > 0 ) {
			$findings[] = array(
				'code'   => self::CODE_MISSING_CODE_BLOCKS,
				'source' => $source_fp['code_blocks'],
				'target' => $target_fp['code_blocks'],
			);
		} elseif ( $code_delta < 0 ) {
			$findings[] = array(
				'code'   => self::CODE_EXTRA_CODE_BLOCKS,
				'source' => $source_fp['code_blocks'],
				'target' => $target_fp['code_blocks'],
			);
		}

		return $findings;
	}

	/**
	 * Extract a comparable fingerprint from post content.
	 *
	 * @param string   $content      Post content.
	 * @param string[] $url_prefixes Language URL prefixes.
	 * @return array{headings:array<int,int>,link_count:int,hrefs:array<int,string>,images:int,blocks:array<int,string>,code_blocks:int}
	 */
	public function fingerprint( $content, array $url_prefixes = array() ) {
		$content    = (string) $content;
		$has_blocks = false !== strpos( $content, '<!-- wp:' );

		$hrefs = $this->extract_hrefs( $content, $url_prefixes );

		return array(
			'headings'    => $this->extract_headings( $content, $has_blocks ),
			'link_count'  => count( $hrefs ),
			'hrefs'       => $this->unique_sorted( $hrefs ),
			'images'      => $this->extract_image_count( $content, $has_blocks ),
			'blocks'      => $has_blocks ? $this->extract_block_names( $content ) : array(),
			'code_blocks' => $this->extract_code_count( $content, $has_blocks ),
		);
	}

	/**
	 * Heading levels in document order.
	 *
	 * @param string $content    Post content.
	 * @param bool   $has_blocks Whether the content has Gutenberg comments.
	 * @return array<int,int>
	 */
	private function extract_headings( $content, $has_blocks ) {
		$levels = array();

		if ( $has_blocks ) {
			if ( preg_match_all( '/<!--\s+wp:heading(\s+(\{.*?\}))?\s+-->/s', $content, $matches ) ) {
				foreach ( $matches[2] as $json ) {
					$level = 2;
					if ( '' !== $json && preg_match( '/"level"\s*:\s*(\d)/', $json, $level_match ) ) {
						$level = (int) $level_match[1];
					}
					$levels[] = $level;
				}
			}

			return $levels;
		}

		if ( preg_match_all( '/^#{1,6}\s+/m', $content, $md_matches ) ) {
			foreach ( $md_matches[0] as $markup ) {
				$levels[] = substr_count( (string) $markup, '#' );
			}
		}

		if ( preg_match_all( '/<h([1-6])\b/i', $content, $html_matches ) ) {
			foreach ( $html_matches[1] as $level ) {
				$levels[] = (int) $level;
			}
		}

		return $levels;
	}

	/**
	 * Href values in document order (not unique).
	 *
	 * @param string   $content      Post content.
	 * @param string[] $url_prefixes Language URL prefixes.
	 * @return array<int,string>
	 */
	private function extract_hrefs( $content, array $url_prefixes ) {
		$hrefs = array();

		if ( preg_match_all( '/<a\s[^>]*href\s*=\s*(["\'])([^"\']*)\1/i', $content, $html_matches ) ) {
			foreach ( $html_matches[2] as $href ) {
				$normalized = $this->normalize_href( (string) $href, $url_prefixes );
				if ( '' !== $normalized ) {
					$hrefs[] = $normalized;
				}
			}
		}

		if ( preg_match_all( '/(?<!!)\[(?:[^\]]*)\]\(([^)\s]+)\)/', $content, $md_matches ) ) {
			foreach ( $md_matches[1] as $href ) {
				$normalized = $this->normalize_href( (string) $href, $url_prefixes );
				if ( '' !== $normalized ) {
					$hrefs[] = $normalized;
				}
			}
		}

		return $hrefs;
	}

	/**
	 * Image count.
	 *
	 * @param string $content    Post content.
	 * @param bool   $has_blocks Whether the content has Gutenberg comments.
	 * @return int
	 */
	private function extract_image_count( $content, $has_blocks ) {
		$count = preg_match_all( '/<img\b/i', $content );
		$count = is_int( $count ) ? $count : 0;

		if ( $has_blocks ) {
			return $count;
		}

		$markdown = preg_match_all( '/!\[[^\]]*\]\([^)]+\)/', $content );

		return $count + ( is_int( $markdown ) ? $markdown : 0 );
	}

	/**
	 * Opening Gutenberg block names in document order.
	 *
	 * @param string $content Post content.
	 * @return array<int,string>
	 */
	private function extract_block_names( $content ) {
		if ( ! preg_match_all( '/<!--\s+wp:([a-z][a-z0-9_-]*(?:\/[a-z0-9_-]+)?)/', $content, $matches ) ) {
			return array();
		}

		return $matches[1];
	}

	/**
	 * Code-block count.
	 *
	 * @param string $content    Post content.
	 * @param bool   $has_blocks Whether the content has Gutenberg comments.
	 * @return int
	 */
	private function extract_code_count( $content, $has_blocks ) {
		if ( $has_blocks ) {
			$count = preg_match_all( '/<!--\s+wp:code\b/', $content );

			return is_int( $count ) ? $count : 0;
		}

		$fences = preg_match_all( '/^```/m', $content );
		$fences = is_int( $fences ) ? $fences : 0;
		$pre    = preg_match_all( '/<pre\b/i', $content );
		$pre    = is_int( $pre ) ? $pre : 0;

		// Fenced blocks are paired open/close markers.
		return (int) floor( $fences / 2 ) + $pre;
	}

	/**
	 * Normalise an href for set comparison.
	 *
	 * @param string   $href         Raw href.
	 * @param string[] $url_prefixes Language URL prefixes.
	 * @return string Empty when the href is not comparable.
	 */
	private function normalize_href( $href, array $url_prefixes ) {
		$href = html_entity_decode( trim( $href ), ENT_QUOTES, 'UTF-8' );
		if ( '' === $href || '#' === $href || 0 === strpos( $href, 'javascript:' ) ) {
			return '';
		}

		$parts = wp_parse_url( $href );
		if ( ! is_array( $parts ) ) {
			return strtolower( $href );
		}

		$path = isset( $parts['path'] ) ? (string) $parts['path'] : '';
		foreach ( $url_prefixes as $prefix ) {
			$prefix = trim( (string) $prefix, '/' );
			if ( '' === $prefix ) {
				continue;
			}
			$needle = '/' . $prefix . '/';
			if ( 0 === strpos( $path, $needle ) ) {
				$path = substr( $path, strlen( $prefix ) + 1 );
				break;
			}
			if ( '/' . $prefix === $path ) {
				$path = '/';
				break;
			}
		}

		$host  = isset( $parts['host'] ) ? strtolower( (string) $parts['host'] ) : '';
		$query = isset( $parts['query'] ) ? (string) $parts['query'] : '';

		return $host . $path . ( '' !== $query ? '?' . $query : '' );
	}

	/**
	 * Unique hrefs in sorted order so set comparison is order-independent.
	 *
	 * @param array<int,string> $hrefs Href list.
	 * @return array<int,string>
	 */
	private function unique_sorted( array $hrefs ) {
		$hrefs = array_values( array_unique( $hrefs ) );
		sort( $hrefs );

		return $hrefs;
	}
}
