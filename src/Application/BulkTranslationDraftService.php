<?php
/**
 * Creates translation drafts for a bulk selection of (post, language) pairs.
 *
 * @package WakaLang
 */

namespace WakaLang\Application;

defined( 'ABSPATH' ) || exit;

/**
 * The Translation Hub matrix (issue #443) lets an editor tick several
 * untranslated cells across different rows and languages at once. This is the
 * shared batch-loop logic, mirroring {@see DefaultLanguageAssignmentService::assign_ids()}
 * and {@see NeedsUpdateResolutionService::resolve_ids()}'s shape: each pair is
 * handled independently through the same {@see TranslationDraftService::create_draft()}
 * the post-editor meta box's single "Create translation" action uses
 * (`\WakaLang\Admin\PostTranslationMetaBox::handle_create_translation()`), so
 * validation, group prep and linking cannot drift between the single-cell and
 * bulk paths. Capability and nonce are the caller's admin-boundary concern, the
 * same split those two services document.
 */
class BulkTranslationDraftService {

	/**
	 * Shared draft-creation logic (no transport concerns).
	 *
	 * @var TranslationDraftService
	 */
	private $draft_service;

	/**
	 * Constructor.
	 *
	 * @param TranslationDraftService $draft_service Shared draft-creation logic.
	 */
	public function __construct( TranslationDraftService $draft_service ) {
		$this->draft_service = $draft_service;
	}

	/**
	 * Create a draft translation for every (post id, language code) pair.
	 *
	 * A pair with no post id or no language is skipped without ever reaching
	 * the draft service (the language code shape is otherwise validated by
	 * {@see TranslationDraftService::create_draft()} itself, which already
	 * returns a `WP_Error` for an unknown target language or a language slot
	 * already taken in the group). A repeated (post id, language) pair is
	 * processed once, mirroring how {@see DefaultLanguageAssignmentService::assign_ids()}
	 * and {@see NeedsUpdateResolutionService::resolve_ids()} de-duplicate their
	 * own id lists before acting.
	 *
	 * @param array<int,array{post_id?:int,language?:string}> $pairs Candidate pairs.
	 * @return array{created:int,skipped:int}
	 */
	public function create_for_pairs( array $pairs ) {
		$result = array(
			'created' => 0,
			'skipped' => 0,
		);

		$seen = array();

		foreach ( $pairs as $pair ) {
			$post_id  = isset( $pair['post_id'] ) ? (int) $pair['post_id'] : 0;
			$language = isset( $pair['language'] ) ? (string) $pair['language'] : '';

			if ( $post_id <= 0 || '' === $language ) {
				++$result['skipped'];
				continue;
			}

			$key = $post_id . ':' . $language;
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;

			$created = $this->draft_service->create_draft( $post_id, $language );

			if ( is_wp_error( $created ) ) {
				++$result['skipped'];
				continue;
			}

			++$result['created'];
		}

		return $result;
	}
}
