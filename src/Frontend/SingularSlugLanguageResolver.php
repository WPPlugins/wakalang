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
	 * The id of the post a URL path names in $language, when its slug is shared.
	 *
	 * The `url_to_postid()` counterpart of {@see resolve()} (Issue #1123): the
	 * path is not known to name a page or a post, so a page whose full
	 * `get_page_uri()` path matches wins, then a post of another translatable
	 * type. One query serves both.
	 *
	 * @param string $path     URL path after the language prefix, such as `menu/appetizers`.
	 * @param string $language Language code.
	 * @return int|null
	 */
	public function post_for_path( $path, $language ) {
		$rows = $this->sharers( $path, array_merge( array( 'page' ), $this->post_types() ) );
		$id   = $this->pick( $rows, $path, true, $language );

		return null !== $id ? $id : $this->pick( $rows, $path, false, $language );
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
		$types = $is_page ? array( 'page' ) : $this->post_types();

		return $this->pick( $this->sharers( $slug, $types ), $slug, $is_page, $language );
	}

	/**
	 * Translatable post types other than pages and attachments.
	 *
	 * @return string[]
	 */
	private function post_types() {
		return array_values( array_diff( $this->types->all(), array( 'page', 'attachment' ) ) );
	}

	/**
	 * Published posts of $types whose post_name is the last segment of $slug,
	 * as id => post type, in id order.
	 *
	 * @param string   $slug  Requested slug or path.
	 * @param string[] $types Post types.
	 * @return array<int,string>
	 */
	private function sharers( $slug, array $types ) {
		global $wpdb;

		$name = sanitize_title( basename( trim( $slug, '/' ) ) );
		if ( '' === $name || empty( $types ) ) {
			return array();
		}

		$placeholders = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders are generated from a fixed count.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_type FROM {$wpdb->posts} WHERE post_name = %s AND post_status = 'publish' AND post_type IN ($placeholders) ORDER BY ID ASC", array_merge( array( $name ), $types ) ), ARRAY_A );

		$sharers = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$row = (array) $row;
			if ( isset( $row['ID'], $row['post_type'] ) ) {
				$sharers[ (int) $row['ID'] ] = (string) $row['post_type'];
			}
		}

		return $sharers;
	}

	/**
	 * The single sharer of one kind (pages, or every other type) that is in
	 * $language, when the slug is shared within that kind.
	 *
	 * @param array<int,string> $sharers  Id => post type.
	 * @param string            $slug     Requested slug or path.
	 * @param bool              $is_page  Pick among pages (path must match) or among other types.
	 * @param string            $language Language code.
	 * @return int|null
	 */
	private function pick( array $sharers, $slug, $is_page, $language ) {
		$path = trim( $slug, '/' );
		$ids  = array();
		foreach ( $sharers as $id => $type ) {
			if ( ( 'page' === $type ) === $is_page ) {
				$ids[] = $id;
			}
		}

		if ( count( $ids ) < 2 ) {
			return null;
		}

		$candidates = array();
		foreach ( $ids as $id ) {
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
