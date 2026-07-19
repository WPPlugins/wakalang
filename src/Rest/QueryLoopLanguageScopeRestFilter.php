<?php
/**
 * Keeps the block editor's Query Loop preview in agreement with the front end.
 *
 * @package WakaLang
 */

namespace WakaLang\Rest;

use WakaLang\Infrastructure\Options;
use WakaLang\Language\LanguageRepository;
use WakaLang\Language\QueryLoopLanguageScopeResolver;
use WakaLang\Translation\LanguageQueryClauses;
use WakaLang\Translation\OneShotLanguageClauseFilter;
use WakaLang\Translation\TranslationRepository;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * REST half of the Query Loop language-scope override (Issue #291, see
 * docs/ARCHITECTURE.md). WordPress core's `query_loop_block_query_vars` filter
 * (see {@see \WakaLang\Frontend\QueryLoopLanguageScopeFilter}) does not affect the
 * block editor's own Query Loop preview — Gutenberg fetches it via a REST
 * collection GET instead. Gutenberg's `post-template/edit.js` forwards any
 * unrecognized key of the block's `query` attribute straight through as a REST
 * query-string param, so the same `wakalangLanguageScope` value reaches this
 * filter unmodified.
 *
 * Registers `rest_{$post_type}_query` for every REST-exposed post type on
 * `rest_api_init`. That filter fires synchronously immediately before the REST
 * controller runs `new WP_Query( $args )`, so — exactly like the front-end
 * filter — a one-shot `posts_clauses` closure is attached directly
 * ({@see \WakaLang\Translation\OneShotLanguageClauseFilter}, shared with
 * {@see \WakaLang\Frontend\QueryLoopLanguageScopeFilter}), reusing the same
 * resolver, clause builder and untagged-content policy
 * ({@see Options::query_filter_untagged_policy()}) so editor preview and
 * front-end render agree.
 *
 * Because this loops every REST-exposed post type (not only when called from the
 * editor), any REST client can pass `wakalangLanguageScope` to a public
 * collection endpoint. This is deliberate, not an editor-only side channel: it
 * never exposes a non-public `status`, so it adds no information disclosure.
 *
 * "current" has no URL prefix to resolve from in a REST request. An optional
 * `wakalangEditorPostId` param (added by the editor script's `wp.apiFetch`
 * middleware, never persisted into the block's saved attributes) resolves it to
 * that post's own assigned language, gated by `edit_post` capability; absent,
 * unauthorized or unassigned falls back to the site default language.
 */
class QueryLoopLanguageScopeRestFilter {

	use OneShotLanguageClauseFilter;

	/**
	 * REST request param carrying the raw scope value.
	 */
	const SCOPE_PARAM = 'wakalangLanguageScope';

	/**
	 * REST request param carrying the post id being edited (for "current").
	 */
	const EDITOR_POST_ID_PARAM = 'wakalangEditorPostId';

	/**
	 * Shared language-scoping SQL builder.
	 *
	 * @var LanguageQueryClauses
	 */
	private $clauses;

	/**
	 * Pure attribute → target resolver.
	 *
	 * @var QueryLoopLanguageScopeResolver
	 */
	private $resolver;

	/**
	 * Translation links repository (resolves the editor post's own language).
	 *
	 * @var TranslationRepository
	 */
	private $translations;

	/**
	 * Language registry (site default fallback).
	 *
	 * @var LanguageRepository
	 */
	private $languages;

	/**
	 * Plugin options (the untagged-content policy).
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Constructor.
	 *
	 * @param LanguageQueryClauses           $clauses      Language-scoping SQL builder.
	 * @param QueryLoopLanguageScopeResolver $resolver     Attribute → target resolver.
	 * @param TranslationRepository          $translations Translation links repository.
	 * @param LanguageRepository             $languages    Language registry.
	 * @param Options                        $options      Plugin options.
	 */
	public function __construct(
		LanguageQueryClauses $clauses,
		QueryLoopLanguageScopeResolver $resolver,
		TranslationRepository $translations,
		LanguageRepository $languages,
		Options $options
	) {
		$this->clauses      = $clauses;
		$this->resolver     = $resolver;
		$this->translations = $translations;
		$this->languages    = $languages;
		$this->options      = $options;
	}

	/**
	 * Register on `rest_api_init`.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'register_query_filters' ) );
	}

	/**
	 * Hook `rest_{$post_type}_query` for every REST-exposed post type.
	 *
	 * @return void
	 */
	public function register_query_filters() {
		foreach ( $this->registered_post_types() as $post_type ) {
			add_filter( "rest_{$post_type}_query", array( $this, 'filter' ), 10, 2 );
		}
	}

	/**
	 * The post types this filter applies to: every REST-exposed post type.
	 *
	 * Unlike {@see \WakaLang\Rest\PostTranslationsField}, this is not limited to
	 * WakaLang-translatable post types — a Query Loop can list any registered,
	 * REST-exposed post type via its own `postType` attribute.
	 *
	 * @return string[]
	 */
	public function registered_post_types() {
		$eligible = array();

		foreach ( get_post_types( array(), 'names' ) as $post_type ) {
			$object = get_post_type_object( $post_type );
			if ( is_object( $object ) && ! empty( $object->show_in_rest ) ) {
				$eligible[] = $post_type;
			}
		}

		return $eligible;
	}

	/**
	 * Apply the request's language-scope override, if any.
	 *
	 * @param array<string,mixed> $args    The WP_Query args being assembled.
	 * @param WP_REST_Request     $request The REST request.
	 * @return array<string,mixed> The args, unchanged (the override is applied
	 *                              via a one-shot `posts_clauses` filter).
	 */
	public function filter( $args, WP_REST_Request $request ) {
		$raw = $request->get_param( self::SCOPE_PARAM );

		if ( null === $raw || '' === $raw ) {
			return $args;
		}

		$resolved = $this->resolver->resolve( $raw, $this->current_language( $request ) );

		if ( QueryLoopLanguageScopeResolver::ALL === $resolved ) {
			return $args;
		}

		$this->attach_language_clause_filter( $this->clauses, $resolved, $this->options->query_filter_untagged_policy() );

		return $args;
	}

	/**
	 * The "current" language for this request: the editor post's own language
	 * when a permitted `wakalangEditorPostId` is present, else the site default.
	 *
	 * @param WP_REST_Request $request The REST request.
	 * @return string
	 */
	private function current_language( WP_REST_Request $request ) {
		$post_id = (int) $request->get_param( self::EDITOR_POST_ID_PARAM );

		if ( $post_id > 0 && current_user_can( 'edit_post', $post_id ) ) {
			$link = $this->translations->find_for_object( 'post', $post_id );
			if ( null !== $link ) {
				return $link->language_code();
			}
		}

		return $this->languages->default_code();
	}
}
