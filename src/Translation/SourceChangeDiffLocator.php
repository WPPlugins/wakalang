<?php
/**
 * Locates the source content that predates a translation's "needs update" flag.
 *
 * @package WakaLang
 */

namespace WakaLang\Translation;

defined( 'ABSPATH' ) || exit;

/**
 * Builds a title/content diff for a stale translation, showing what changed in
 * the source since the translation was last marked current (issue #439).
 *
 * WakaLang stores only a one-way freshness hash, not a content snapshot
 * (PRODUCT_SPEC §5.3), so this reads WordPress core's own post-revision history
 * on the source (default-language) post: the most recent revision saved strictly
 * before `needs_update_since` is "what the source said when this translation was
 * last approved." A site with revisions disabled, or one where that revision has
 * since been pruned, simply gets no diff ({@see for_link()} returns null) — the
 * "Mark as current" action ({@see TranslationFreshnessTracker}) still works
 * without it.
 *
 * Like {@see \WakaLang\Application\NeedsUpdateResolutionService}, this class does
 * not check capabilities itself — a caller must gate on `current_user_can(
 * 'edit_post', ... )` for both the translation and {@see source_id_for_link()}'s
 * source id before rendering anything built from this class's output (see
 * {@see \WakaLang\Admin\PostTranslationMetaBox::render_source_change_diff()}).
 * {@see source_id_for_link()} exists specifically so that check can run before
 * the more expensive revision fetch + block diff in {@see for_link()}.
 */
class SourceChangeDiffLocator {

	/**
	 * Translation links repository.
	 *
	 * @var TranslationRepository
	 */
	private $translations;

	/**
	 * Default-language code (the source language).
	 *
	 * @var string
	 */
	private $default_language;

	/**
	 * Diff builder.
	 *
	 * @var SourceChangeDiffBuilder
	 */
	private $builder;

	/**
	 * Constructor.
	 *
	 * @param TranslationRepository        $translations     Translation links repository.
	 * @param string                       $default_language Default-language code (the source language).
	 * @param SourceChangeDiffBuilder|null $builder          Diff builder; defaults to a new instance.
	 */
	public function __construct( TranslationRepository $translations, $default_language, ?SourceChangeDiffBuilder $builder = null ) {
		$this->translations     = $translations;
		$this->default_language = (string) $default_language;
		$this->builder          = null !== $builder ? $builder : new SourceChangeDiffBuilder();
	}

	/**
	 * The source (default-language) post id for a stale translation link.
	 *
	 * Resolves only the cached group membership — no revision fetch, no diff —
	 * so a caller can run its permission check on the result before paying for
	 * {@see for_link()}'s more expensive work.
	 *
	 * @param TranslationLink $link Translation link (any non-source language).
	 * @return int|null Null when the link is not stale or has no source sibling.
	 */
	public function source_id_for_link( TranslationLink $link ) {
		$source_link = $this->resolve_source_link( $link );

		return null === $source_link ? null : $source_link->object_id();
	}

	/**
	 * Build the source-change diff for a stale translation link.
	 *
	 * @param TranslationLink $link Translation link (any non-source language).
	 * @return array{source_id:int,title:array<int,array{status:string,before:string,after:string}>,content:array<int,array{status:string,before:string,after:string}>}|null
	 *     Null when the link is not stale, has no source sibling, or no revision predates the flag.
	 */
	public function for_link( TranslationLink $link ) {
		$source_link = $this->resolve_source_link( $link );
		if ( null === $source_link ) {
			return null;
		}

		$source = get_post( $source_link->object_id() );
		if ( ! is_object( $source ) ) {
			return null;
		}

		$baseline = $this->baseline_revision( $source_link->object_id(), $link->needs_update_since() );
		if ( null === $baseline ) {
			return null;
		}

		$source_title     = (string) $source->post_title;
		$source_content   = (string) $source->post_content;
		$baseline_title   = isset( $baseline->post_title ) ? (string) $baseline->post_title : '';
		$baseline_content = isset( $baseline->post_content ) ? (string) $baseline->post_content : '';

		return array(
			'source_id' => $source_link->object_id(),
			'title'     => $this->builder->diff( $baseline_title, $source_title ),
			'content'   => $this->builder->diff( $baseline_content, $source_content ),
		);
	}

	/**
	 * The source (default-language) sibling link for a stale translation, or
	 * null when the link is not stale or has no source in its group. Shared by
	 * {@see source_id_for_link()} and {@see for_link()} so both agree on what
	 * "has a comparison available" means.
	 *
	 * @param TranslationLink $link Translation link (any non-source language).
	 * @return TranslationLink|null
	 */
	private function resolve_source_link( TranslationLink $link ) {
		if ( ! $link->needs_update() || null === $link->needs_update_since() ) {
			return null;
		}

		return $this->translations->find_in_group_by_language( $link->group_id(), $link->object_type(), $this->default_language );
	}

	/**
	 * The most recent revision of the source post saved strictly before $since.
	 *
	 * Passes `date_query`/`orderby` hints so a real WordPress site can filter and
	 * order this in SQL instead of transferring every revision's full content;
	 * `posts_per_page` still requests all matching rows (not just one) so the
	 * scan below stays the correctness guarantee regardless of how a given site
	 * or test double implements those hints.
	 *
	 * @param int    $source_id Source post id.
	 * @param string $since     "Needs update" marker timestamp ("Y-m-d H:i:s", GMT).
	 * @return object|null
	 */
	private function baseline_revision( $source_id, $since ) {
		$revisions = wp_get_post_revisions(
			$source_id,
			array(
				'posts_per_page' => -1,
				'orderby'        => 'date',
				'order'          => 'DESC',
				'date_query'     => array(
					array(
						'column'    => 'post_date_gmt',
						'before'    => (string) $since,
						'inclusive' => false,
					),
				),
			)
		);
		if ( empty( $revisions ) ) {
			return null;
		}

		$threshold = strtotime( (string) $since . ' UTC' );
		$best      = null;
		$best_time = null;

		foreach ( $revisions as $revision ) {
			if ( ! isset( $revision->post_date_gmt ) ) {
				continue;
			}

			$time = strtotime( (string) $revision->post_date_gmt . ' UTC' );
			if ( false === $time || ( false !== $threshold && $time >= $threshold ) ) {
				continue;
			}

			if ( null === $best_time || $time > $best_time ) {
				$best      = $revision;
				$best_time = $time;
			}
		}

		return $best;
	}
}
