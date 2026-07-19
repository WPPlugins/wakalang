<?php
/**
 * Public Translation Graph REST field (WakaLang language + translation links).
 *
 * @package WakaLang
 */

namespace WakaLang\Rest;

use WakaLang\Infrastructure\TranslatablePostTypes;
use WakaLang\Language\LanguageRepository;
use WakaLang\Translation\TranslationGraphBuilder;
use WakaLang\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Projects WakaLang's language and translation relationships onto the public,
 * read-only WordPress post REST responses (Issue #287).
 *
 * A single `wakalang` object field is added to every post type that is both
 * translatable (per {@see TranslatablePostTypes}) and exposed in REST
 * (`show_in_rest`). The field carries the post's own language code, its
 * translation group id, and the list of sibling translations — each with its
 * language, id and public URL — so a headless / external front end can build a
 * language switcher from first-party data.
 *
 * Safety invariants (see the acceptance criteria of Issue #287):
 * - Only members that are **publicly viewable** (`is_post_publicly_viewable()`)
 *   appear, so drafts, private, trashed and otherwise non-public ids/URLs never
 *   leak — regardless of who makes the request. This keeps the field cacheable.
 * - URLs come solely from the `wakalang_translate_post_url` filter — the same
 *   guard-protected {@see \WakaLang\Translation\TranslationResolver} + URL-prefix
 *   SSOT the switcher and hreflang use. Routing through that filter (rather than
 *   the resolver directly) holds the re-entrancy guard, so each member yields its
 *   own canonical language URL even when WakaLang's front-end permalink filters
 *   are registered — which happens on a REST request served without an
 *   `Accept: application/json` header, since those filters only self-disable for
 *   JSON requests. A member whose URL cannot be resolved is dropped rather than
 *   faked, so a missing translation is never disguised as a fallback URL.
 * - The field is read-only (no `update_callback`): the public surface never
 *   mutates translation relationships.
 */
class PostTranslationsField {

	/**
	 * REST field name (stable contract).
	 */
	const FIELD = 'wakalang';

	/**
	 * Shared, batchable payload builder (also backs the WPGraphQL companion
	 * adapter's DataLoader — see docs/WPGRAPHQL_ADAPTER.md).
	 *
	 * @var TranslationGraphBuilder
	 */
	private $graph;

	/**
	 * Translatable post-type resolver.
	 *
	 * @var TranslatablePostTypes
	 */
	private $post_types;

	/**
	 * Constructor.
	 *
	 * @param TranslationRepository $translations Translation links repository.
	 * @param LanguageRepository    $languages    Language registry.
	 * @param TranslatablePostTypes $post_types   Translatable post-type resolver.
	 */
	public function __construct(
		TranslationRepository $translations,
		LanguageRepository $languages,
		TranslatablePostTypes $post_types
	) {
		$this->graph      = new TranslationGraphBuilder( $translations, $languages );
		$this->post_types = $post_types;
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
	 * Register the read-only `wakalang` field on every eligible post type.
	 *
	 * @return void
	 */
	public function register_fields() {
		foreach ( $this->registered_post_types() as $post_type ) {
			register_rest_field(
				$post_type,
				self::FIELD,
				array(
					'get_callback' => array( $this, 'get_field' ),
					'schema'       => self::schema(),
				)
			);
		}
	}

	/**
	 * The post types the field is registered on: translatable AND REST-exposed.
	 *
	 * A custom post type only qualifies when the administrator both opted it into
	 * translation and it is exposed in REST (`show_in_rest`), so the public field
	 * respects both contracts.
	 *
	 * @return string[]
	 */
	public function registered_post_types() {
		$eligible = array();

		foreach ( $this->post_types->all() as $post_type ) {
			$object = get_post_type_object( $post_type );
			if ( is_object( $object ) && ! empty( $object->show_in_rest ) ) {
				$eligible[] = $post_type;
			}
		}

		return $eligible;
	}

	/**
	 * REST `get_callback` for the field.
	 *
	 * @param mixed $response The prepared post response (array from core).
	 * @return array<string,mixed>
	 */
	public function get_field( $response ) {
		// build() coerces to int; pass the raw id through without a second cast.
		return $this->build( is_array( $response ) && isset( $response['id'] ) ? $response['id'] : 0 );
	}

	/**
	 * Build the translation-graph payload for a post.
	 *
	 * @param int $post_id Post id.
	 * @return array<string,mixed>
	 */
	public function build( $post_id ) {
		return $this->graph->build( (int) $post_id );
	}

	/**
	 * The stable JSON schema published in the REST index for this field.
	 *
	 * @return array<string,mixed>
	 */
	public static function schema() {
		return array(
			'description' => __( 'WakaLang language and translation relationships for this content.', 'wakalang' ),
			'type'        => 'object',
			'context'     => array( 'view', 'edit', 'embed' ),
			'readonly'    => true,
			'properties'  => array(
				'language'     => array(
					'description' => __( "The post's own language code.", 'wakalang' ),
					'type'        => 'string',
				),
				'group_id'     => array(
					'description' => __( 'Translation group id (empty when the post is not linked).', 'wakalang' ),
					'type'        => 'string',
				),
				'translations' => array(
					'description' => __( 'Publicly viewable sibling translations, including this post.', 'wakalang' ),
					'type'        => 'array',
					'items'       => array(
						'type'       => 'object',
						'properties' => array(
							'language' => array( 'type' => 'string' ),
							'id'       => array( 'type' => 'integer' ),
							'url'      => array(
								'type'   => 'string',
								'format' => 'uri',
							),
						),
					),
				),
			),
		);
	}
}
