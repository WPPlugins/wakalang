<?php
/**
 * Pure logic for creating a term translation and linking it into a group.
 *
 * @package WakaLang
 */

namespace WakaLang\Application;

use WakaLang\Language\LanguageRepository;
use WakaLang\Translation\TranslationRepository;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Creates a term for a target language (name duplicated from the source term)
 * and links it into the source term's translation group. Mirrors
 * {@see TranslationDraftService} (posts); terms have no draft status, so the
 * new term is live immediately, in the source term's own taxonomy.
 *
 * No transport concerns — no `$_GET`, nonce, capability check or redirect; the
 * caller (the term-editor "Create translation" action) owns those. Errors are
 * returned as {@see WP_Error}.
 */
class TermTranslationDraftService {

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
	 * Create a term translation of a source term for a target language.
	 *
	 * @param int    $source_term_id  Source term id.
	 * @param string $target_language Target language code.
	 * @return int|WP_Error New term id, or a WP_Error describing the failure.
	 */
	public function create_draft( $source_term_id, $target_language ) {
		$source_term_id  = (int) $source_term_id;
		$target_language = (string) $target_language;

		if ( ! $this->languages->is_valid_code( $target_language ) ) {
			return new WP_Error(
				'wakalang_invalid_language',
				__( 'Unknown target language.', 'wakalang' )
			);
		}

		$source_term = get_term( $source_term_id );
		if ( ! $source_term || is_wp_error( $source_term ) ) {
			return new WP_Error(
				'wakalang_source_not_found',
				__( 'Source term not found.', 'wakalang' )
			);
		}

		$taxonomy    = (string) $source_term->taxonomy;
		$source_link = $this->translations->find_for_object( 'term', $source_term_id );
		$source_lang = $source_link ? $source_link->language_code() : $this->languages->default_code();
		$group_id    = $source_link ? $source_link->group_id() : null;

		// Ensure the source itself is linked so the group exists before we branch off it.
		if ( null === $group_id ) {
			$group_id = $this->translations->link( 'term', $source_term_id, $source_lang, null, $taxonomy );
		}

		if ( null === $group_id ) {
			return new WP_Error(
				'wakalang_link_failed',
				__( 'Could not prepare the translation group for the source term.', 'wakalang' )
			);
		}

		// Guard before inserting so a taken language slot never leaves an orphaned term.
		if ( null !== $this->translations->find_in_group_by_language( $group_id, 'term', $target_language ) ) {
			return new WP_Error(
				'wakalang_translation_exists',
				__( 'A translation for that language already exists in this group.', 'wakalang' )
			);
		}

		$inserted = wp_insert_term( (string) $source_term->name, $taxonomy );
		if ( is_wp_error( $inserted ) ) {
			return new WP_Error(
				'wakalang_draft_failed',
				__( 'Could not create the translation term.', 'wakalang' )
			);
		}

		$new_id = (int) $inserted['term_id'];

		$linked = $this->translations->link( 'term', $new_id, $target_language, $group_id, $taxonomy, $source_lang );
		if ( null === $linked ) {
			return new WP_Error(
				'wakalang_link_failed',
				__( 'Created the term but could not link it to the translation group.', 'wakalang' )
			);
		}

		return $new_id;
	}
}
