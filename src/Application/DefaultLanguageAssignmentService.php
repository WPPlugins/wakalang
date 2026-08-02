<?php
/**
 * Assigns the default language to existing unassigned content.
 *
 * @package WakaLang
 */

namespace WakaLang\Application;

use WakaLang\Language\LanguageRepository;
use WakaLang\Translation\PostsCacheInvalidator;
use WakaLang\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Shared implementation for the Tools UI, Abilities API and WP-CLI.
 *
 * This is metadata onboarding, not content translation: it links published
 * posts/pages/CPT entries that have no WakaLang row yet to a fresh default-
 * language translation group. Drafts and already-linked content are ignored.
 */
class DefaultLanguageAssignmentService {

	/**
	 * Default maximum number of published items {@see assign()} writes per
	 * call (issue #434). Each written item costs roughly two queries plus a
	 * posts-cache invalidation, so an unbounded run over a large backlog (a
	 * 10k-post site is ~30k queries in one HTTP request) risks the request's
	 * own execution-time limit. Already-assigned items are skipped
	 * automatically on the next call, so a caller with a larger backlog than
	 * this simply calls assign() again (the Tools screen button, `wp wakalang
	 * content assign-default-language`, or the
	 * `wakalang/assign-default-language` ability) rather than needing to carry
	 * any cursor/state between calls.
	 */
	const DEFAULT_LIMIT = 1000;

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
	 * Constructor.
	 *
	 * @param TranslationRepository $translations Translation links repository.
	 * @param LanguageRepository    $languages    Language registry.
	 */
	public function __construct( TranslationRepository $translations, LanguageRepository $languages ) {
		$this->translations = $translations;
		$this->languages    = $languages;
	}

	/**
	 * Count published content that has no language assignment yet.
	 *
	 * Unlike {@see assign()}'s `total` (items processed in one, possibly
	 * limited, call), this `total` is the whole current backlog — preview()
	 * itself does no writes, so there is no chunk to report against.
	 *
	 * @return array{default_language:string,total:int,post_types:array<int,array{post_type:string,count:int}>}
	 */
	public function preview() {
		$rows  = array();
		$total = 0;

		foreach ( $this->candidate_ids_by_type() as $post_type => $ids ) {
			$count = count( $ids );
			if ( 0 === $count ) {
				continue;
			}

			$rows[] = array(
				'post_type' => $post_type,
				'count'     => $count,
			);
			$total += $count;
		}

		return array(
			'default_language' => $this->languages->default_code(),
			'total'            => $total,
			'post_types'       => $rows,
		);
	}

	/**
	 * Assign currently unassigned published content to the default language, up
	 * to $limit items per call (issue #434).
	 *
	 * Each row is handled independently. If another editor assigns a post after
	 * the preview/extraction but before this service writes, the row becomes a
	 * skip rather than failing or rolling back the whole batch. Cache
	 * invalidation for the whole batch is deferred to a single bump
	 * ({@see PostsCacheInvalidator::defer()}) rather than one per written item.
	 *
	 * @param int $limit Maximum items to write in this call; excess candidates
	 *                    are reported under `remaining` rather than processed.
	 *                    Defaults to {@see DEFAULT_LIMIT}.
	 * @return array{default_language:string,assigned:int,skipped:int,failed:int,total:int,remaining:int,post_types:array<int,array{post_type:string,assigned:int,skipped:int,failed:int}>} `total` is items processed in this call (assigned+skipped+failed), not the whole backlog — see {@see preview()} for that.
	 */
	public function assign( $limit = self::DEFAULT_LIMIT ) {
		$limit    = max( 0, (int) $limit );
		$language = $this->languages->default_code();
		$result   = array(
			'default_language' => $language,
			'assigned'         => 0,
			'skipped'          => 0,
			'failed'           => 0,
			'total'            => 0,
			'remaining'        => 0,
			'post_types'       => array(),
		);

		return PostsCacheInvalidator::defer(
			function () use ( $language, $limit, &$result ) {
				foreach ( $this->candidate_ids_by_type() as $post_type => $ids ) {
					$row = array(
						'post_type' => $post_type,
						'assigned'  => 0,
						'skipped'   => 0,
						'failed'    => 0,
					);

					foreach ( $ids as $post_id ) {
						if ( $result['total'] >= $limit ) {
							++$result['remaining'];
							continue;
						}

						++$result['total'];

						if ( null !== $this->translations->find_for_object( 'post', $post_id ) ) {
							++$result['skipped'];
							++$row['skipped'];
							continue;
						}

						$group = $this->translations->link( 'post', $post_id, $language, null, $post_type );
						if ( null !== $group ) {
							++$result['assigned'];
							++$row['assigned'];
							continue;
						}

						// Treat a race that linked the object first as a skip.
						if ( null !== $this->translations->find_for_object( 'post', $post_id ) ) {
							++$result['skipped'];
							++$row['skipped'];
							continue;
						}

						++$result['failed'];
						++$row['failed'];
					}

					if ( $row['assigned'] > 0 || $row['skipped'] > 0 || $row['failed'] > 0 ) {
						$result['post_types'][] = $row;
					}
				}

				return $result;
			}
		);
	}

