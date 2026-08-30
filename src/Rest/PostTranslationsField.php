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
 *
 * N+1 avoidance (Issue #640): a collection response (e.g.
 * `/wp-json/wp/v2/posts?per_page=100`) resolves every returned post's `id` via
 * this field's `get_callback`, one post at a time. {@see prime_from_query()}
 * hooks `the_posts` — which fires once with the controller's full `WP_Query`
 * result, before that per-item loop starts — to call
 * {@see TranslationGraphBuilder::build_many()} for the whole page in one go and
 * cache the result; `get_field()` then serves each item straight from that
 * cache. A single-item request (`WP_REST_Posts_Controller::get_item()`) never
 * runs a `WP_Query`, so nothing is primed and `get_field()` falls back to the
 * unbatched {@see build()} unchanged.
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
	 * Translation links repository, kept for the cheap {@see \WakaLang\Translation\TranslationRepository::has_links()}
	 * existence probe {@see prime_from_query()} short-circuits on (mirrors
	 * {@see \WakaLang\Translation\TranslationUrlFilter::resolver_has_translations()}).
	 *
	 * @var TranslationRepository
	 */
	private $translations;

	/**
	 * Batch-primed payloads keyed by post id, populated by
	 * {@see prime_from_query()} ahead of a REST collection response's per-item
	 * `get_callback` calls (Issue #640). A later batch's entries overwrite any
	 * earlier ones for the same id, so a repeated priming call within one
	 * instance's lifetime never serves a stale payload it has since recomputed
	 * — but an id that is *never* re-primed keeps its first snapshot for as
	 * long as this instance lives. That is one request in production; a
	 * long-lived instance (e.g. WP_UnitTestCase's single `boot()` per PHPUnit
	 * process, as `UrlResolver::$memo` also documents) keeps it across every
	 * request/test that shares the instance, so Track B must not rely on two
	 * different results for the same id without an intervening re-prime.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private $primed = array();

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
		$this->graph        = new TranslationGraphBuilder( $translations, $languages );
		$this->post_types   = $post_types;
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
	 * Register the read-only `wakalang` field on every eligible post type.
	 *
	 * @return void
	 */
	public function register_fields() {
		$types = $this->registered_post_types();

		foreach ( $types as $post_type ) {
			register_rest_field(
				$post_type,
				self::FIELD,
				array(
					'get_callback' => array( $this, 'get_field' ),
					'schema'       => self::schema(),
				)
			);
		}

		// No point attaching the priming hook when nothing is registered to
		// read $this->primed: is_eligible_query() would always fail closed.
		if ( ! empty( $types ) ) {
			add_filter( 'the_posts', array( $this, 'prime_from_query' ), 10, 2 );
		}
	}

	/**
	 * Batch-prime the translation graph for a REST collection query, before
	 * `get_field()` is called once per item (Issue #640).
	 *
	 * Scoped to an actual REST request (`the_posts` also fires for the
	 * front-end main query and any other `WP_Query`, e.g. via
	 * {@see \WakaLang\Translation\TranslationUrlFilter}), to a query whose
	 * `post_type` is one this field is registered on (so an unrelated query,
	 * e.g. a taxonomy count query or another post type's listing, is never
	 * primed for no benefit), and to a site that has at least one translation
	 * link at all — the same cheap, cached existence probe
	 * {@see \WakaLang\Translation\TranslationUrlFilter::resolver_has_translations()}
	 * uses, so an install with nothing linked yet never pays a batch query per
	 * collection page.
	 *
	 * @param mixed $posts Query result posts.
	 * @param mixed $query Query that produced the posts.
	 * @return mixed $posts, unchanged.
	 */
	public function prime_from_query( $posts, $query ) {
		if ( ! is_array( $posts ) || empty( $posts ) || ! $this->is_rest_request() || ! $this->is_eligible_query( $query ) || ! $this->translations->has_links() ) {
			return $posts;
		}

		$ids = array();
		foreach ( $posts as $post ) {
			if ( is_object( $post ) && isset( $post->ID ) && (int) $post->ID > 0 ) {
				$ids[] = (int) $post->ID;
			}
		}

		if ( ! empty( $ids ) ) {
			// A fresher batch's entries win over any stale ones already primed
			// for the same id within this instance's lifetime (see $primed).
			$this->primed = $this->graph->build_many( $ids ) + $this->primed;
		}

		return $posts;
	}

	/**
	 * Whether the current request is being served by the REST API.
	 *
	 * @return bool
	 */
	private function is_rest_request() {
		return defined( 'REST_REQUEST' ) && REST_REQUEST;
	}

	/**
	 * Whether $query's `post_type` is one this field is registered on. A
	 * missing `get()` method is treated as false so a non-WP_Query double
	 * cannot accidentally prime the wrong posts.
	 *
	 * @param mixed $query Query object.
	 * @return bool
	 */
	private function is_eligible_query( $query ) {
		if ( ! is_object( $query ) || ! method_exists( $query, 'get' ) ) {
			return false;
		}

		$post_type = $query->get( 'post_type' );
		$types     = is_array( $post_type ) ? $post_type : array( $post_type );

		return (bool) array_intersect( $types, $this->registered_post_types() );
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
	 * Serves a collection item straight from the batch primed by
	 * {@see prime_from_query()} when available; otherwise falls back to the
	 * unbatched {@see build()} (a single-item request, or a collection request
	 * priming missed for some reason).
	 *
	 * @param mixed $response The prepared post response (array from core).
	 * @return array<string,mixed>
	 */
	public function get_field( $response ) {
		$post_id = is_array( $response ) && isset( $response['id'] ) ? (int) $response['id'] : 0;

		return isset( $this->primed[ $post_id ] ) ? $this->primed[ $post_id ] : $this->build( $post_id );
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
