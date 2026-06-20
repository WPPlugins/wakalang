<?php
/**
 * Removes term translation links when terms are deleted.
 *
 * @package WakaLang
 */

namespace WakaLang\Translation;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the custom translation table free of links to deleted terms.
 */
class TermDeletionHandler {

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
	 * Hook into term deletion.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'delete_term', array( $this, 'on_delete' ), 10, 4 );
	}

	/**
	 * Delete the term's translation row.
	 *
	 * @param int    $term_id  Term id.
	 * @param int    $tt_id    Term taxonomy id.
	 * @param string $taxonomy Taxonomy name.
	 * @param mixed  $deleted_term Deleted term data.
	 * @return void
	 */
	public function on_delete( $term_id, $tt_id, $taxonomy, $deleted_term = null ) {
		unset( $tt_id, $taxonomy, $deleted_term );

		$this->repository->delete_for_object( 'term', (int) $term_id );
	}
}
