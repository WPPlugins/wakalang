<?php
/**
 * Stored structure-check result for one translated post.
 *
 * @package WakaLang
 */

namespace WakaLang\Translation;

use WakaLang\Infrastructure\PostMetaStore;
use WakaLang\Infrastructure\WordPressPostMetaStore;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes `_wakalang_structure_check` on a translation post.
 *
 * The Hub and the editor only read this meta; {@see StructureCheckTracker}
 * is the writer. Missing meta means "not yet computed", not a mismatch.
 */
class StructureCheckStore {

	const META_KEY = '_wakalang_structure_check';

	/**
	 * Post-meta storage seam.
	 *
	 * @var PostMetaStore
	 */
	private $meta;

	/**
	 * Constructor.
	 *
	 * @param PostMetaStore|null $meta Post-meta storage seam.
	 */
	public function __construct( ?PostMetaStore $meta = null ) {
		$this->meta = null !== $meta ? $meta : new WordPressPostMetaStore();
	}

	/**
	 * Stored result for a post, or null when absent / unreadable.
	 *
	 * @param int $post_id Post id.
	 * @return array{mismatch:bool,findings:array<int,array<string,mixed>>}|null
	 */
	public function get( $post_id ) {
		$value = $this->meta->get( (int) $post_id, self::META_KEY );
		if ( ! is_array( $value ) ) {
			return null;
		}

		$findings = isset( $value['findings'] ) && is_array( $value['findings'] ) ? $value['findings'] : array();

		return array(
			'mismatch' => ! empty( $value['mismatch'] ),
			'findings' => $findings,
		);
	}

	/**
	 * Persist a comparison result, or delete the key when there is no mismatch.
	 *
	 * @param int                            $post_id  Translation post id.
	 * @param array<int,array<string,mixed>> $findings Comparator findings.
	 * @return void
	 */
	public function save( $post_id, array $findings ) {
		$post_id = (int) $post_id;
		if ( $post_id < 1 ) {
			return;
		}

		if ( empty( $findings ) ) {
			$this->delete( $post_id );

			return;
		}

		$this->meta->update(
			$post_id,
			self::META_KEY,
			array(
				'mismatch' => true,
				'findings' => array_values( $findings ),
			)
		);
	}

	/**
	 * Drop the stored result.
	 *
	 * @param int $post_id Post id.
	 * @return void
	 */
	public function delete( $post_id ) {
		$post_id = (int) $post_id;
		if ( $post_id < 1 ) {
			return;
		}

		$this->meta->delete( $post_id, self::META_KEY );
	}

	/**
	 * Whether the stored result reports a mismatch.
	 *
	 * @param int $post_id Post id.
	 * @return bool
	 */
	public function has_mismatch( $post_id ) {
		$result = $this->get( $post_id );

		return null !== $result && ! empty( $result['mismatch'] );
	}

	/**
	 * Translated labels for a findings list.
	 *
	 * @param array<int,mixed> $findings Comparator findings.
	 * @return array<int,string>
	 */
	public static function labels( array $findings ) {
		$labels = array();
		foreach ( $findings as $finding ) {
			if ( ! is_array( $finding ) ) {
				continue;
			}
			$label = self::label_for( $finding );
			if ( '' !== $label ) {
				$labels[] = $label;
			}
		}

		return $labels;
	}

	/**
	 * One translated finding label.
	 *
	 * @param array<string,mixed> $finding Finding row.
	 * @return string
	 */
	public static function label_for( array $finding ) {
		$code   = isset( $finding['code'] ) ? (string) $finding['code'] : '';
		$source = isset( $finding['source'] ) ? (int) $finding['source'] : 0;
		$target = isset( $finding['target'] ) ? (int) $finding['target'] : 0;

		switch ( $code ) {
			case StructureComparator::CODE_MISSING_LINKS:
				$n = max( 0, $source - $target );
				return sprintf(
					/* translators: %d: number of links present in the source but missing from the translation. */
					_n( '%d missing link', '%d missing links', $n, 'wakalang' ),
					$n
				);
			case StructureComparator::CODE_EXTRA_LINKS:
				$n = max( 0, $target - $source );
				return sprintf(
					/* translators: %d: number of extra links in the translation. */
					_n( '%d extra link', '%d extra links', $n, 'wakalang' ),
					$n
				);
			case StructureComparator::CODE_LINK_TARGETS:
				return __( 'Link destinations differ', 'wakalang' );
			case StructureComparator::CODE_HEADING_MISMATCH:
				return __( 'Heading outline differs', 'wakalang' );
			case StructureComparator::CODE_MISSING_IMAGES:
				$n = max( 0, $source - $target );
				return sprintf(
					/* translators: %d: number of images present in the source but missing from the translation. */
					_n( '%d missing image', '%d missing images', $n, 'wakalang' ),
					$n
				);
			case StructureComparator::CODE_EXTRA_IMAGES:
				$n = max( 0, $target - $source );
				return sprintf(
					/* translators: %d: number of extra images in the translation. */
					_n( '%d extra image', '%d extra images', $n, 'wakalang' ),
					$n
				);
			case StructureComparator::CODE_BLOCK_SEQUENCE:
				return __( 'Block types differ', 'wakalang' );
			case StructureComparator::CODE_MISSING_CODE_BLOCKS:
				$n = max( 0, $source - $target );
				return sprintf(
					/* translators: %d: number of code blocks present in the source but missing from the translation. */
					_n( '%d missing code block', '%d missing code blocks', $n, 'wakalang' ),
					$n
				);
			case StructureComparator::CODE_EXTRA_CODE_BLOCKS:
				$n = max( 0, $target - $source );
				return sprintf(
					/* translators: %d: number of extra code blocks in the translation. */
					_n( '%d extra code block', '%d extra code blocks', $n, 'wakalang' ),
					$n
				);
			default:
				return '';
		}
	}
}
