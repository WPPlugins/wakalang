<?php
/**
 * Resolves an object's translation target (object id + URL) for a language.
 *
 * @package WakaLang
 */

namespace WakaLang\Translation;

use WakaLang\Routing\UrlBuilder;

defined( 'ABSPATH' ) || exit;

/**
 * Given the current object (post/page/term) and a target language, returns the
 * translated object id and its permalink. This is the core the switcher,
 * hreflang and internal-link filters consume to point at the *real* translation
 * rather than a naive prefix swap (PRODUCT_SPEC §6.1 / §7.4).
 *
 * Resolution is pure: a missing translation yields null / '' so the caller owns
 * the fallback policy. The permalink is normalised to carry the target
 * language's URL prefix (a front-end permalink may already carry the current
 * language's prefix; UrlBuilder strips it and applies the target's).
 */
class TranslationResolver {

	/**
	 * Translation links repository.
	 *
	 * @var TranslationRepository
	 */
	private $repository;

	/**
	 * URL builder (applies the target language prefix).
	 *
	 * @var UrlBuilder
	 */
	private $builder;

	/**
	 * Groups whose member post caches have already been primed this request.
	 *
	 * @var array<string,bool>
	 */
	private $primed_groups = array();

	/**
	 * Groups whose member term caches have already been primed this request.
	 *
	 * @var array<string,bool>
	 */
	private $primed_term_groups = array();

	/**
	 * Constructor.
	 *
	 * @param TranslationRepository $repository Translation links repository.
	 * @param UrlBuilder            $builder    URL builder.
	 */
	public function __construct( TranslationRepository $repository, UrlBuilder $builder ) {
		$this->repository = $repository;
		$this->builder    = $builder;
	}

	/**
	 * The object id of the translation in $target_language, or null.
	 *
	 * Returns $object_id itself when $target_language is the object's own
	 * language; null when the object is not in a group or the group has no member
	 * for that language.
	 *
	 * @param string $object_type     Object type (e.g. "post").
	 * @param int    $object_id       Object id.
	 * @param string $target_language Target language code.
	 * @return int|null
	 */
	public function resolve_object_id( $object_type, $object_id, $target_language ) {
		$object_type = (string) $object_type;

		$link = $this->repository->find_for_object( $object_type, (int) $object_id );
		if ( null === $link ) {
			return null;
		}

		$target = $this->repository->find_in_group_by_language( $link->group_id(), $object_type, (string) $target_language );

		return null === $target ? null : $target->object_id();
	}

	/**
	 * Resolve a translation URL, distinguishing "not linked" from "missing".
	 *
	 * One pass over the repository decides all three outcomes, so a caller (the
	 * URL filter) never has to re-query to tell them apart:
	 * - `null` — the object is not in any translation group (caller should keep
	 *   its default, e.g. the prefix swap);
	 * - `''`   — linked, but the group has no (resolvable) translation in the
	 *   target language (caller hides it / falls back);
	 * - URL    — the target translation's permalink, normalised to carry the
	 *   target language's prefix regardless of any prefix the stored permalink has.
	 *
	 * @param string $object_type     Object type.
	 * @param int    $object_id       Object id.
	 * @param string $target_language Target language code.
	 * @param bool   $public_only     Treat a translation that is not publicly viewable
	 *                                (draft / future / pending / private …) as missing.
	 *                                Defaults to true so hreflang, the switcher and
	 *                                links never expose an unpublished translation;
	 *                                a logged-in user who may read the post still
	 *                                resolves it (preview). Admin tooling passes false.
	 * @return string|null
	 */
	public function resolve_post_url( $object_type, $object_id, $target_language, $public_only = true ) {
		$object_type = (string) $object_type;

		$link = $this->repository->find_for_object( $object_type, (int) $object_id );
		if ( null === $link ) {
			return null;
		}

		// The switcher / hreflang loop resolves the *same* source object once per
		// enabled language, each ending in get_permalink() for a *different* group
		// member — an N+1 over WP_Post. Prime the whole group's posts in one batch
		// (memoised per request) so those permalinks are served from cache.
		$this->prime_group_posts( $link->group_id(), $object_type );

		$target = $this->repository->find_in_group_by_language( $link->group_id(), $object_type, (string) $target_language );
		if ( null === $target ) {
			return '';
		}

		if ( $public_only && 'post' === $object_type && ! $this->is_viewable_target( $target->object_id(), (int) $object_id ) ) {
			return '';
		}

		$url = get_permalink( $target->object_id() );
		if ( ! is_string( $url ) || '' === $url ) {
			return '';
		}

		return $this->builder->build( $url, (string) $target_language );
	}

