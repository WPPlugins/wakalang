<?php
/**
 * Public Translation Graph REST field for taxonomy terms.
 *
 * @package WakaLang
 */

namespace WakaLang\Rest;

use WakaLang\Infrastructure\TranslatableTaxonomies;
use WakaLang\Language\LanguageRepository;
use WakaLang\Translation\TranslationGraphBuilder;
use WakaLang\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the same read-only `wakalang` object as {@see PostTranslationsField} to
 * the core term REST responses (Issue #740), so a headless front end can build
 * a category/tag language switcher from first-party data.
 *
 * Registered on every taxonomy that is both translatable
 * ({@see TranslatableTaxonomies}) and exposed in REST (`show_in_rest`). The
 * payload comes from {@see TranslationGraphBuilder::build_many_terms()}, the
 * same builder the WPGraphQL adapter uses for term types, so REST and GraphQL
 * cannot drift apart:
 *
 * - a member appears only when its taxonomy is publicly viewable and its URL
 *   resolves through the guard-protected `wakalang_translate_term_url` filter
 *   (an archive-excluded or unresolvable member is dropped, never faked);
 * - the field is read-only (no `update_callback`) and not user-scoped, so the
 *   response stays cacheable.
 *
 * N+1 avoidance mirrors the post field: core's terms controller loads a
 * collection page through get_terms(), whose `get_terms` filter
 * {@see prime_from_terms()} uses to batch-build the whole page before the
 * per-item `get_callback` runs. A single-term request falls back to
 * {@see build()}.
 */
class TermTranslationsField {

	/**
	 * Shared, batchable payload builder.
	 *
	 * @var TranslationGraphBuilder
	 */
	private $graph;

	/**
	 * Translatable taxonomy resolver.
	 *
	 * @var TranslatableTaxonomies
	 */
	private $taxonomies;

	/**
	 * Translation links repository (cheap existence probe before priming).
	 *
	 * @var TranslationRepository
	 */
	private $translations;

	/**
	 * Batch-primed payloads keyed by term id (see PostTranslationsField::$primed
	 * for the lifetime caveat, which applies unchanged).
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private $primed = array();

	/**
	 * Constructor.
	 *
	 * @param TranslationRepository  $translations Translation links repository.
	 * @param LanguageRepository     $languages    Language registry.
	 * @param TranslatableTaxonomies $taxonomies   Translatable taxonomy resolver.
	 */
	public function __construct(
		TranslationRepository $translations,
		LanguageRepository $languages,
		TranslatableTaxonomies $taxonomies
	) {
		$this->graph        = new TranslationGraphBuilder( $translations, $languages );
		$this->taxonomies   = $taxonomies;
		$this->translations = $translations;
	}

	/**
	 * Hook field registration into the REST API.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'register_fields' ) );
	}

	/**
	 * Register the read-only `wakalang` field on every eligible taxonomy.
	 *
	 * @return void
	 */
	public function register_fields() {
		$taxonomies = $this->registered_taxonomies();

		foreach ( $taxonomies as $taxonomy ) {
			register_rest_field(
				$taxonomy,
				PostTranslationsField::FIELD,
				array(
					'get_callback' => array( $this, 'get_field' ),
					'schema'       => self::schema(),
				)
			);
		}

		if ( ! empty( $taxonomies ) ) {
			add_filter( 'get_terms', array( $this, 'prime_from_terms' ), 10, 3 );
		}
	}

	/**
	 * The taxonomies the field is registered on: translatable AND REST-exposed.
	 *
	 * @return string[]
	 */
	public function registered_taxonomies() {
		$eligible = array();

		foreach ( $this->taxonomies->all() as $taxonomy ) {
			$object = get_taxonomy( $taxonomy );
			if ( is_object( $object ) && ! empty( $object->show_in_rest ) ) {
				$eligible[] = $taxonomy;
			}
		}

		return $eligible;
	}

	/**
	 * Batch-prime the term graph for a REST term collection page.
	 *
	 * Scoped to a REST request, to a query over at least one taxonomy this
	 * field is registered on, and to a site with at least one translation link.
	 *
	 * @param mixed $terms      get_terms() result.
	 * @param mixed $taxonomies Queried taxonomies.
	 * @param mixed $args       get_terms() args (unused).
	 * @return mixed $terms, unchanged.
	 */
	public function prime_from_terms( $terms, $taxonomies, $args = array() ) {
		unset( $args );

		if ( ! is_array( $terms ) || empty( $terms ) || ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return $terms;
		}

		$queried = is_array( $taxonomies ) ? $taxonomies : array( $taxonomies );
		if ( ! array_intersect( array_map( 'strval', $queried ), $this->registered_taxonomies() ) || ! $this->translations->has_links() ) {
			return $terms;
		}

		$ids = array();
		foreach ( $terms as $term ) {
			if ( is_object( $term ) && isset( $term->term_id ) && (int) $term->term_id > 0 ) {
				$ids[] = (int) $term->term_id;
			}
		}

		if ( ! empty( $ids ) ) {
			$this->primed = $this->graph->build_many_terms( $ids ) + $this->primed;
		}

		return $terms;
	}

	/**
	 * REST `get_callback` for the field.
	 *
	 * @param mixed $response The prepared term response (array from core).
	 * @return array<string,mixed>
	 */
	public function get_field( $response ) {
		$term_id = is_array( $response ) && isset( $response['id'] ) ? (int) $response['id'] : 0;

		return isset( $this->primed[ $term_id ] ) ? $this->primed[ $term_id ] : $this->build( $term_id );
	}

	/**
	 * Build the translation-graph payload for a term.
	 *
	 * @param int $term_id Term id.
	 * @return array<string,mixed>
	 */
	public function build( $term_id ) {
		return $this->graph->build_term( (int) $term_id );
	}

	/**
	 * The JSON schema published in the REST index for this field: the post
	 * field's stable shape, with term wording.
	 *
	 * @return array<string,mixed>
	 */
	public static function schema() {
		$schema = PostTranslationsField::schema();

		$schema['properties']['language']['description']     = __( "The term's own language code.", 'wakalang' );
		$schema['properties']['group_id']['description']     = __( 'Translation group id (empty when the term is not linked).', 'wakalang' );
		$schema['properties']['translations']['description'] = __( 'Publicly viewable sibling term translations, including this term.', 'wakalang' );

		return $schema;
	}
}
