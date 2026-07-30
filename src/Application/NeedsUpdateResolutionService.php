<?php
/**
 * Clears the needs-update marker on an explicit set of translations.
 *
 * @package WakaLang
 */

namespace WakaLang\Application;

use WakaLang\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * The "Mark as current" action ({@see \WakaLang\Translation\TranslationFreshnessTracker})
 * only ever clears one post at a time from the editor meta box; resolving N stale
 * translations otherwise costs N editor visits (issue #439). This is the shared
 * bulk-resolve implementation for a caller-supplied selection — the Tools
 * coverage drill-down (#439) today — mirroring {@see DefaultLanguageAssignmentService::assign_ids()}'s
 * shape: sanitize/dedupe the ids, batch-fetch existing links once, then act.
 *
 * Capability and post-type-in-scope checks are the caller's admin-boundary
 * concern, the same split {@see DefaultLanguageAssignmentService::assign_ids()}
 * documents.
 */
class NeedsUpdateResolutionService {

	/**
	 * Translation links repository.
	 *
	 * @var TranslationRepository
	 */
	private $translations;

	/**
	 * Constructor.
	 *
	 * @param TranslationRepository $translations Translation links repository.
	 */
	public function __construct( TranslationRepository $translations ) {
		$this->translations = $translations;
	}

	/**
	 * Clear the needs-update marker on every id in $post_ids that is currently
	 * marked as needing an update. An id with no link, or one that is not
	 * currently stale, is counted as skipped rather than failing the batch.
	 *
	 * @param int[] $post_ids Candidate post ids.
	 * @return array{resolved:int,skipped:int}
	 */
	public function resolve_ids( array $post_ids ) {
		$ids = array_values(
			array_unique(
				array_filter(
					array_map( 'intval', $post_ids ),
					static function ( $id ) {
						return $id > 0;
					}
				)
			)
		);

		$result = array(
			'resolved' => 0,
			'skipped'  => 0,
		);

		if ( empty( $ids ) ) {
			return $result;
		}

		$linked = $this->translations->find_for_objects( 'post', $ids );

		foreach ( $ids as $post_id ) {
			$link = isset( $linked[ $post_id ] ) ? $linked[ $post_id ] : null;

			if ( null === $link || ! $link->needs_update() ) {
				++$result['skipped'];
				continue;
			}

			if ( $this->translations->clear_needs_update( 'post', $post_id ) ) {
				++$result['resolved'];
			} else {
				++$result['skipped'];
			}
		}

		return $result;
	}
}
