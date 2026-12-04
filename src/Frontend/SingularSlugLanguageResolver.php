<?php
/**
 * Resolves a shared post_name to the post of the URL's language.
 *
 * @package WakaLang
 */

namespace WakaLang\Frontend;

use WakaLang\Infrastructure\TranslatablePostTypes;
use WakaLang\Language\LanguageRepository;
use WakaLang\Routing\UrlPrefixParser;
use WakaLang\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress resolves a single post or page by its slug alone. A WPML migration
 * leaves a ja post and its en translation with the same `post_name`, so
 * `/en/privacy-policy/` could land on the Japanese post and the language guard
 * ({@see SingularLanguageGuard}) then answered 404 (Issue #884).
 *
 * On the `request` filter — after the rewrite match, before the main query runs —
 * this looks for posts that share the requested slug and, when one of them
 * belongs to the URL's language, points the query at that post by id. A bare URL
 * is judged against the default language, so `/privacy-policy/` keeps resolving to
 * the Japanese post whichever of the pair WordPress would have picked.
 *
 * Nothing changes unless more than one translatable post shares the slug and one
 * of them is in the URL's language, so unique slugs, unassigned posts and
 * hierarchical paths that match a single post are left to core.
 */
class SingularSlugLanguageResolver {

	use FrontRequestGuard;

	/**
	 * Translation links repository.
	 *
	 * @var TranslationRepository
	 */
	private $translations;

	/**
	 * URL prefix parser.
	 *
	 * @var UrlPrefixParser
	 */
	private $parser;

	/**
	 * Language registry (default code fallback).
	 *
	 * @var LanguageRepository
	 */
	private $repository;

	/**
	 * Translatable post types.
	 *
	 * @var TranslatablePostTypes
	 */
	private $types;

	/**
	 * Constructor.
	 *
	 * @param TranslationRepository $translations Translation links repository.
	 * @param UrlPrefixParser       $parser       URL prefix parser.
	 * @param LanguageRepository    $repository   Language registry.
	 * @param TranslatablePostTypes $types        Translatable post types.
	 */
	public function __construct( TranslationRepository $translations, UrlPrefixParser $parser, LanguageRepository $repository, TranslatablePostTypes $types ) {
		$this->translations = $translations;
		$this->parser       = $parser;
		$this->repository   = $repository;
		$this->types        = $types;
	}

	/**
	 * Register the request filter (front-end requests only).
	 *
	 * @return void
	 */
	public function register() {
		if ( ! $this->is_front_request() ) {
			return;
		}

		add_filter( 'request', array( $this, 'resolve' ) );
	}

	/**
	 * Point a slug request at the post of the URL's language.
	 *
	 * @param mixed $query_vars The query vars WordPress is about to run.
	 * @return mixed
	 */
	public function resolve( $query_vars ) {
		if ( ! is_array( $query_vars ) ) {
			return $query_vars;
		}

		$is_page = ! empty( $query_vars['pagename'] );
		$slug    = $is_page ? (string) $query_vars['pagename'] : ( isset( $query_vars['name'] ) ? (string) $query_vars['name'] : '' );

		if ( '' === $slug || ! empty( $query_vars['preview'] ) || isset( $query_vars['p'] ) || isset( $query_vars['page_id'] ) ) {
			return $query_vars;
		}

		$post_id = $this->post_in_language( $slug, $is_page, $this->current_language() );
		if ( null === $post_id ) {
			return $query_vars;
		}

		if ( $is_page ) {
			unset( $query_vars['pagename'] );
			$query_vars['page_id'] = $post_id;
		} else {
			unset( $query_vars['name'] );
			$query_vars['p'] = $post_id;
		}

		return $query_vars;
	}

	/**
	 * The URL's language: the prefix, or the default language for a bare URL.
	 *
	 * @return string
	 */
	private function current_language() {
		$code = $this->parser->parse_from_request();

		return ( null !== $code ) ? $code : $this->repository->default_code();
	}

	/**
	 * The id of the post that shares $slug and belongs to $language, or null
	 * when the slug is not shared or no sharer is in that language.
	 *
	 * @param string $slug     Requested slug (a path for pages).
	 * @param bool   $is_page  Whether the request is a `pagename` request.
	 * @param string $language Language code.
	 * @return int|null
	 */
	private function post_in_language( $slug, $is_page, $language ) {
		global $wpdb;

		$path = trim( $slug, '/' );
		$name = sanitize_title( basename( $path ) );
		if ( '' === $name ) {
			return null;
		}

		$types = array( 'page' );
		if ( ! $is_page ) {
			$types = array_values( array_diff( $this->types->all(), array( 'page', 'attachment' ) ) );
		}
		if ( empty( $types ) ) {
			return null;
		}

		$placeholders = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders are generated from a fixed count.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND post_status = 'publish' AND post_type IN ($placeholders) ORDER BY ID ASC", array_merge( array( $name ), $types ) ) );

		if ( ! is_array( $ids ) || count( $ids ) < 2 ) {
			return null;
		}

		$candidates = array();
		foreach ( array_map( 'intval', $ids ) as $id ) {
			if ( $is_page && get_page_uri( $id ) !== $path ) {
				continue;
			}

			$link = $this->translations->find_for_object( 'post', $id );
			if ( null !== $link && $link->language_code() === $language ) {
				$candidates[] = $id;
			}
		}

		return 1 === count( $candidates ) ? $candidates[0] : null;
	}
}
