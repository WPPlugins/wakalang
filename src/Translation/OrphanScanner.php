<?php
/**
 * Finds and removes translation links whose object no longer exists.
 *
 * @package WakaLang
 */

namespace WakaLang\Translation;

defined( 'ABSPATH' ) || exit;

/**
 * Maintenance scanner for the Tools screen (PRODUCT_SPEC §9.5).
 *
 * The post-deletion cascade keeps the table clean in normal operation; this
 * scanner is the safety net for rows left behind by direct SQL, failed cascades,
 * or imports. A row is "orphaned" when its linked object is gone.
 *
 * Only `post` objects can be verified today (they are the only type WakaLang
 * links), so rows of any other object type are treated as not-orphaned and are
 * never purged — the scanner never deletes what it cannot confirm is dead.
 */
class OrphanScanner {

	/**
	 * Translation links repository.
	 *
	 * @var TranslationRepository
	 */
	private $repository;

	/**
	 * Constructor.
	 *
	 * @param TranslationRepository $repository Translation links repository.
	 */
	public function __construct( TranslationRepository $repository ) {
		$this->repository = $repository;
	}

	/**
	 * The links whose object no longer exists.
	 *
	 * @return TranslationLink[]
	 */
	public function find_orphans() {
		return $this->filter_orphans( $this->repository->all_links() );
	}

	/**
	 * Delete every orphaned link.
	 *
	 * @return int Number of links removed.
	 */
	public function purge_orphans() {
		$removed = 0;

		foreach ( $this->find_orphans() as $link ) {
			if ( $this->repository->delete_for_object( $link->object_type(), $link->object_id() ) ) {
				++$removed;
			}
		}

		return $removed;
	}

	/**
	 * A health summary for the Tools screen.
	 *
	 * @return array{total:int,orphans:int}
	 */
	public function report() {
		$links = $this->repository->all_links();

		return array(
			'total'   => count( $links ),
			'orphans' => count( $this->filter_orphans( $links ) ),
		);
	}

	/**
	 * Keep only the orphaned links from a set (the single orphan predicate).
	 *
	 * @param TranslationLink[] $links Links to filter.
	 * @return TranslationLink[]
	 */
	private function filter_orphans( array $links ) {
		return array_values( array_filter( $links, array( $this, 'is_orphan' ) ) );
	}

	/**
	 * Whether a link points at an object that no longer exists.
	 *
	 * @param TranslationLink $link Link to test.
	 * @return bool
	 */
	private function is_orphan( TranslationLink $link ) {
		// Only post-type objects are verifiable; leave anything else alone.
		if ( 'post' !== $link->object_type() ) {
			return false;
		}

		// get_post_status() returns false for an id that no longer exists; a
		// trashed post still returns 'trash', so it is not treated as orphaned.
		return false === get_post_status( $link->object_id() );
	}
}
