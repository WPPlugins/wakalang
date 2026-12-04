<?php
/**
 * Translation-group abilities (link / unlink / list / draft / resolve).
 *
 * @package WakaLang
 */

namespace WakaLang\Abilities;

use WakaLang\Application\TranslationDraftService;
use WakaLang\Infrastructure\Options;
use WakaLang\Infrastructure\TranslatablePostTypes;
use WakaLang\Language\LanguageRepository;
use WakaLang\Translation\TranslationCandidateFinder;
use WakaLang\Translation\SourceChangeDiffLocator;
use WakaLang\Translation\StructureCheckStore;
use WakaLang\Translation\TranslationLink;
use WakaLang\Translation\TranslationRepository;
use WakaLang\Translation\TranslationResolver;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the translation-group abilities for the AI-native surface.
 *
 * Thin adapters over {@see TranslationRepository}, {@see TranslationResolver} and
 * the shared {@see TranslationDraftService}. Every write is gated on the per-object
 * `edit_post` capability and is **never** MCP-public.
 */
class TranslationAbilities {

	use AbilitySupport;

	/**
	 * Translation links repository.
	 *
	 * @var TranslationRepository
	 */
	private $translations;

	/**
	 * Translation target resolver.
	 *
	 * @var TranslationResolver
	 */
	private $resolver;

	/**
	 * Shared draft-creation logic.
	 *
	 * @var TranslationDraftService
	 */
	private $drafts;

	/**
	 * Language registry (for validating language codes).
	 *
	 * @var LanguageRepository
	 */
	private $languages;

	/**
	 * Existing-post candidate finder.
	 *
	 * @var TranslationCandidateFinder
	 */
	private $candidates;

	/**
	 * Source-content change diff locator shared with the classic editor.
	 *
	 * @var SourceChangeDiffLocator|null
	 */
	private $source_diff;

	/**
	 * Stored structure-check results (Issue #715).
	 *
	 * @var StructureCheckStore
	 */
	private $structure;

	/**
	 * Constructor.
	 *
	 * @param TranslationRepository           $translations Translation links repository.
	 * @param TranslationResolver             $resolver     Translation target resolver.
	 * @param TranslationDraftService         $drafts       Shared draft-creation logic.
	 * @param LanguageRepository              $languages    Language registry.
	 * @param TranslationCandidateFinder|null $candidates   Candidate search service.
	 * @param SourceChangeDiffLocator|null    $source_diff  Source-change diff locator.
	 * @param StructureCheckStore|null        $structure    Stored structure-check results.
	 */
	public function __construct(
		TranslationRepository $translations,
		TranslationResolver $resolver,
		TranslationDraftService $drafts,
		LanguageRepository $languages,
		?TranslationCandidateFinder $candidates = null,
		?SourceChangeDiffLocator $source_diff = null,
		?StructureCheckStore $structure = null
	) {
		$this->translations = $translations;
		$this->resolver     = $resolver;
		$this->drafts       = $drafts;
		$this->languages    = $languages;
		$this->candidates   = null !== $candidates
			? $candidates
			: new TranslationCandidateFinder( $translations, $languages, new TranslatablePostTypes( new Options() ) );
		// Do not resolve the default language here. Plugin bootstrap can construct
		// the ability provider before an integration test or an importer writes the
		// language option; LanguageRepository intentionally caches per request.
		$this->source_diff = $source_diff;
		$this->structure   = null !== $structure ? $structure : new StructureCheckStore();
	}

	/**
	 * Register the translation abilities.
	 *
	 * @param callable $register Ability registrar (`wp_register_ability`-compatible).
	 * @return void
	 */
	public function register( callable $register ) {
		call_user_func( $register, 'wakalang/list-group', $this->list_group_ability() );
		call_user_func( $register, 'wakalang/link-translation', $this->link_ability() );
		call_user_func( $register, 'wakalang/unlink-translation', $this->unlink_ability() );
		call_user_func( $register, 'wakalang/create-translation-draft', $this->create_draft_ability() );
		call_user_func( $register, 'wakalang/resolve-translation', $this->resolve_ability() );
		call_user_func( $register, 'wakalang/search-translation-candidates', $this->search_candidates_ability() );
		call_user_func( $register, 'wakalang/get-source-post', $this->source_post_ability() );
	}

