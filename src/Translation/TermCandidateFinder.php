<?php
/**
 * Searches existing taxonomy terms to offer as translation-group link candidates.
 *
 * @package WakaLang
 */

namespace WakaLang\Translation;

use WakaLang\Infrastructure\TranslatableTaxonomies;
use WakaLang\Language\LanguageRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Backs the term-editor "link an existing term" search (issue #442): finds
 * terms that already carry a WakaLang translation link and shapes them into a
 * name/language/taxonomy/URL payload the admin UI can render, so an editor can
 * pick a translation target instead of typing its term ID.
 *
 * A term with no translation link yet is not offered as a candidate — joining
 * one would not actually establish a shared group (see
 * {@see TranslationGroupResolver::resolve_target_group()}), so surfacing it
 * here would be misleading. The raw term-ID field remains available for that
 * and any other advanced case. Mirrors {@see TranslationCandidateFinder}
 * (posts); the taxonomy scope stands in for the post-type filter, since a term
 * screen is always scoped to a single taxonomy.
 */
class TermCandidateFinder {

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
	 * Translatable taxonomy resolver.
	 *
	 * @var TranslatableTaxonomies
	 */
	private $taxonomies;

	/**
	 * Constructor.
	 *
	 * @param TranslationRepository       $translations Translation links repository.
	 * @param LanguageRepository          $languages    Language registry.
	 * @param TranslatableTaxonomies|null $taxonomies   Translatable taxonomy resolver
	 *                                                   (search-scope validation); defaults
	 *                                                   to a new instance (injectable for
	 *                                                   testing / shared wiring).
	 */
	public function __construct( TranslationRepository $translations, LanguageRepository $languages, ?TranslatableTaxonomies $taxonomies = null ) {
		$this->translations = $translations;
		$this->languages    = $languages;
		$this->taxonomies   = null !== $taxonomies ? $taxonomies : new TranslatableTaxonomies();
	}

	/**
	 * Whether a taxonomy is a valid candidate-search scope: a public,
	 * UI-visible taxonomy, the same set {@see \WakaLang\Admin\TermTranslationFields}
	 * exposes term-translation fields on.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return bool
	 */
	public function is_allowed_taxonomy( $taxonomy ) {
		return $this->taxonomies->supports( $taxonomy );
	}

	/**
	 * Shape one term into a candidate payload, or null if it should not be
	 * offered: it is the term being edited, it carries no translation link, or
	 * its linked language no longer exists / is disabled.
	 *
	 * @param object $term             Term-like object with term_id, name, taxonomy.
	 * @param int    $current_term_id  The term being edited.
	 * @param string $current_language Language currently selected for the
	 *                                 edited term; '' skips the conflict check.
	 * @return array<string,mixed>|null
	 */
	public function describe_candidate( $term, $current_term_id, $current_language = '' ) {
		if ( (int) $term->term_id === (int) $current_term_id ) {
			return null;
		}

		return $this->shape_candidate( $term, $this->translations->find_for_object( 'term', (int) $term->term_id ), $current_term_id, $current_language );
	}

	/**
	 * Shape one term + its already-resolved translation link into a candidate
	 * payload, or null if it should not be offered (no link, or its language no
	 * longer exists / is disabled). Split from describe_candidate() so search()
	 * can supply a link resolved via a single batched lookup instead of one
	 * query per term.
	 *
	 * @param object               $term             Term-like object with term_id, name, taxonomy.
	 * @param TranslationLink|null $link             The term's translation link, if any.
	 * @param int                  $current_term_id  The term being edited.
	 * @param string               $current_language Language currently selected for the
	 *                                                edited term; '' skips the conflict check.
	 * @return array<string,mixed>|null
	 */
	private function shape_candidate( $term, $link, $current_term_id, $current_language ) {
		if ( null === $link ) {
			return null;
		}

		$language = $this->languages->get( $link->language_code() );
		if ( null === $language || ! $language->is_enabled() ) {
			return null;
		}

		$taxonomy = isset( $term->taxonomy ) ? (string) $term->taxonomy : '';
		$url      = get_term_link( (int) $term->term_id, $taxonomy );

		return array(
			'id'             => (int) $term->term_id,
			'title'          => (string) $term->name,
			'taxonomy'       => $taxonomy,
			'url'            => is_wp_error( $url ) ? '' : (string) $url,
			'language'       => $language->code(),
			'language_label' => $language->display_name(),
			'conflict'       => $this->conflicts_with_current_language( $link, $current_term_id, $current_language ),
		);
	}

	/**
	 * Whether joining this candidate's group would collide with a different
	 * term already occupying the editor's currently selected language slot.
	 *
	 * @param TranslationLink $link              Candidate's translation link.
	 * @param int             $current_term_id   The term being edited.
	 * @param string          $current_language  Language currently selected for the edited term.
	 * @return bool
	 */
	private function conflicts_with_current_language( TranslationLink $link, $current_term_id, $current_language ) {
		if ( '' === $current_language ) {
			return false;
		}

		$occupant = $this->translations->find_in_group_by_language( $link->group_id(), 'term', $current_language );

		return null !== $occupant && $occupant->object_id() !== (int) $current_term_id;
	}

	/**
	 * Search for candidate terms by name/ID within a taxonomy.
	 *
	 * Recognized $args keys: `search` (free-text name search, or a bare term
	 * ID), `language` (restrict to candidates linked in this language),
	 * `taxonomy` (required; must be an allowed taxonomy or the search returns
	 * nothing), `exclude` (the term being edited, never returned),
	 * `current_language` (language currently selected for the edited term,
	 * used for conflict detection) and `limit` (maximum results, default 20,
	 * capped at 50).
	 *
	 * @param array<string,mixed> $args Search filters.
	 * @return array<int,array<string,mixed>>
	 */
	public function search( array $args ) {
		$taxonomy = isset( $args['taxonomy'] ) ? (string) $args['taxonomy'] : '';
		if ( ! $this->is_allowed_taxonomy( $taxonomy ) ) {
			return array();
		}

		$search           = isset( $args['search'] ) ? trim( (string) $args['search'] ) : '';
		$language         = isset( $args['language'] ) ? (string) $args['language'] : '';
		$exclude          = isset( $args['exclude'] ) ? (int) $args['exclude'] : 0;
		$current_language = isset( $args['current_language'] ) ? (string) $args['current_language'] : '';
		$limit            = isset( $args['limit'] ) ? max( 1, min( 50, (int) $args['limit'] ) ) : 20;

		$terms = $this->query_terms( $search, $taxonomy, $exclude, $limit );

		// One batched lookup instead of one query per term.
		$links = $this->translations->find_for_objects(
			'term',
			array_map(
				static function ( $term ) {
					return (int) $term->term_id;
				},
				$terms
			)
		);

		$candidates = array();
		foreach ( $terms as $term ) {
			$link = isset( $links[ (int) $term->term_id ] ) ? $links[ (int) $term->term_id ] : null;
			if ( null !== $link && '' !== $language && $link->language_code() !== $language ) {
				continue;
			}

			$candidate = $this->shape_candidate( $term, $link, $exclude, $current_language );
			if ( null === $candidate ) {
				continue;
			}

			$candidates[] = $candidate;
			if ( count( $candidates ) >= $limit ) {
				break;
			}
		}

		return $candidates;
	}

	/**
	 * Run the underlying term query. Split out so the candidate-shaping logic
	 * above stays independently unit-testable without a real WP_Term_Query.
	 *
	 * @param string $search   Free-text/ID search term.
	 * @param string $taxonomy Allowed taxonomy to search within.
	 * @param int    $exclude  Term id to exclude.
	 * @param int    $limit    Result cap.
	 * @return object[]
	 */
	private function query_terms( $search, $taxonomy, $exclude, $limit ) {
		$query_args = array(
			'taxonomy'   => $taxonomy,
			'number'     => max( $limit * 2, 20 ),
			'orderby'    => 'name',
			'order'      => 'ASC',
			'exclude'    => $exclude > 0 ? array( $exclude ) : array(),
			'hide_empty' => false,
		);

		if ( '' !== $search ) {
			$query_args['search'] = $search;
		}

		$terms = get_terms( $query_args );

		if ( '' !== $search && ctype_digit( $search ) ) {
			$terms = $this->with_direct_id_lookup( $terms, (int) $search, $taxonomy, $exclude );
		}

		return $terms;
	}

	/**
	 * Prepend a direct ID lookup to the result set when the search term is a
	 * bare numeric ID and the query above did not already surface it.
	 *
	 * @param object[] $terms    Terms found by the text search.
	 * @param int      $id       Candidate term id.
	 * @param string   $taxonomy Allowed taxonomy.
	 * @param int      $exclude  Term id to exclude.
	 * @return object[]
	 */
	private function with_direct_id_lookup( array $terms, $id, $taxonomy, $exclude ) {
		if ( $id === $exclude ) {
			return $terms;
		}

		foreach ( $terms as $term ) {
			if ( (int) $term->term_id === $id ) {
				return $terms;
			}
		}

		$direct = get_term( $id, $taxonomy );
		if (
			null === $direct
			|| is_wp_error( $direct )
			|| (string) $direct->taxonomy !== $taxonomy
		) {
			return $terms;
		}

		array_unshift( $terms, $direct );

		return $terms;
	}
}