	/**
	 * Whether a translation target may be exposed in a public URL.
	 *
	 * Outside a virtual source view, the source itself is always allowed. Other
	 * members must be published; a logged-in user who can read the post (editor
	 * preview) also passes. Password-protected published posts stay visible: their
	 * URL is publicly reachable. A virtual source view requires publish status even
	 * for an editor and never advertises unpublished links. When the post object cannot be loaded there is no
	 * status to judge, so the previous behaviour (permalink decides) is kept.
	 *
	 * @param int $target_id Target post id.
	 * @param int $source_id Source post id.
	 * @return bool
	 */
	private function is_viewable_target( $target_id, $source_id ) {
		$main_query     = isset( $GLOBALS['wp_query'] ) ? $GLOBALS['wp_query'] : null;
		$virtual_source = $main_query instanceof \WP_Query && (bool) $main_query->get( \WakaLang\Frontend\SourceFallback::QUERY_VAR );
		if ( (int) $target_id === (int) $source_id && ! $virtual_source ) {
			return true;
		}

		$post = get_post( (int) $target_id );
		if ( ! is_object( $post ) ) {
			return ! $virtual_source;
		}

		if ( 'publish' === $post->post_status ) {
			return true;
		}

		return ! $virtual_source && is_user_logged_in() && current_user_can( 'read_post', (int) $target_id );
	}

	/**
	 * Resolve a translated term URL, distinguishing "not linked" from "missing".
	 *
	 * @param int    $term_id         Source term id.
	 * @param string $target_language Target language code.
	 * @return string|null
	 */
	public function resolve_term_url( $term_id, $target_language ) {
		$link = $this->repository->find_for_object( 'term', (int) $term_id );
		if ( null === $link ) {
			// No translation URL can be exposed. Leave unlinked URLs to the
			// caller; TermArchiveExclusionGuard owns their archive access policy.
			return null;
		}

		// Mirrors resolve_post_url()'s prime_group_posts(): the switcher/hreflang
		// loop resolves the same source term once per enabled language, each ending
		// in get_term_link() for a different group member — an N+1 over WP_Term.
		$this->prime_term_groups( array( $link->group_id() ) );

		if ( TermArchiveExclusion::is_excluded( $term_id ) ) {
			return '';
		}

		$target = $this->repository->find_in_group_by_language( $link->group_id(), 'term', (string) $target_language );
		if ( null === $target || TermArchiveExclusion::is_excluded( $target->object_id() ) ) {
			return '';
		}

		$url = get_term_link( $target->object_id(), (string) $target->object_subtype() );
		if ( is_wp_error( $url ) || '' === $url ) {
			return '';
		}

		return $this->builder->build( $url, (string) $target_language );
	}

	/**
	 * The permalink of the translation in $target_language, or '' when none.
	 *
	 * Collapses resolve_post_url()'s "not linked" / "missing" cases into ''.
	 *
	 * @param string $object_type     Object type.
	 * @param int    $object_id       Object id.
	 * @param string $target_language Target language code.
	 * @param bool   $public_only     See {@see resolve_post_url()}.
	 * @return string
	 */
	public function resolve_permalink( $object_type, $object_id, $target_language, $public_only = true ) {
		$url = $this->resolve_post_url( $object_type, $object_id, $target_language, $public_only );

		return is_string( $url ) ? $url : '';
	}

	/**
	 * Whether any translation links exist on this site.
	 *
	 * @return bool
	 */
	public function has_translations() {
		return $this->repository->has_links();
	}

	/**
	 * Warm the repository's cross-request fallback map when applicable.
	 *
	 * @return void
	 */
	public function prime_request_cache() {
		$this->repository->prime_request_cache();
	}

	/**
	 * Prime several source post links in one repository query.
	 *
	 * @param int[] $post_ids Post ids from the main loop.
	 * @return void
	 */
	public function prime_post_links( array $post_ids ) {
		$links = $this->repository->find_for_objects( 'post', $post_ids );
		if ( empty( $links ) ) {
			return;
		}

		$group_ids = array();
		foreach ( $links as $link ) {
			$group_ids[ $link->group_id() ] = true;
		}

		$this->prime_post_groups( array_keys( $group_ids ) );
	}

	/**
	 * Warm the WP_Post cache for every post member of a translation group.
	 *
	 * Only post-backed members are primed (the sole translatable object_type
	 * today; terms/CPTs are a future seam). Memoised per group so a multi-language
	 * render primes once, not per language.
	 *
	 * @param string $group_id    Translation group id.
	 * @param string $object_type Object type being resolved.
	 * @return void
	 */
	private function prime_group_posts( $group_id, $object_type ) {
		if ( 'post' !== $object_type ) {
			return;
		}

		$this->prime_post_groups( array( (string) $group_id ) );
	}

