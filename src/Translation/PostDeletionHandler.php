<?php
/**
 * Cascades permanent post deletion to translation links.
 *
 * @package WakaLang
 */

namespace WakaLang\Translation;

defined( 'ABSPATH' ) || exit;

/**
 * Deletes an object's translation link when its post is permanently deleted, so
 * the table never keeps orphaned rows (PRODUCT_SPEC §5.3).
 */
class PostDeletionHandler {

	/**
	 * Translation links repository.
	 *
	 * @var TranslationRepository
	 */
	private $repository;

	/**
	 * Post ids already cascaded this request (so the two deletion hooks below do
	 * not delete — and re-announce the group for — the same post twice).
	 *
	 * @var array<int,bool>
	 */
	private $handled = array();

	/**
	 * Constructor.
	 *
	 * @param TranslationRepository $repository Translation links repository.
	 */
	public function __construct( TranslationRepository $repository ) {
		$this->repository = $repository;
	}

	/**
	 * Hook into permanent post deletion.
	 *
	 * Both hooks fire on a permanent delete; trashing a post fires neither, so a
	 * trashed-then-restored post keeps its translation link. `deleted_post` is
	 * registered as well because some deletion paths skip `before_delete_post`
	 * (e.g. wp_delete_attachment()), per PRODUCT_SPEC §5.3.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'before_delete_post', array( $this, 'on_delete' ) );
		add_action( 'deleted_post', array( $this, 'on_delete' ) );
	}

	/**
	 * Remove the link for a permanently deleted post (idempotent per request).
	 *
	 * @param int $post_id Post id.
	 * @return void
	 */
	public function on_delete( $post_id ) {
		$post_id = (int) $post_id;

		// Revisions reuse the wp_posts id space but are never linked; skip the query.
		if ( wp_is_post_revision( $post_id ) ) {
			return;
		}

		// Both before_delete_post and deleted_post fire for one deletion; act once.
		if ( isset( $this->handled[ $post_id ] ) ) {
			return;
		}
		$this->handled[ $post_id ] = true;

		$this->repository->delete_for_object( 'post', $post_id );
	}
}
