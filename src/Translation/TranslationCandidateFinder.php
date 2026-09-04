<?php
/**
 * Searches existing posts to offer as translation-group link candidates.
 *
 * @package WakaLang
 */

namespace WakaLang\Translation;

use WakaLang\Infrastructure\TranslatablePostTypes;
use WakaLang\Language\LanguageRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Backs the post-editor "link an existing post" search (issue #282): finds
 * posts that already carry a WakaLang translation link and shapes them into a
 * title/language/status/URL payload the admin UI can render, so an editor can
 * pick a translation target instead of typing its post ID.
 *
 * A post with no translation link yet is not offered as a candidate — joining
 * one would not actually establish a shared group (see
 * {@see TranslationGroupResolver::resolve_target_group()}), so surfacing it
 * here would be misleading. The raw post-ID field remains available for that
 * and any other advanced case.
 */
class TranslationCandidateFinder {

	/**
	 * Statuses selectable as a search filter, in display order.
	 *
	 * @var string[]
	 */
	const ALLOWED_STATUSES = array( 'publish', 'draft', 'pending', 'private', 'future' );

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
	 * Translatable post type resolver.
	 *
	 * @var TranslatablePostTypes
	 */
	private $post_types;

	/**
	 * Constructor.
	 *
	 * @param TranslationRepository $translations Translation links repository.
	 * @param LanguageRepository    $languages    Language registry.
	 * @param TranslatablePostTypes $post_types   Translatable post type resolver.
	 */
	public function __construct( TranslationRepository $translations, LanguageRepository $languages, TranslatablePostTypes $post_types ) {
		$this->translations = $translations;
		$this->languages    = $languages;
		$this->post_types   = $post_types;
	}

	/**
	 * Whether a post type is a valid candidate-search filter value.
	 *
	 * @param string $post_type Post type slug.
	 * @return bool
	 */
	public function is_allowed_post_type( $post_type ) {
		return '' !== (string) $post_type && in_array( (string) $post_type, $this->post_types->all(), true );
	}

	/**
	 * Whether a status is a valid candidate-search filter value.
	 *
	 * @param string $status Post status.
	 * @return bool
	 */
	public static function is_allowed_status( $status ) {
		return in_array( (string) $status, self::ALLOWED_STATUSES, true );
	}

	/**
	 * Shape one post into a candidate payload, or null if it should not be
	 * offered: it is the post being edited, it carries no translation link, or
	 * its linked language no longer exists / is disabled.
	 *
	 * @param object $post              Post-like object with ID, post_title,
	 *                                  post_status, post_type.
	 * @param int    $current_post_id   The post being edited.
	 * @param string $current_language  Language currently selected for the
	 *                                  edited post; '' skips the conflict check.
	 * @return array<string,mixed>|null
	 */
	public function describe_candidate( $post, $current_post_id, $current_language = '' ) {
		if ( (int) $post->ID === (int) $current_post_id ) {
			return null;
		}

		return $this->shape_candidate( $post, $this->translations->find_for_object( 'post', (int) $post->ID ), $current_post_id, $current_language );
	}

	/**
	 * Shape one post + its already-resolved translation link into a candidate
	 * payload, or null if it should not be offered (no link, or its language no
	 * longer exists / is disabled). Split from describe_candidate() so search()
	 * can supply a link resolved via a single batched lookup instead of one
	 * query per post.
	 *
	 * @param object               $post             Post-like object with ID, post_title,
	 *                                               post_status, post_type.
	 * @param TranslationLink|null $link             The post's translation link, if any.
	 * @param int                  $current_post_id  The post being edited.
	 * @param string               $current_language Language currently selected for the
	 *                                               edited post; '' skips the conflict check.
	 * @return array<string,mixed>|null
	 */
	private function shape_candidate( $post, $link, $current_post_id, $current_language ) {
		if ( null === $link ) {
			return null;
		}

		$language = $this->languages->get( $link->language_code() );
		if ( null === $language || ! $language->is_enabled() ) {
			return null;
		}

		return array(
			'id'             => (int) $post->ID,
			'group_id'       => $link->group_id(),
			'title'          => (string) $post->post_title,
			'status'         => (string) $post->post_status,
			'post_type'      => (string) $post->post_type,
			'url'            => (string) get_permalink( (int) $post->ID ),
			'language'       => $language->code(),
			'language_label' => $language->display_name(),
			'conflict'       => $this->conflicts_with_current_language( $link, $current_post_id, $current_language ),
		);
	}

	/**
	 * Whether joining this candidate's group would collide with a different
	 * post already occupying the editor's currently selected language slot.
	 *
	 * @param TranslationLink $link              Candidate's translation link.
	 * @param int             $current_post_id   The post being edited.
	 * @param string          $current_language  Language currently selected for the edited post.
	 * @return bool
	 */
	private function conflicts_with_current_language( TranslationLink $link, $current_post_id, $current_language ) {
		if ( '' === $current_language ) {
			return false;
		}

		$occupant = $this->translations->find_in_group_by_language( $link->group_id(), 'post', $current_language );

		return null !== $occupant && $occupant->object_id() !== (int) $current_post_id;
	}

	/**
	 * Search for candidate posts by title/ID with optional filters.
	 *
	 * Recognized $args keys: `search` (free-text title search, or a bare post
	 * ID), `language` (restrict to candidates linked in this language),
	 * `post_type` (restrict to this translatable post type), `status`
	 * (restrict to this post status), `exclude` (the post being edited, never
	 * returned), `current_language` (language currently selected for the
	 * edited post, used for conflict detection) and `limit` (maximum results,
	 * default 20, capped at 50).
	 *
	 * @param array<string,mixed> $args Search filters.
	 * @return array<int,array<string,mixed>>
	 */
	public function search( array $args ) {
		$search           = isset( $args['search'] ) ? trim( (string) $args['search'] ) : '';
		$language         = isset( $args['language'] ) ? (string) $args['language'] : '';
		$exclude          = isset( $args['exclude'] ) ? (int) $args['exclude'] : 0;
		$current_language = isset( $args['current_language'] ) ? (string) $args['current_language'] : '';
		$limit            = isset( $args['limit'] ) ? max( 1, min( 50, (int) $args['limit'] ) ) : 20;

		$all_post_types = $this->post_types->all();
		$requested_type = isset( $args['post_type'] ) ? (string) $args['post_type'] : '';
		$post_types     = in_array( $requested_type, $all_post_types, true ) ? array( $requested_type ) : $all_post_types;

		$statuses = self::is_allowed_status( isset( $args['status'] ) ? (string) $args['status'] : '' )
			? array( (string) $args['status'] )
			: self::ALLOWED_STATUSES;

		$posts = $this->query_posts( $search, $post_types, $statuses, $exclude, $limit );

		// One batched lookup instead of one query per post, and cheap enough to
		// filter by language before the group-conflict check/permalink work in
		// shape_candidate() runs for posts that will be discarded anyway.
		$links = $this->translations->find_for_objects(
			'post',
			array_map(
				static function ( $post ) {
					return (int) $post->ID;
				},
				$posts
			)
		);

		$candidates = array();
		foreach ( $posts as $post ) {
			$link = isset( $links[ (int) $post->ID ] ) ? $links[ (int) $post->ID ] : null;
			if ( null !== $link && '' !== $language && $link->language_code() !== $language ) {
				continue;
			}

			$candidate = $this->shape_candidate( $post, $link, $exclude, $current_language );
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
	 * Run the underlying post query. Split out so the candidate-shaping logic
	 * above stays independently unit-testable without a real WP_Query.
	 *
	 * @param string   $search     Free-text/ID search term.
	 * @param string[] $post_types Allowed post types.
	 * @param string[] $statuses   Allowed statuses.
	 * @param int      $exclude    Post id to exclude.
	 * @param int      $limit      Result cap.
	 * @return object[]
	 */
	private function query_posts( $search, array $post_types, array $statuses, $exclude, $limit ) {
		$query_args = array(
			'post_type'        => $post_types,
			'post_status'      => $statuses,
			'posts_per_page'   => max( $limit * 2, 20 ),
			'orderby'          => 'title',
			'order'            => 'ASC',
			'post__not_in'     => $exclude > 0 ? array( $exclude ) : array(),
			'perm'             => 'readable',
			'no_found_rows'    => true,
			'suppress_filters' => false,
		);

		if ( '' !== $search ) {
			$query_args['s'] = $search;
		}

		$posts = get_posts( $query_args );

		if ( '' !== $search && ctype_digit( $search ) ) {
			$posts = $this->with_direct_id_lookup( $posts, (int) $search, $post_types, $statuses, $exclude );
		}

		return $posts;
	}

	/**
	 * Prepend a direct ID lookup to the result set when the search term is a
	 * bare numeric ID and the query above did not already surface it.
	 *
	 * @param object[] $posts      Posts found by the text search.
	 * @param int      $id         Candidate post id.
	 * @param string[] $post_types Allowed post types.
	 * @param string[] $statuses   Allowed statuses.
	 * @param int      $exclude    Post id to exclude.
	 * @return object[]
	 */
	private function with_direct_id_lookup( array $posts, $id, array $post_types, array $statuses, $exclude ) {
		if ( $id === $exclude ) {
			return $posts;
		}

		foreach ( $posts as $post ) {
			if ( (int) $post->ID === $id ) {
				return $posts;
			}
		}

		$direct = get_post( $id );
		if (
			null === $direct
			|| ! in_array( $direct->post_type, $post_types, true )
			|| ! in_array( $direct->post_status, $statuses, true )
		) {
			return $posts;
		}

		array_unshift( $posts, $direct );

		return $posts;
	}
}