	/**
	 * Assign one language to an explicit set of post ids — e.g. a list-table
	 * bulk-action selection (#438) — skipping ids that already belong to a
	 * translation group.
	 *
	 * Unlike {@see assign()}, which discovers its own candidates by scanning
	 * every public post type for the site's default language, the caller
	 * supplies both the ids and the target language; capability and
	 * post-type-in-scope checks are the caller's admin-boundary concern (the
	 * same split as {@see \WakaLang\Application\TranslationDraftService}).
	 * Existing links are batch-fetched once so this stays one query
	 * regardless of selection size, rather than one `find_for_object()` call
	 * per id.
	 *
	 * @param int[]  $post_ids      Candidate post ids.
	 * @param string $language_code Target language code.
	 * @return array{assigned:int,skipped:int}
	 */
	public function assign_ids( array $post_ids, $language_code ) {
		$ids = array_values(
			array_unique(
				array_filter(
					array_map( 'intval', $post_ids ),
					static function ( $id ) {
						return $id > 0;
					}
				)
			)
		);

		$result = array(
			'assigned' => 0,
			'skipped'  => 0,
		);

		if ( empty( $ids ) ) {
			return $result;
		}

		$linked = $this->translations->find_for_objects( 'post', $ids );

		return PostsCacheInvalidator::defer(
			function () use ( $ids, $linked, $language_code, &$result ) {
				foreach ( $ids as $post_id ) {
					if ( isset( $linked[ $post_id ] ) ) {
						++$result['skipped'];
						continue;
					}

					$post_type = get_post_type( $post_id );
					if ( $post_type && null !== $this->translations->link( 'post', $post_id, (string) $language_code, null, $post_type ) ) {
						++$result['assigned'];
					}
				}

				return $result;
			}
		);
	}

	/**
	 * Published, unassigned post ids keyed by post type.
	 *
	 * @return array<string,array<int,int>>
	 */
	private function candidate_ids_by_type() {
		$candidates = array();

		foreach ( $this->public_post_types() as $post_type ) {
			$ids = get_posts(
				array(
					'post_type'              => $post_type,
					'post_status'            => 'publish',
					'fields'                 => 'ids',
					'posts_per_page'         => -1,
					'orderby'                => 'ID',
					'order'                  => 'ASC',
					'no_found_rows'          => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				)
			);

			$ids = array_values(
				array_unique(
					array_filter(
						array_map( 'intval', $ids ),
						static function ( $id ) {
							return $id > 0;
						}
					)
				)
			);

			if ( empty( $ids ) ) {
				$candidates[ $post_type ] = array();
				continue;
			}

			$linked     = $this->translations->find_for_objects( 'post', $ids );
			$unassigned = array();

			foreach ( $ids as $id ) {
				if ( ! isset( $linked[ $id ] ) ) {
					$unassigned[] = $id;
				}
			}

			$candidates[ $post_type ] = $unassigned;
		}

		return $candidates;
	}

	/**
	 * Public post types eligible for language assignment.
	 *
	 * @return array<int,string>
	 */
	private function public_post_types() {
		$types = get_post_types( array( 'public' => true ), 'names' );
		unset( $types['attachment'] );

		if ( empty( $types ) ) {
			$types = array( 'post', 'page' );
		}

		return array_values( array_map( 'strval', $types ) );
	}
}