	/**
	 * Warm every post member across several translation groups in one batch.
	 *
	 * @param string[] $group_ids Translation group ids.
	 * @return void
	 */
	private function prime_post_groups( array $group_ids ) {
		$to_prime = array();
		foreach ( $group_ids as $group_id ) {
			$group_id = (string) $group_id;
			if ( '' === $group_id || isset( $this->primed_groups[ $group_id ] ) ) {
				continue;
			}
			$this->primed_groups[ $group_id ] = true;
			$to_prime[]                       = $group_id;
		}

		if ( empty( $to_prime ) || ! function_exists( '_prime_post_caches' ) ) {
			return;
		}

		$ids = array();
		foreach ( $this->repository->find_for_groups( $to_prime ) as $members ) {
			foreach ( $members as $member ) {
				if ( 'post' === $member->object_type() ) {
					$ids[] = $member->object_id();
				}
			}
		}

		if ( ! empty( $ids ) ) {
			// Post objects only — get_permalink() needs the WP_Post, not its meta.
			_prime_post_caches( array_values( array_unique( $ids ) ), false, false );
		}
	}

	/**
	 * Batch-warm three things for a list of source term ids: the WP_Term cache
	 * for $term_ids itself, the repository link row for each, and — for every id
	 * that turns out to be linked — the WP_Term cache for its whole group's other
	 * language members too (via prime_term_groups(), which may cover a larger id
	 * set than $term_ids).
	 *
	 * The first (direct) WP_Term batch removes the get_term() WordPress core
	 * itself runs per taxonomy menu item while building it — this must happen
	 * before that per-item processing, not inside resolve_term_url(), since by
	 * then each item's own get_term() call has already fired individually. The
	 * repository batch removes the per-item find_for_object() query a caller
	 * would otherwise run one at a time via resolve_term_url(). The group batch
	 * removes the get_term_link() resolve_term_url() itself would otherwise run
	 * once per resolved target. _prime_term_caches() is cache-aware, so an id
	 * already warmed by the direct batch costs nothing extra when the group
	 * batch reaches it again.
	 *
	 * @param int[] $term_ids Source term ids (e.g. from menu items).
	 * @return void
	 */
	public function prime_term_links( array $term_ids ) {
		update_meta_cache( 'term', $term_ids );
		if ( function_exists( '_prime_term_caches' ) ) {
			_prime_term_caches( $term_ids );
		}

		$links = $this->repository->find_for_objects( 'term', $term_ids );
		if ( empty( $links ) ) {
			return;
		}

		$group_ids = array();
		foreach ( $links as $link ) {
			$group_ids[ $link->group_id() ] = true;
		}

		$this->prime_term_groups( array_keys( $group_ids ) );
	}

	/**
	 * Warm the WP_Term cache for every member across several translation groups
	 * in one batch, memoised per group (so a later single-group resolve, e.g. the
	 * hreflang loop, is already warm).
	 *
	 * Unlike {@see prime_group_posts()}, several groups can be primed together in
	 * one call — find_for_groups() batches the repository read across all of them
	 * — which is what lets a menu of many taxonomy items resolve without one
	 * get_term_link() per item.
	 *
	 * @param string[] $group_ids Translation group ids.
	 * @return void
	 */
	private function prime_term_groups( array $group_ids ) {
		$to_prime = array();
		foreach ( $group_ids as $group_id ) {
			$group_id = (string) $group_id;
			if ( '' === $group_id || isset( $this->primed_term_groups[ $group_id ] ) ) {
				continue;
			}
			$this->primed_term_groups[ $group_id ] = true;
			$to_prime[]                            = $group_id;
		}

		$ids      = array();
		$meta_ids = array();
		foreach ( $this->repository->find_for_groups( $group_ids ) as $group_id => $members ) {
			foreach ( $members as $member ) {
				if ( 'term' === $member->object_type() ) {
					$meta_ids[] = $member->object_id();
					if ( in_array( $group_id, $to_prime, true ) ) {
						$ids[] = $member->object_id();
					}
				}
			}
		}

		// Group membership can grow after an earlier resolution in this request.
		// The repository and meta APIs are cache-aware; warm current members even
		// when their term objects were already primed.
		if ( ! empty( $meta_ids ) ) {
			update_meta_cache( 'term', $meta_ids );
		}
		if ( ! empty( $ids ) && function_exists( '_prime_term_caches' ) ) {
			_prime_term_caches( $ids );
		}
	}
}
