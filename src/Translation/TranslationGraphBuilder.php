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
		return $this->build_many_for( 'post', $post_ids );
	}

	/**
	 * Build the translation-graph payload for a single term (Issue #740).
	 *
	 * @param int $term_id Term id.
	 * @return array<string,mixed>
	 */
	public function build_term( $term_id ) {
		$term_id = (int) $term_id;
		$built   = $this->build_many_terms( $term_id > 0 ? array( $term_id ) : array() );

		return isset( $built[ $term_id ] ) ? $built[ $term_id ] : $this->unlinked();
	}

	/**
	 * Build the translation-graph payload for several terms in one batch
	 * (Issue #740). Same two batched repository queries as {@see build_many()}.
	 *
	 * @param int[] $term_ids Term ids.
	 * @return array<int,array<string,mixed>> Keyed by term id (non-positive and
	 *                                         duplicate ids are dropped).
	 */
	public function build_many_terms( array $term_ids ) {
		return $this->build_many_for( 'term', $term_ids );
	}

	/**
	 * Shared batch body for posts and terms.
	 *
	 * @param string $object_type 'post' or 'term'.
	 * @param int[]  $object_ids  Object ids.
	 * @return array<int,array<string,mixed>>
	 */
	private function build_many_for( $object_type, array $object_ids ) {
		$ids = array();
		foreach ( $object_ids as $object_id ) {
			$object_id = (int) $object_id;
			if ( $object_id > 0 ) {
				$ids[] = $object_id;
			}
		}
		$ids = array_values( array_unique( $ids ) );

		if ( empty( $ids ) ) {
			return array();
		}

		// Batch #1: every requested object's own link, in one query.
		$links = $this->translations->find_for_objects( $object_type, $ids );

		$group_ids = array();
		foreach ( $links as $link ) {
			$group_ids[] = $link->group_id();
		}
		$group_ids = array_values( array_unique( $group_ids ) );

		// Batch #2: every distinct group's membership, in one query.
		$groups = empty( $group_ids ) ? array() : $this->translations->find_for_groups( $group_ids );

		if ( 'term' === $object_type ) {
			$this->prime_term_members( $groups );
		}

		// Memoize the collected translations per group: several requested ids
		// routinely share a group (e.g. a plain posts listing returning both a
		// ja and an en member of the same translation), and every member's
		// URL resolution redoes get_permalink()/get_term_link() + the guard
		// filter chain, not just a cache lookup — so without this, a batch of N
		// ids across M groups would redo that work up to N times instead of M.
		$translations_by_group = array();

		$out = array();
		foreach ( $ids as $object_id ) {
			if ( ! isset( $links[ $object_id ] ) ) {
				$out[ $object_id ] = $this->unlinked();
				continue;
			}

			$link     = $links[ $object_id ];
			$group_id = $link->group_id();

			if ( ! isset( $translations_by_group[ $group_id ] ) ) {
				$members                            = isset( $groups[ $group_id ] ) ? $groups[ $group_id ] : array();
				$translations_by_group[ $group_id ] = 'term' === $object_type
					? $this->collect_term_translations( $members )
					: $this->collect_translations( $members );
			}

			$out[ $object_id ] = array(
				'language'     => $link->language_code(),
				'group_id'     => $group_id,
				'translations' => $translations_by_group[ $group_id ],
			);
		}

		return $out;
	}

	/**
	 * Warm the term object and term meta caches for every term member of the
	 * fetched groups in one go, so the per-member URL resolution
	 * (`wakalang_translate_term_url` → archive-exclusion meta + get_term_link())
	 * reads caches instead of issuing a query per term.
	 *
	 * @param array<string,TranslationLink[]> $groups Group memberships keyed by group id.
	 * @return void
	 */
	private function prime_term_members( array $groups ) {
		$term_ids = array();
		foreach ( $groups as $members ) {
			foreach ( $members as $member ) {
				if ( 'term' === $member->object_type() ) {
					$term_ids[] = (int) $member->object_id();
				}
			}
		}

		if ( empty( $term_ids ) ) {
			return;
		}

		$term_ids = array_values( array_unique( $term_ids ) );
		if ( function_exists( '_prime_term_caches' ) ) {
			_prime_term_caches( $term_ids );
		}
		if ( function_exists( 'update_meta_cache' ) ) {
			update_meta_cache( 'term', $term_ids );
		}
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

	/**
	 * Collect the publicly viewable, resolvable term members of an
	 * already-fetched group membership (Issue #740).
	 *
	 * A term member is public when its taxonomy is viewable; terms have no
	 * draft or private state. Term-archive exclusion and the member's own
	 * language URL are both decided by the guard-protected
	 * `wakalang_translate_term_url` filter (backed by
	 * {@see TranslationResolver::resolve_term_url()}), mirroring how post
	 * members go through `wakalang_translate_post_url`. A member whose URL
	 * resolves to '' is dropped rather than faked.
	 *
	 * @param TranslationLink[] $members Group members.
	 * @return array<int,array<string,mixed>>
	 */
	private function collect_term_translations( array $members ) {
		$out = array();

		foreach ( $members as $member ) {
			if ( 'term' !== $member->object_type() ) {
				continue;
			}

			$taxonomy = (string) $member->object_subtype();
			if ( '' === $taxonomy || ! is_taxonomy_viewable( $taxonomy ) ) {
				continue;
			}

			$member_id = (int) $member->object_id();
			$url       = (string) apply_filters( 'wakalang_translate_term_url', '', $member_id, $member->language_code() );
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
