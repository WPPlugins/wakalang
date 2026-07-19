<?php
/**
 * Shared, batchable Translation Graph payload builder.
 *
 * @package WakaLang
 */

namespace WakaLang\Translation;

use WakaLang\Language\LanguageRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the `{ language, group_id, translations }` payload the public
 * Translation Graph REST field ({@see \WakaLang\Rest\PostTranslationsField},
 * Issue #287) exposes, in a form that also scales to a GraphQL DataLoader
 * (Issue #303): {@see build_many()} costs at most two queries — one
 * {@see TranslationRepository::find_for_objects()} call for every requested
 * post's own link, one {@see TranslationRepository::find_for_groups()} call for
 * every distinct group discovered — no matter how many post ids are requested.
 *
 * REST and GraphQL both delegate to this single class so their translation
 * graph semantics (visibility, URL resolution, payload shape) cannot drift
 * apart; see docs/WPGRAPHQL_ADAPTER.md.
 */
class TranslationGraphBuilder {

	/**
	 * Translation links repository.
	 *
	 * @var TranslationRepository
	 */
	private $translations;

	/**
	 * Language registry (for the default language of unlinked content).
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
	 * Build the translation-graph payload for a single post.
	 *
	 * @param int $post_id Post id.
	 * @return array<string,mixed>
	 */
	public function build( $post_id ) {
		$post_id = (int) $post_id;
		$built   = $this->build_many( $post_id > 0 ? array( $post_id ) : array() );

		return isset( $built[ $post_id ] ) ? $built[ $post_id ] : $this->unlinked();
	}

	/**
	 * Build the translation-graph payload for several posts in one batch.
	 *
	 * @param int[] $post_ids Post ids.
	 * @return array<int,array<string,mixed>> Keyed by post id (non-positive and
	 *                                         duplicate ids are dropped).
	 */
	public function build_many( array $post_ids ) {
		$ids = array();
		foreach ( $post_ids as $post_id ) {
			$post_id = (int) $post_id;
			if ( $post_id > 0 ) {
				$ids[] = $post_id;
			}
		}
		$ids = array_values( array_unique( $ids ) );

		if ( empty( $ids ) ) {
			return array();
		}

		// Batch #1: every requested post's own link, in one query.
		$links = $this->translations->find_for_objects( 'post', $ids );

		$group_ids = array();
		foreach ( $links as $link ) {
			$group_ids[] = $link->group_id();
		}
		$group_ids = array_values( array_unique( $group_ids ) );

		// Batch #2: every distinct group's membership, in one query.
		$groups = empty( $group_ids ) ? array() : $this->translations->find_for_groups( $group_ids );

		// Memoize collect_translations() per group: several requested ids
		// routinely share a group (e.g. a plain posts listing returning both a
		// ja and an en member of the same translation), and every member's
		// URL resolution redoes get_permalink() + the wakalang_translate_post_url
		// filter chain, not just a cache lookup — so without this, a batch of N
		// ids across M groups would redo that work up to N times instead of M.
		$translations_by_group = array();

		$out = array();
		foreach ( $ids as $post_id ) {
			if ( ! isset( $links[ $post_id ] ) ) {
				$out[ $post_id ] = $this->unlinked();
				continue;
			}

			$link     = $links[ $post_id ];
			$group_id = $link->group_id();

			if ( ! isset( $translations_by_group[ $group_id ] ) ) {
				$members                            = isset( $groups[ $group_id ] ) ? $groups[ $group_id ] : array();
				$translations_by_group[ $group_id ] = $this->collect_translations( $members );
			}

			$out[ $post_id ] = array(
				'language'     => $link->language_code(),
				'group_id'     => $group_id,
				'translations' => $translations_by_group[ $group_id ],
			);
		}

		return $out;
	}

	/**
	 * The payload for content that participates in no translation graph.
	 *
	 * @return array<string,mixed>
	 */
	private function unlinked() {
		return array(
			'language'     => $this->languages->default_code(),
			'group_id'     => '',
			'translations' => array(),
		);
	}

	/**
	 * Collect the publicly-viewable, resolvable post members of an
	 * already-fetched group membership.
	 *
	 * @param TranslationLink[] $members Group members (from find_for_groups()/translations_in_group()).
	 * @return array<int,array<string,mixed>>
	 */
	private function collect_translations( array $members ) {
		$out = array();

		foreach ( $members as $member ) {
			if ( 'post' !== $member->object_type() ) {
				continue;
			}

			$member_id = (int) $member->object_id();
			if ( ! is_post_publicly_viewable( $member_id ) ) {
				// Never expose a draft / private / non-public member's id or URL.
				continue;
			}

			// Resolve each member's own canonical language URL through the
			// guard-protected SSOT filter (backed by TranslationResolver). See
			// WakaLang\Rest\PostTranslationsField for why this must go through
			// the filter rather than the resolver directly.
			$url = (string) apply_filters( 'wakalang_translate_post_url', '', $member_id, $member->language_code() );
			if ( '' === $url ) {
				continue;
			}

			$out[] = array(
				'language' => $member->language_code(),
				'id'       => $member_id,
				'url'      => $url,
			);
		}

		return $out;
	}
}