	/**
	 * Definition for `wakalang/list-group` (edit_post, read-only, not public).
	 *
	 * @return array<string,mixed>
	 */
	private function list_group_ability() {
		$translations = $this->translations;
		$languages    = $this->languages;
		$structure    = $this->structure;

		return array(
			'label'               => __( 'List a translation group', 'wakalang' ),
			'description'         => __( "List every language version linked to an object's translation group.", 'wakalang' ),
			'category'            => AbilityRegistrar::CATEGORY,
			'permission_callback' => $this->require_capability_for( 'edit_post', 'object_id' ),
			'input_schema'        => $this->object_ref_schema(),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'language' => array( 'type' => 'string' ),
					'group_id' => array( 'type' => 'string' ),
					'links'    => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => self::link_schema_properties(),
						),
					),
				),
			),
			'execute_callback'    => static function ( $input = null ) use ( $translations, $languages, $structure ) {
				$input       = is_array( $input ) ? $input : array();
				$object_type = isset( $input['object_type'] ) ? sanitize_key( (string) $input['object_type'] ) : 'post';
				$object_id   = isset( $input['object_id'] ) ? (int) $input['object_id'] : 0;

				$link = $translations->find_for_object( $object_type, $object_id );
				if ( null === $link ) {
					return array(
						'language' => $languages->default_code(),
						'group_id' => '',
						'links'    => array(),
					);
				}

				$members = $translations->translations_in_group( $link->group_id() );
				self::prime_link_posts( $members );

				$links = array();
				foreach ( $members as $member ) {
					$links[] = self::link_fields( $member, $structure );
				}

				return array(
					'language' => $link->language_code(),
					'group_id' => $link->group_id(),
					'links'    => $links,
				);
			},
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array( 'readonly' => true ),
			),
		);
	}

	/**
	 * Definition for `wakalang/link-translation` (edit_post, write, not public).
	 *
	 * @return array<string,mixed>
	 */
	private function link_ability() {
		$translations = $this->translations;
		$languages    = $this->languages;
		$structure    = $this->structure;

		return array(
			'label'               => __( 'Link a translation', 'wakalang' ),
			'description'         => __( 'Add an object to a translation group for a language (creating the group when none is given).', 'wakalang' ),
			'category'            => AbilityRegistrar::CATEGORY,
			'permission_callback' => $this->require_capability_for( 'edit_post', 'object_id' ),
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'object_type'          => array(
						'type'    => 'string',
						'default' => 'post',
					),
					'object_id'            => array( 'type' => 'integer' ),
					'language_code'        => array( 'type' => 'string' ),
					'group_id'             => array( 'type' => 'string' ),
					'source_language_code' => array( 'type' => 'string' ),
				),
				'required'             => array( 'object_id', 'language_code' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'group_id' => array( 'type' => 'string' ),
					'links'    => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => self::link_schema_properties(),
						),
					),
				),
			),
			'execute_callback'    => static function ( $input = null ) use ( $translations, $languages, $structure ) {
				$input         = is_array( $input ) ? $input : array();
				$object_type   = isset( $input['object_type'] ) ? sanitize_key( (string) $input['object_type'] ) : 'post';
				$object_id     = isset( $input['object_id'] ) ? (int) $input['object_id'] : 0;
				$language_code = isset( $input['language_code'] ) ? sanitize_key( (string) $input['language_code'] ) : '';
				$group_id      = isset( $input['group_id'] ) && '' !== $input['group_id'] ? (string) $input['group_id'] : null;
				$source        = isset( $input['source_language_code'] ) && '' !== $input['source_language_code']
					? sanitize_key( (string) $input['source_language_code'] )
					: null;

				if ( ! $languages->is_valid_code( $language_code ) ) {
					return new WP_Error( 'wakalang_invalid_language', __( 'Unknown language.', 'wakalang' ) );
				}

				$group = $translations->link( $object_type, $object_id, $language_code, $group_id, $object_type, $source );
				if ( null === $group ) {
					return new WP_Error(
						'wakalang_link_failed',
						__( 'Could not link the object (the language slot may already be taken).', 'wakalang' )
					);
				}

				$links = array();
				foreach ( $translations->translations_in_group( $group ) as $member ) {
					$links[] = self::link_fields( $member, $structure );
				}

				return array(
					'group_id' => $group,
					'links'    => $links,
				);
			},
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array( 'readonly' => false ),
			),
		);
	}

	/**
	 * Definition for `wakalang/unlink-translation` (edit_post, write, not public).
	 *
	 * @return array<string,mixed>
	 */
	private function unlink_ability() {
		$translations = $this->translations;

		return array(
			'label'               => __( 'Unlink a translation', 'wakalang' ),
			'description'         => __( 'Remove an object from its translation group.', 'wakalang' ),
			'category'            => AbilityRegistrar::CATEGORY,
			'permission_callback' => $this->require_capability_for( 'edit_post', 'object_id' ),
			'input_schema'        => $this->object_ref_schema(),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'unlinked' => array( 'type' => 'boolean' ),
				),
			),
			'execute_callback'    => static function ( $input = null ) use ( $translations ) {
				$input       = is_array( $input ) ? $input : array();
				$object_type = isset( $input['object_type'] ) ? sanitize_key( (string) $input['object_type'] ) : 'post';
				$object_id   = isset( $input['object_id'] ) ? (int) $input['object_id'] : 0;

				return array( 'unlinked' => (bool) $translations->unlink( $object_type, $object_id ) );
			},
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array( 'readonly' => false ),
			),
		);
	}

	/**
	 * Definition for `wakalang/search-translation-candidates` (admin-only,
	 * read-only, not public).
	 *
	 * This is the Abilities REST counterpart of the classic editor's AJAX search.
	 * Both surfaces delegate to the same finder so candidate filtering and the
	 * group-conflict check cannot drift between editors.
	 *
	 * @return array<string,mixed>
	 */
	private function search_candidates_ability() {
		$candidates = $this->candidates;

		return array(
			'label'               => __( 'Search translation candidates', 'wakalang' ),
			'description'         => __( 'Find existing linked posts that can be added to a translation group.', 'wakalang' ),
			'category'            => AbilityRegistrar::CATEGORY,
			'permission_callback' => static function ( $input = null ) {
				$input  = is_array( $input ) ? $input : array();
				$exclude = isset( $input['exclude'] ) ? (int) $input['exclude'] : 0;

				return $exclude > 0
					? current_user_can( 'edit_post', $exclude )
					: current_user_can( 'edit_posts' );
			},
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'search'           => array( 'type' => 'string' ),
					'language'         => array( 'type' => 'string' ),
					'post_type'        => array( 'type' => 'string' ),
					'status'           => array( 'type' => 'string' ),
					'exclude'          => array( 'type' => 'integer' ),
					'current_language' => array( 'type' => 'string' ),
					'limit'            => array( 'type' => 'integer' ),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'candidates' => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'id'             => array( 'type' => 'integer' ),
								'title'          => array( 'type' => 'string' ),
								'status'         => array( 'type' => 'string' ),
								'post_type'      => array( 'type' => 'string' ),
								'url'            => array( 'type' => 'string' ),
								'language'       => array( 'type' => 'string' ),
								'language_label' => array( 'type' => 'string' ),
								'group_id'       => array( 'type' => 'string' ),
								'conflict'       => array( 'type' => 'boolean' ),
							),
						),
					),
				),
			),
			'execute_callback'    => static function ( $input = null ) use ( $candidates ) {
				$input = is_array( $input ) ? $input : array();

				return array(
					'candidates' => $candidates->search(
						array(
							'search'           => isset( $input['search'] ) ? sanitize_text_field( (string) $input['search'] ) : '',
							'language'         => isset( $input['language'] ) ? sanitize_key( (string) $input['language'] ) : '',
							'post_type'        => isset( $input['post_type'] ) ? sanitize_key( (string) $input['post_type'] ) : '',
							'status'           => isset( $input['status'] ) ? sanitize_key( (string) $input['status'] ) : '',
							'exclude'          => isset( $input['exclude'] ) ? (int) $input['exclude'] : 0,
							'current_language' => isset( $input['current_language'] ) ? sanitize_key( (string) $input['current_language'] ) : '',
							'limit'            => isset( $input['limit'] ) ? (int) $input['limit'] : 20,
						)
					),
				);
			},
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array( 'readonly' => true ),
			),
		);
	}

	/**
	 * Definition for `wakalang/create-translation-draft` (edit_post, write, not public).
	 *
	 * @return array<string,mixed>
	 */
	private function create_draft_ability() {
		$drafts = $this->drafts;

		return array(
			'label'               => __( 'Create a translation draft', 'wakalang' ),
			'description'         => __( 'Create a draft post in a target language and link it to the source post\'s translation group.', 'wakalang' ),
			'category'            => AbilityRegistrar::CATEGORY,
			'permission_callback' => $this->require_capability_for( 'edit_post', 'source_post_id' ),
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'source_post_id'  => array( 'type' => 'integer' ),
					'target_language' => array( 'type' => 'string' ),
				),
				'required'             => array( 'source_post_id', 'target_language' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'post_id'  => array( 'type' => 'integer' ),
					'edit_url' => array( 'type' => 'string' ),
				),
			),
			'execute_callback'    => static function ( $input = null ) use ( $drafts ) {
				$input  = is_array( $input ) ? $input : array();
				$source = isset( $input['source_post_id'] ) ? (int) $input['source_post_id'] : 0;
				$target = isset( $input['target_language'] ) ? sanitize_key( (string) $input['target_language'] ) : '';

				$result = $drafts->create_draft( $source, $target );
				if ( is_wp_error( $result ) ) {
					return $result;
				}

				$edit_url = get_edit_post_link( (int) $result, 'raw' );

				return array(
					'post_id'  => (int) $result,
					'edit_url' => is_string( $edit_url ) ? $edit_url : '',
				);
			},
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array( 'readonly' => false ),
			),
		);
	}

	/**
	 * Definition for `wakalang/resolve-translation` (edit_post, read-only, not public).
	 *
	 * @return array<string,mixed>
	 */
	private function resolve_ability() {
		$resolver = $this->resolver;

		return array(
			'label'               => __( 'Resolve a translation', 'wakalang' ),
			'description'         => __( "Resolve an object's translation in a target language to its post id and URL.", 'wakalang' ),
			'category'            => AbilityRegistrar::CATEGORY,
			'permission_callback' => $this->require_capability_for( 'edit_post', 'object_id' ),
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'object_type'     => array(
						'type'    => 'string',
						'default' => 'post',
					),
					'object_id'       => array( 'type' => 'integer' ),
					'target_language' => array( 'type' => 'string' ),
				),
				'required'             => array( 'object_id', 'target_language' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'found'     => array( 'type' => 'boolean' ),
					'object_id' => array( 'type' => 'integer' ),
					'url'       => array( 'type' => 'string' ),
				),
			),
			'execute_callback'    => static function ( $input = null ) use ( $resolver ) {
				$input       = is_array( $input ) ? $input : array();
				$object_type = isset( $input['object_type'] ) ? sanitize_key( (string) $input['object_type'] ) : 'post';
				$object_id   = isset( $input['object_id'] ) ? (int) $input['object_id'] : 0;
				$target      = isset( $input['target_language'] ) ? sanitize_key( (string) $input['target_language'] ) : '';

				$resolved_id = $resolver->resolve_object_id( $object_type, $object_id, $target );
				$url         = $resolver->resolve_permalink( $object_type, $object_id, $target, false );

				return array(
					'found'     => null !== $resolved_id,
					'object_id' => null === $resolved_id ? 0 : (int) $resolved_id,
					'url'       => (string) $url,
				);
			},
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array( 'readonly' => true ),
			),
		);
	}

	/**
	 * Definition for `wakalang/get-source-post` (both posts must be editable).
	 *
	 * This ability is intentionally not public: its response contains the source
	 * post's title and block content. The editor uses it for the permission-gated
	 * Source tab, while the classic editor continues to use the same diff locator
	 * directly for its stale-translation notice.
	 *
	 * @return array<string,mixed>
	 */
	private function source_post_ability() {
		$translations          = $this->translations;
		$languages             = $this->languages;
		$source_diff           = $this->source_diff;
		$empty_source_response = static function () {
			return array(
				'found'           => false,
				'source_id'       => 0,
				'source_language' => '',
				'title'           => '',
				'blocks'          => array(),
				'diff'            => null,
			);
		};

		$find_source_link = static function ( $object_id ) use ( $translations, $languages ) {
			$current = $translations->find_for_object( 'post', (int) $object_id );
			if ( null === $current ) {
				return array( null, null );
			}

			$source = $translations->find_in_group_by_language(
				$current->group_id(),
				$current->object_type(),
				$languages->default_code()
			);

			if ( null === $source || $source->object_id() === $current->object_id() ) {
				return array( $current, null );
			}

			return array( $current, $source );
		};

		return array(
			'label'               => __( 'Get the editable source post', 'wakalang' ),
			'description'         => __( 'Read the default-language source post and its available change diff for an editable translation.', 'wakalang' ),
			'category'            => AbilityRegistrar::CATEGORY,
			'permission_callback' => static function ( $input = null ) use ( $find_source_link ) {
				$input       = is_array( $input ) ? $input : array();
				$object_type = isset( $input['object_type'] ) ? sanitize_key( (string) $input['object_type'] ) : 'post';
				$object_id   = isset( $input['object_id'] ) ? (int) $input['object_id'] : 0;

				// Keep the order explicit: the current editor post is checked before
				// resolving or checking the source, matching #439's fail-closed rule.
				if ( 'post' !== $object_type || $object_id <= 0 || ! current_user_can( 'edit_post', $object_id ) ) {
					return false;
				}

				list( $current, $source ) = call_user_func( $find_source_link, $object_id );
				if ( null === $current || null === $source ) {
					return false;
				}

				return current_user_can( 'edit_post', $source->object_id() );
			},
			'input_schema'        => $this->object_ref_schema(),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'found'           => array( 'type' => 'boolean' ),
					'source_id'       => array( 'type' => 'integer' ),
					'source_language' => array( 'type' => 'string' ),
					'title'           => array( 'type' => 'string' ),
					'blocks'          => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'name'       => array( 'type' => 'string' ),
								'html'       => array( 'type' => 'string' ),
								'serialized' => array( 'type' => 'string' ),
							),
						),
					),
					'diff'            => array(
						'type'       => array( 'object', 'null' ),
						'properties' => array(
							'title'   => array( 'type' => 'array' ),
							'content' => array( 'type' => 'array' ),
						),
					),
				),
			),
			'execute_callback'    => static function ( $input = null ) use ( $find_source_link, $source_diff, $empty_source_response, $translations, $languages ) {
				$input       = is_array( $input ) ? $input : array();
				$object_type = isset( $input['object_type'] ) ? sanitize_key( (string) $input['object_type'] ) : 'post';
				$object_id   = isset( $input['object_id'] ) ? (int) $input['object_id'] : 0;
				list( $current, $source ) = call_user_func( $find_source_link, $object_id );

				if ( 'post' !== $object_type || null === $current || null === $source ) {
					return call_user_func( $empty_source_response );
				}

				$source_post = get_post( $source->object_id() );
				if ( ! is_object( $source_post ) ) {
					return call_user_func( $empty_source_response );
				}

				$content = (string) $source_post->post_content;
				$blocks  = function_exists( 'parse_blocks' ) ? parse_blocks( $content ) : array();

				$diff = null;
				if ( $current->needs_update() ) {
					$diff_locator = null !== $source_diff
						? $source_diff
						: new SourceChangeDiffLocator( $translations, $languages->default_code() );
					$diff = $diff_locator->for_link( $current );
				}

				return array(
					'found'           => true,
					'source_id'       => $source->object_id(),
					'source_language' => $source->language_code(),
					'title'           => (string) $source_post->post_title,
					'blocks'          => self::source_block_fields( $blocks ),
					'diff'            => $diff,
				);
			},
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array( 'readonly' => true ),
			),
		);
	}

	/**
	 * The shared `{object_type, object_id}` input schema.
	 *
	 * @return array<string,mixed>
	 */
	private function object_ref_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'object_type' => array(
					'type'    => 'string',
					'default' => 'post',
				),
				'object_id'   => array( 'type' => 'integer' ),
			),
			'required'             => array( 'object_id' ),
			'additionalProperties' => false,
		);
	}

	/**
	 * JSON-schema property map for a translation link.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function link_schema_properties() {
		return array(
			'object_type'          => array( 'type' => 'string' ),
			'object_subtype'       => array( 'type' => 'string' ),
			'object_id'            => array( 'type' => 'integer' ),
			'language_code'        => array( 'type' => 'string' ),
			'source_language_code' => array( 'type' => 'string' ),
			'translation_status'   => array( 'type' => 'string' ),
			'post_status'          => array( 'type' => 'string' ),
			'needs_update'         => array( 'type' => 'boolean' ),
			'structure_mismatch'   => array( 'type' => 'boolean' ),
			'structure_findings'   => array(
				'type'  => 'array',
				'items' => array( 'type' => 'string' ),
			),
		);
	}

	/**
	 * Shape a link into its output fields.
	 *
	 * @param TranslationLink          $link      Link.
	 * @param StructureCheckStore|null $structure Stored structure-check results.
	 * @return array<string,mixed>
	 */
	private static function link_fields( TranslationLink $link, ?StructureCheckStore $structure = null ) {
		$post               = get_post( $link->object_id() );
		$structure_mismatch = false;
		$structure_findings = array();

		if ( null !== $structure ) {
			$stored = $structure->get( $link->object_id() );
			if ( null !== $stored && ! empty( $stored['mismatch'] ) ) {
				$structure_mismatch = true;
				$structure_findings = StructureCheckStore::labels( $stored['findings'] );
			}
		}

		return array(
			'object_type'          => $link->object_type(),
			'object_subtype'       => (string) $link->object_subtype(),
			'object_id'            => $link->object_id(),
			'language_code'        => $link->language_code(),
			'source_language_code' => (string) $link->source_language_code(),
			'translation_status'   => $link->translation_status(),
			'post_status'          => $post ? (string) $post->post_status : '',
			'needs_update'         => $link->needs_update(),
			'structure_mismatch'   => $structure_mismatch,
			'structure_findings'   => $structure_findings,
		);
	}

	/**
	 * Prime post objects and meta for a group's members in one batch.
	 *
	 * @param TranslationLink[] $members Group members.
	 * @return void
	 */
	private static function prime_link_posts( array $members ) {
		$ids = array();
		foreach ( $members as $member ) {
			if ( 'post' === $member->object_type() ) {
				$ids[] = $member->object_id();
			}
		}

		$ids = array_values( array_unique( $ids ) );
		if ( empty( $ids ) || ! function_exists( '_prime_post_caches' ) ) {
			return;
		}

		_prime_post_caches( $ids, false, true );
	}

	/**
	 * Reduce parsed blocks to the fields the editor needs for preview and copy.
	 *
	 * The serialized value is kept separate from the sanitized preview HTML: the
	 * former must round-trip exactly through `wp.blocks.parse()` for copying, while
	 * the latter is only for read-only display in the authenticated editor panel.
	 *
	 * @param array<int,mixed> $blocks Parsed top-level blocks.
	 * @return array<int,array{name:string,html:string,serialized:string}>
	 */
	private static function source_block_fields( array $blocks ) {
		$fields = array();

		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}

			$html     = self::source_block_preview( $block );
			$fields[] = array(
				'name'       => isset( $block['blockName'] ) && is_string( $block['blockName'] ) ? $block['blockName'] : '',
				'html'       => wp_kses_post( $html ),
				'serialized' => function_exists( 'serialize_block' ) ? (string) serialize_block( $block ) : '',
			);
		}

		return $fields;
	}

	/**
	 * Reconstruct a parsed block's read-only preview, including nested blocks.
	 *
	 * `innerHTML` contains the parent markup with null child placeholders for a
	 * container such as Group or Columns. Replaying `innerContent` keeps the
	 * source order visible without executing dynamic blocks in an admin read view.
	 *
	 * @param array<string,mixed> $block Parsed block.
	 * @return string Sanitized preview HTML.
	 */
	private static function source_block_preview( array $block ) {
		$inner_content = isset( $block['innerContent'] ) && is_array( $block['innerContent'] )
			? $block['innerContent']
			: array();
		$inner_blocks  = isset( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] )
			? $block['innerBlocks']
			: array();

		if ( ! empty( $inner_content ) ) {
			$preview     = '';
			$child_index = 0;

			foreach ( $inner_content as $chunk ) {
				if ( null === $chunk ) {
					if ( isset( $inner_blocks[ $child_index ] ) && is_array( $inner_blocks[ $child_index ] ) ) {
						$preview .= self::source_block_preview( $inner_blocks[ $child_index ] );
					}
					++$child_index;
				} elseif ( is_string( $chunk ) ) {
					$preview .= $chunk;
				}
			}

			return wp_kses_post( $preview );
		}

		$html = isset( $block['innerHTML'] ) ? (string) $block['innerHTML'] : '';

		return wp_kses_post( $html );
	}
}
