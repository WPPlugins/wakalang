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
	 * @return string|null
	 */
	public function resolve_post_url( $object_type, $object_id, $target_language ) {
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

		$url = get_permalink( $target->object_id() );
		if ( ! is_string( $url ) || '' === $url ) {
			return '';
		}

		return $this->builder->build( $url, (string) $target_language );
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
			return null;
		}

		$target = $this->repository->find_in_group_by_language( $link->group_id(), 'term', (string) $target_language );
		if ( null === $target ) {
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
	 * @return string
	 */
	public function resolve_permalink( $object_type, $object_id, $target_language ) {
		$url = $this->resolve_post_url( $object_type, $object_id, $target_language );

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
	 * Prime several source post links in one repository query.
	 *
	 * @param int[] $post_ids Post ids from the main loop.
	 * @return void
	 */
	public function prime_post_links( array $post_ids ) {
		$this->repository->find_for_objects( 'post', $post_ids );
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

		$group_id = (string) $group_id;
		if ( isset( $this->primed_groups[ $group_id ] ) ) {
			return;
		}
		$this->primed_groups[ $group_id ] = true;

		if ( ! function_exists( '_prime_post_caches' ) ) {
			return;
		}

		$ids = array();
		foreach ( $this->repository->translations_in_group( $group_id ) as $member ) {
			if ( 'post' === $member->object_type() ) {
				$ids[] = $member->object_id();
			}
		}

		if ( ! empty( $ids ) ) {
			// Post objects only — get_permalink() needs the WP_Post, not its meta.
			_prime_post_caches( $ids, false, false );
		}
	}
}
