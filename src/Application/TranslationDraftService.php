<?php
/**
 * Pure logic for creating a translation draft and linking it into a group.
 *
 * @package WakaLang
 */

namespace WakaLang\Application;

use WakaLang\Language\LanguageRepository;
use WakaLang\Translation\TranslationRepository;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Creates a draft post for a target language and links it into the source post's
 * translation group.
 *
 * Extracted from {@see \WakaLang\Admin\PostTranslationMetaBox::handle_create_translation}
 * so the admin meta box, the WordPress Abilities surface and the WP-CLI command
 * all share one implementation. This service owns no transport concerns — no
 * `$_GET`, nonce, capability check, `wp_die()` or redirect; the caller owns those.
 * Errors are returned as {@see WP_Error} so every surface can map them to its own
 * idiom.
 */
class TranslationDraftService {

	/**
	 * Translation links repository.
	 *
	 * @var TranslationRepository
	 */
	private $translations;

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $languages;

	/**
	 * Constructor.
	 *
	 * @param TranslationRepository $translations Translation links repository.
	 * @param LanguageRepository    $languages    Language registry.
	 */
	public function __construct( TranslationRepository $translations, LanguageRepository $languages ) {
		$this->translations = $translations;
		$this->languages    = $languages;
	}

	/**
	 * Create a draft translation of a post for a target language.
	 *
	 * @param int    $source_post_id  Source post id.
	 * @param string $target_language Target language code.
	 * @return int|WP_Error New draft post id, or a WP_Error describing the failure.
	 */
	public function create_draft( $source_post_id, $target_language ) {
		$source_post_id  = (int) $source_post_id;
		$target_language = (string) $target_language;

		if ( ! $this->languages->is_valid_code( $target_language ) ) {
			return new WP_Error(
				'wakalang_invalid_language',
				__( 'Unknown target language.', 'wakalang' )
			);
		}

		$source_post = get_post( $source_post_id );
		if ( ! $source_post ) {
			return new WP_Error(
				'wakalang_source_not_found',
				__( 'Source post not found.', 'wakalang' )
			);
		}

		$source_link = $this->translations->find_for_object( 'post', $source_post_id );
		$source_lang = $source_link ? $source_link->language_code() : $this->languages->default_code();
		$group_id    = $source_link ? $source_link->group_id() : null;
		$post_type   = (string) $source_post->post_type;

		// Ensure the source itself is linked so the group exists before we branch off it.
		if ( null === $group_id ) {
			$group_id = $this->translations->link( 'post', $source_post_id, $source_lang, null, $post_type );
		}

		if ( null === $group_id ) {
			return new WP_Error(
				'wakalang_link_failed',
				__( 'Could not prepare the translation group for the source post.', 'wakalang' )
			);
		}

		// Guard before inserting so a taken language slot never leaves an orphaned draft.
		if ( null !== $this->translations->find_in_group_by_language( $group_id, 'post', $target_language ) ) {
			return new WP_Error(
				'wakalang_translation_exists',
				__( 'A translation for that language already exists in this group.', 'wakalang' )
			);
		}

		$new_id = wp_insert_post(
			array(
				'post_title'  => $source_post->post_title,
				'post_type'   => $post_type,
				'post_status' => 'draft',
			)
		);

		// wp_insert_post() returns the new id (>0) or 0; no WP_Error without $wp_error.
		if ( ! ( $new_id > 0 ) ) {
			return new WP_Error(
				'wakalang_draft_failed',
				__( 'Could not create the translation draft.', 'wakalang' )
			);
		}

		$linked = $this->translations->link( 'post', (int) $new_id, $target_language, $group_id, $post_type, $source_lang );
		if ( null === $linked ) {
			return new WP_Error(
				'wakalang_link_failed',
				__( 'Created the draft but could not link it to the translation group.', 'wakalang' )
			);
		}

		return (int) $new_id;
	}
}
