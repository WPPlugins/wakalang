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
 * Resolves explicitly selected stale translations without changing their body.
 *
 * The Tools coverage confirmation uses confirmation_for() to inspect accessible
 * source state and resolve_confirmed() to validate a signed snapshot before an
 * atomic source-guarded write. Revision/diff work remains in the shared locator.
 *
 * resolve_ids() retains the original direct bulk contract for callers that own
 * their capability and scope boundary, mirroring DefaultLanguageAssignmentService.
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
	 * Inspect an editable stale translation without exposing inaccessible sources.
	 *
	 * @param int    $post_id Translation post id.
	 * @param string $language Selected report language.
	 * @param bool   $include_diff Whether display-only comparison data is needed.
	 * @return array<string,mixed>|null Confirmation data, or null outside scope.
	 */
	public function confirmation_for( $post_id, $language, $include_diff = true ) {
		$link       = $this->translations->find_for_object( 'post', $post_id );
		$post       = get_post( $post_id );
		$languages  = new \WakaLang\Language\LanguageRepository( new \WakaLang\Infrastructure\Options() );
		$reportable = false;
		foreach ( $languages->enabled() as $enabled ) {
			if ( $enabled->code() === $language && $language !== $languages->default_code() ) {
				$reportable = true;
			}
		}
		if ( ! $reportable || null === $link || ! $link->needs_update() || $link->language_code() !== $language || ! $post || ! in_array( $post->post_type, get_post_types( array( 'public' => true ), 'names' ), true ) || 'attachment' === $post->post_type || 'publish' !== $post->post_status || ! current_user_can( 'edit_post', $post_id ) ) {
			return null;
		}
		$locator   = new \WakaLang\Translation\SourceChangeDiffLocator( $this->translations, $languages->default_code() );
		$source_id = $locator->source_id_for_link( $link );
		$source    = $source_id ? get_post( $source_id ) : null;
		if ( $source_id && ! current_user_can( 'edit_post', $source_id ) ) {
			return null;
		}
		$state = array( $link->to_row(), $link->id(), $post->post_type, $post->post_title, $source_id, $source ? $source->post_title : null, $source ? $source->post_content : null, $source ? $source->post_modified_gmt : null );
		$diff  = $include_diff ? $locator->for_link( $link ) : null;
		return array(
			'link'             => $link,
			'source'           => $source,
			'source_language'  => $languages->default_code(),
			'target_type'      => $post->post_type,
			'diff_empty'       => null !== $diff && empty( $diff['title'] ) && empty( $diff['content'] ),
			'id'               => (int) $post_id,
			'title'            => (string) $post->post_title,
			'language'         => $language,
			'fingerprint'      => hash( 'sha256', (string) wp_json_encode( $state ) ),
			'diff_available'   => null !== $diff,
			'source_available' => (bool) $source,
		);
	}

	/**
	 * Apply only a still-current, user/session-bound confirmation.
	 *
	 * @param int    $post_id Translation id.
	 * @param string $language Report language.
	 * @param string $token Confirmation nonce.
	 * @return string Resolved, skipped or failed.
	 */
	public function resolve_confirmed( $post_id, $language, $token ) {
		$row = $this->confirmation_for( $post_id, $language, false );
		if ( null === $row || ! wp_verify_nonce( $token, 'wakalang_resolve_' . $post_id . '_' . $row['fingerprint'] ) ) {
			return 'skipped';
		}
		return $this->translations->clear_confirmed_needs_update( $row['link'], $row['source'], $row['source_language'], $row['target_type'] );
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
