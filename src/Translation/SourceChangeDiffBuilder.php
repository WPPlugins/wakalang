<?php
/**
 * Block-level diff between two versions of the same text field.
 *
 * @package WakaLang
 */

namespace WakaLang\Translation;

defined( 'ABSPATH' ) || exit;

/**
 * Blank-line block-level diff between two versions of the same-language content
 * (issue #439). {@see SourceChangeDiffLocator} supplies the "before" and "after"
 * strings (a source post's pre-flag revision vs its current content); this class
 * is pure and WordPress-free so it is directly unit-testable.
 *
 * Deliberately smaller than WakaLang Pro's `ReviewDiffBuilder`/`ContentDiffParser`
 * (three-way review diffing, block-type awareness) — Free cannot depend on the
 * Pro add-on's classes, and this is a display-only, two-way comparison.
 */
class SourceChangeDiffBuilder {

	/**
	 * Above this byte length (either side), skip block alignment entirely and
	 * report one whole-content "changed" segment.
	 */
	const MAX_DIFF_BYTES = 200000;

	/**
	 * Above this block count (either side), skip block alignment entirely and
	 * report one whole-content "changed" segment — bounds the LCS table size.
	 */
	const MAX_DIFF_BLOCKS = 500;

	/**
	 * Diff two versions of the same field into ordered segments.
	 *
	 * @param string $before Previous content.
	 * @param string $after  Current content.
	 * @return array<int,array{status:string,before:string,after:string}> Empty when identical.
	 */
	public function diff( $before, $after ) {
		$before = (string) $before;
		$after  = (string) $after;

		if ( $before === $after ) {
			return array();
		}

		if ( strlen( $before ) > self::MAX_DIFF_BYTES || strlen( $after ) > self::MAX_DIFF_BYTES ) {
			return array( $this->whole_document_segment( $before, $after ) );
		}

		$before_blocks = self::segment( $before );
		$after_blocks  = self::segment( $after );

		if ( count( $before_blocks ) > self::MAX_DIFF_BLOCKS || count( $after_blocks ) > self::MAX_DIFF_BLOCKS ) {
			return array( $this->whole_document_segment( $before, $after ) );
		}

		return $this->align( $before_blocks, $after_blocks );
	}

	/**
	 * Split content into blank-line-delimited blocks, trimmed of surrounding
	 * whitespace, with CRLF normalized to LF first.
	 *
	 * @param string $content Content to segment.
	 * @return array<int,string>
	 */
	public static function segment( $content ) {
		$normalized = str_replace( "\r\n", "\n", (string) $content );
		$blocks     = preg_split( '/\n{2,}/', trim( $normalized ) );
		$blocks     = is_array( $blocks ) ? $blocks : array();

		return array_values(
			array_filter(
				array_map( 'trim', $blocks ),
				static function ( $block ) {
					return '' !== $block;
				}
			)
		);
	}

	/**
	 * One whole-content fallback segment for oversized input.
	 *
	 * @param string $before Previous content.
	 * @param string $after  Current content.
	 * @return array{status:string,before:string,after:string}
	 */
	private function whole_document_segment( $before, $after ) {
		return array(
			'status' => 'changed',
			'before' => $before,
			'after'  => $after,
		);
	}

	/**
	 * Classic LCS alignment of two block sequences into unchanged / added /
	 * removed / changed segments, in original document order.
	 *
	 * @param array<int,string> $before Previous blocks.
	 * @param array<int,string> $after  Current blocks.
	 * @return array<int,array{status:string,before:string,after:string}>
	 */
	private function align( array $before, array $after ) {
		$m = count( $before );
		$n = count( $after );

		$table = array();
		for ( $i = 0; $i <= $m; $i++ ) {
			$table[ $i ] = array_fill( 0, $n + 1, 0 );
		}
		for ( $i = $m - 1; $i >= 0; $i-- ) {
			for ( $j = $n - 1; $j >= 0; $j-- ) {
				$table[ $i ][ $j ] = $before[ $i ] === $after[ $j ]
					? $table[ $i + 1 ][ $j + 1 ] + 1
					: max( $table[ $i + 1 ][ $j ], $table[ $i ][ $j + 1 ] );
			}
		}

		$segments = array();
		$i        = 0;
		$j        = 0;

		while ( $i < $m && $j < $n ) {
			if ( $before[ $i ] === $after[ $j ] ) {
				$segments[] = array(
					'status' => 'unchanged',
					'before' => $before[ $i ],
					'after'  => $after[ $j ],
				);
				++$i;
				++$j;
			} elseif ( $table[ $i + 1 ][ $j ] >= $table[ $i ][ $j + 1 ] ) {
				$segments[] = array(
					'status' => 'removed',
					'before' => $before[ $i ],
					'after'  => '',
				);
				++$i;
			} else {
				$segments[] = array(
					'status' => 'added',
					'before' => '',
					'after'  => $after[ $j ],
				);
				++$j;
			}
		}
		while ( $i < $m ) {
			$segments[] = array(
				'status' => 'removed',
				'before' => $before[ $i ],
				'after'  => '',
			);
			++$i;
		}
		while ( $j < $n ) {
			$segments[] = array(
				'status' => 'added',
				'before' => '',
				'after'  => $after[ $j ],
			);
			++$j;
		}

		return $this->fold_adjacent_substitutions( $segments );
	}

	/**
	 * Fold an adjacent removed+added pair into one "changed" segment, so an
	 * edited block reads as one substitution rather than a delete/insert pair.
	 *
	 * @param array<int,array{status:string,before:string,after:string}> $segments Aligned segments.
	 * @return array<int,array{status:string,before:string,after:string}>
	 */
	private function fold_adjacent_substitutions( array $segments ) {
		$folded = array();
		$count  = count( $segments );

		for ( $i = 0; $i < $count; $i++ ) {
			if ( isset( $segments[ $i + 1 ] )
				&& 'removed' === $segments[ $i ]['status']
				&& 'added' === $segments[ $i + 1 ]['status']
			) {
				$folded[] = array(
					'status' => 'changed',
					'before' => $segments[ $i ]['before'],
					'after'  => $segments[ $i + 1 ]['after'],
				);
				++$i;
				continue;
			}

			$folded[] = $segments[ $i ];
		}

		return $folded;
	}
}
