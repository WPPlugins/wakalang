<?php
/**
 * Pure logic for creating a translation draft and linking it into a group.
 *
 * @package WakaLang
 */

namespace WakaLang\Application;

use WakaLang\Language\LanguageRepository;
use WakaLang\Schema\ContentSchema;
use WakaLang\Schema\ContentSchemaProvider;
use WakaLang\Translation\PostTermSync;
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
	 * Term translation mapper.
	 *
	 * @var PostTermSync
	 */
	private $terms;

	/**
	 * Content-schema provider driving which post meta is carried to the draft.
	 *
	 * @var ContentSchemaProvider
	 */
	private $schema_provider;

	/**
	 * Constructor.
	 *
	 * @param TranslationRepository      $translations Translation links repository.
	 * @param LanguageRepository         $languages    Language registry.
	 * @param PostTermSync|null          $terms        Term translation mapper.
	 * @param ContentSchemaProvider|null $schema       Content-schema provider; defaults to the built-in scaffold policy (featured image + page template only), reproducing the pre-schema behaviour.
	 */
	public function __construct( TranslationRepository $translations, LanguageRepository $languages, ?PostTermSync $terms = null, ?ContentSchemaProvider $schema = null ) {
		$this->translations    = $translations;
		$this->languages       = $languages;
		$this->terms           = null !== $terms ? $terms : new PostTermSync( $translations, $languages );
		$this->schema_provider = null !== $schema ? $schema : ContentSchema::built_in();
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
				'post_title'   => $source_post->post_title,
				'post_content' => $this->source_post_field( $source_post, 'post_content', '' ),
				'post_excerpt' => $this->source_post_field( $source_post, 'post_excerpt', '' ),
				'post_type'    => $post_type,
				'post_status'  => 'draft',
				'post_parent'  => $this->translated_parent_id( $source_post, $target_language ),
				'menu_order'   => (int) $this->source_post_field( $source_post, 'menu_order', 0 ),
			)
		);

		// wp_insert_post() returns the new id (>0) or 0; no WP_Error without $wp_error.
		if ( ! ( $new_id > 0 ) ) {
			return new WP_Error(
				'wakalang_draft_failed',
				__( 'Could not create the translation draft.', 'wakalang' )
			);
		}

		$this->copy_post_meta( $source_post_id, (int) $new_id );
		// Set translated terms before linking the new draft. This keeps
		// PostTermSync's set_object_terms hook from restoring category terms a
		// second time while still preventing source-language terms on the draft.
		$terms_result = $this->copy_terms( $source_post_id, (int) $new_id, $post_type, $target_language );
		if ( is_wp_error( $terms_result ) ) {
			return $terms_result;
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

	/**
	 * Read a source post field with a fallback for test doubles.
	 *
	 * @param object $source_post Source post object.
	 * @param string $field       Field name.
	 * @param mixed  $fallback    Fallback value.
	 * @return mixed
	 */
	private function source_post_field( $source_post, $field, $fallback ) {
		return property_exists( $source_post, (string) $field ) ? $source_post->{$field} : $fallback;
	}

	/**
	 * Resolve the source post's parent to the target language, if available.
	 *
	 * @param object $source_post     Source post object.
	 * @param string $target_language Target language code.
	 * @return int
	 */
	private function translated_parent_id( $source_post, $target_language ) {
		$parent_id = isset( $source_post->post_parent ) ? (int) $source_post->post_parent : 0;
		if ( $parent_id <= 0 ) {
			return 0;
		}

		$parent = $this->translations->find_for_object( 'post', $parent_id );
		if ( null === $parent ) {
			return 0;
		}

		$translated = $this->translations->find_in_group_by_language( $parent->group_id(), 'post', (string) $target_language );
		if ( null === $translated ) {
			return 0;
		}

		return (int) $translated->object_id();
	}

	/**
	 * Copy the post meta the content schema marks copyable into the draft.
	 *
	 * The schema defaults to the built-in scaffold policy (featured image + page
	 * template), so with no extension declarations this reproduces the historical
	 * behaviour. Extensions can add their own copyable keys via the
	 * `wakalang_content_schema` filter; secret/auth keys are guarded out upstream.
	 * Only non-empty source values are written so the draft never gains empty meta.
	 *
	 * @param int $source_post_id Source post id.
	 * @param int $new_id         New draft post id.
	 * @return void
	 */
	private function copy_post_meta( $source_post_id, $new_id ) {
		$schema = $this->schema_provider->content_schema();

		foreach ( $schema->copyable_meta_keys() as $key ) {
			$value = get_post_meta( (int) $source_post_id, (string) $key, true );
			if ( '' === $value || null === $value || array() === $value ) {
				continue;
			}

			update_post_meta( (int) $new_id, (string) $key, $value );
		}
	}

	/**
	 * Copy taxonomy assignments by mapping source terms to the target language.
	 *
	 * @param int    $source_post_id  Source post id.
	 * @param int    $new_id          New draft post id.
	 * @param string $post_type       Post type.
	 * @param string $target_language Target language code.
	 * @return true|\WP_Error True when all term assignments were copied.
	 */
	private function copy_terms( $source_post_id, $new_id, $post_type, $target_language ) {
		$taxonomies = $this->taxonomies_for_post_type( (string) $post_type );

		foreach ( $taxonomies as $taxonomy ) {
			$source_terms = $this->terms->assigned_term_ids( (int) $source_post_id, (string) $taxonomy );
			if ( null === $source_terms || empty( $source_terms ) ) {
				continue;
			}

			$translated = $this->terms->translated_term_ids( $source_terms, (string) $taxonomy, (string) $target_language );
			$result     = wp_set_object_terms( (int) $new_id, $translated, (string) $taxonomy, false );
			if ( is_wp_error( $result ) ) {
				return new \WP_Error(
					'wakalang_draft_terms_failed',
					__( 'The translation draft was created, but its taxonomy terms could not be copied.', 'wakalang' )
				);
			}
		}

		return true;
	}

	/**
	 * Taxonomies assigned to a post type.
	 *
	 * @param string $post_type Post type.
	 * @return string[]
	 */
	private function taxonomies_for_post_type( $post_type ) {
		if ( function_exists( 'get_object_taxonomies' ) ) {
			return array_values( array_map( 'strval', (array) get_object_taxonomies( (string) $post_type, 'names' ) ) );
		}

		if ( function_exists( 'get_taxonomies' ) ) {
			return array_values( array_map( 'strval', (array) get_taxonomies( array( 'public' => true ), 'names' ) ) );
		}

		return array();
	}
}
