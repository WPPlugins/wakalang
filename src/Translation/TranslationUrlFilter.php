<?php
/**
 * Connects TranslationResolver to the URL filters.
 *
 * @package WakaLang
 */

namespace WakaLang\Translation;

use WakaLang\Frontend\HomeUrlFilter;
use WakaLang\Infrastructure\Options;
use WakaLang\Language\LanguageRepository;
use WakaLang\Routing\UrlBuilder;

defined( 'ABSPATH' ) || exit;

/**
 * Upgrades the switcher/hreflang URL (`wakalang_translate_post_url`) and internal
 * links (`wakalang_localized_url`) from a naive prefix swap to the real
 * translation target (PRODUCT_SPEC §6.3 / §7.4 / §7.5).
 *
 * The two filters differ on a missing translation:
 * - `wakalang_translate_post_url` returns '' when the (singular) object IS linked
 *   but has no translation in the target language, so hreflang omits it and the
 *   switcher applies its fallback. An unlinked object (or a non-singular request)
 *   passes through unchanged (the prefix swap).
 * - `wakalang_localized_url` resolves a *linked* internal link that has no
 *   translation in the target language via the configured `fallback_mode`
 *   (PRODUCT_SPEC §4.1 menu / §7.3): `language_home` links to the target
 *   language's home; `default_language` / `hide` link to the post's
 *   default-language version (its existing content). A link can never be
 *   "hidden", so the floor is the original (valid) URL — never the prefix-swapped
 *   URL, which would 404. An unlinked URL keeps the prefix swap unchanged.
 *
 * A re-entrancy guard is essential: resolving a permalink calls get_permalink(),
 * which re-fires post_link → the link localizer → `wakalang_localized_url`. The
 * guard makes that nested call a no-op so resolution cannot recurse.
 */
class TranslationUrlFilter {

	/**
	 * Translation target resolver.
	 *
	 * @var TranslationResolver
	 */
	private $resolver;

	/**
	 * Options gateway (reads `fallback_mode`).
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Language registry (resolves the default language).
	 *
	 * @var LanguageRepository
	 */
	private $repository;

	/**
	 * URL builder (language-home URLs for the `language_home` fallback).
	 *
	 * @var UrlBuilder
	 */
	private $builder;

	/**
	 * Post language scope (null keeps unlinked posts on the prefix swap).
	 *
	 * @var PostLanguageScope|null
	 */
	private $scope;

	/**
	 * Whether a resolution is in progress (re-entrancy guard).
	 *
	 * @var bool
	 */
	private $resolving = false;

	/**
	 * Per-request memo of url_to_postid() results, keyed by URL.
	 *
	 * Resolving a URL to a post id runs the rewrite matcher (and may query) on
	 * every internal link the localizer processes; the same menu/permalink URLs
	 * recur across the post_link and wp_nav_menu_objects filters within one
	 * request, so caching the mapping keeps it to one lookup per distinct URL.
	 *
	 * @var array<string,int>
	 */
	private $post_id_cache = array();

	/**
	 * Constructor.
	 *
	 * @param TranslationResolver $resolver   Translation target resolver.
	 * @param Options             $options    Options gateway.
	 * @param LanguageRepository  $repository Language registry.
	 * @param UrlBuilder          $builder    URL builder (language-home URLs).
	 * @param PostLanguageScope   $scope      Post language scope (Issue #878).
	 */
	public function __construct( TranslationResolver $resolver, Options $options, LanguageRepository $repository, UrlBuilder $builder, ?PostLanguageScope $scope = null ) {
		$this->resolver   = $resolver;
		$this->options    = $options;
		$this->repository = $repository;
		$this->builder    = $builder;
		$this->scope      = $scope;
	}

	/**
	 * Hook the resolver into the URL filters.
	 *
	 * @return void
	 */
	public function register() {
		add_filter( 'wakalang_translate_post_url', array( $this, 'filter_translate_post_url' ), 10, 3 );
		add_filter( 'wakalang_translate_term_url', array( $this, 'filter_translate_term_url' ), 10, 3 );
		add_filter( 'wakalang_localized_url', array( $this, 'filter_localized_url' ), 10, 4 );
		add_filter( 'wakalang_localized_term_url', array( $this, 'filter_localized_term_url' ), 10, 4 );
		add_filter( 'the_posts', array( $this, 'prime_query_posts' ), 10, 2 );
		add_filter( 'the_posts', array( $this, 'prime_nav_menu_item_links' ), 10, 2 );
	}

	/**
	 * Resolve the switcher/hreflang URL for the queried (singular) object.
	 *
	 * @param string $url             Default (prefix-swapped) URL.
	 * @param int    $object_id       Queried object id, or 0 on non-singular requests.
	 * @param string $target_language Target language code.
	 * @return string Real translation URL, '' (linked but missing), or $url.
	 */
	public function filter_translate_post_url( $url, $object_id, $target_language ) {
		$object_id = (int) $object_id;

		if ( $this->resolving || $object_id <= 0 ) {
			return $url;
		}

		$this->resolving = true;

		try {
			$resolved = $this->is_term_archive()
				? $this->resolver->resolve_term_url( $object_id, (string) $target_language )
				: $this->resolver->resolve_post_url( 'post', $object_id, (string) $target_language );

			// null → not linked: keep the prefix-swap default, unless the post is
			// not served in that language (Issue #878). '' → linked but no
			// translation: signal "missing". URL → the real translation.
			if ( null === $resolved ) {
				return $this->is_unlinked_post_served_in( $object_id, (string) $target_language ) ? (string) $url : '';
			}

			return $resolved;
		} finally {
			$this->resolving = false;
		}
	}

	/**
	 * Resolve a known term's archive URL in a target language (Issue #740).
	 *
	 * The term counterpart of {@see filter_translate_post_url()} for callers
	 * that already hold a term id and have no queried term archive — the REST
	 * and GraphQL term translation graph. Runs inside the same re-entrancy
	 * guard, so the `term_link` localization that get_term_link() triggers
	 * cannot rewrite the member's URL into the request's current language.
	 *
	 * @param string $url             Default URL ('' from the graph builder).
	 * @param int    $term_id         Term id.
	 * @param string $target_language Target language code.
	 * @return string Real term URL, '' (linked but excluded/missing), or $url.
	 */
	public function filter_translate_term_url( $url, $term_id, $target_language ) {
		$term_id = (int) $term_id;

		if ( $this->resolving || $term_id <= 0 ) {
			return (string) $url;
		}

		$this->resolving = true;

		try {
			$resolved = $this->resolver->resolve_term_url( $term_id, (string) $target_language );

			return null === $resolved ? (string) $url : $resolved;
		} finally {
			$this->resolving = false;
		}
	}

	/**
	 * Resolve an internal link to its real translated target, or its fallback.
	 *
	 * @param string $url             Prefix-localized (or unchanged) URL.
	 * @param string $original_url    Original URL before localization.
	 * @param string $target_language Target language code.
	 * @param mixed  $post            Known source post for core permalink filters.
	 * @return string Real translation URL, a fallback URL, or $url unchanged.
	 */
	public function filter_localized_url( $url, $original_url, $target_language, $post = null ) {
		if ( $this->resolving ) {
			return $url;
		}

		if ( ! $this->resolver_has_translations() ) {
			return $url;
		}

		if ( null !== $post ) {
			$post_id = is_object( $post ) && isset( $post->ID ) ? (int) $post->ID : (int) $post;

			return $post_id > 0
				? $this->resolve_localized_post_url( $url, $original_url, $target_language, $post_id )
				: $url;
		}

		$post_id = $this->url_to_post_id( (string) $original_url );
		if ( $post_id <= 0 ) {
			return $url;
		}

		return $this->resolve_localized_post_url( $url, $original_url, $target_language, $post_id );
	}

	/**
	 * Batch-prime translation links for a front-end post query.
	 *
	 * @param mixed $posts Query result posts.
	 * @param mixed $query Query that produced the posts.
	 * @return mixed
	 */
	public function prime_query_posts( $posts, $query ) {
		if ( ! is_array( $posts ) || empty( $posts ) || ( function_exists( 'is_admin' ) && is_admin() ) || $this->is_nav_menu_item_query( $query ) || ! $this->resolver_has_translations() ) {
			return $posts;
		}

		$ids = array();
		foreach ( $posts as $post ) {
			if ( is_object( $post ) && isset( $post->ID ) && (int) $post->ID > 0 ) {
				$ids[] = (int) $post->ID;
			}
		}

		if ( ! empty( $ids ) ) {
			$this->resolver->prime_post_links( $ids );
		}

		return $posts;
	}

	/**
	 * Batch-prime translation links for a menu's post- and term-linked items
	 * before WordPress resolves each item's own URL (Issue #431 / #639).
	 *
	 * `wp_get_nav_menu_items()` fetches `nav_menu_item` posts via `get_posts()`
	 * — firing `the_posts` here — and only *afterwards* runs its own per-item
	 * `array_map( 'wp_setup_nav_menu_item', $items )` loop, which is what calls
	 * `get_permalink()` / `get_term_link()` (→ `post_link` / `LinkFilter` /
	 * `MenuFilter` → this class) for each item and is where the per-item
	 * translation lookup actually happens. That loop finishes before
	 * `wp_nav_menu_objects` ever fires, so priming there (as MenuFilter's own
	 * filter runs) would find every link already resolved one at a time — this
	 * hook is the only point early enough to turn N single-object lookups into
	 * one batched query, for both `post_type` and `taxonomy` items.
	 *
	 * @param mixed $posts Query result posts.
	 * @param mixed $query Query that produced the posts.
	 * @return mixed
	 */
	public function prime_nav_menu_item_links( $posts, $query ) {
		if ( ! is_array( $posts ) || empty( $posts ) || ( function_exists( 'is_admin' ) && is_admin() ) || ! $this->is_nav_menu_item_query( $query ) || ! $this->resolver_has_translations() ) {
			return $posts;
		}

		$post_ids = array();
		$term_ids = array();
		foreach ( $posts as $post ) {
			if ( ! is_object( $post ) || ! isset( $post->ID ) ) {
				continue;
			}

			$type      = get_post_meta( (int) $post->ID, '_menu_item_type', true );
			$object_id = (int) get_post_meta( (int) $post->ID, '_menu_item_object_id', true );

			if ( 'post_type' === $type && $object_id > 0 ) {
				$post_ids[] = $object_id;
			} elseif ( 'taxonomy' === $type && $object_id > 0 ) {
				$term_ids[] = $object_id;
			}
		}

		if ( ! empty( $post_ids ) ) {
			$this->resolver->prime_post_links( $post_ids );
		}

		if ( ! empty( $term_ids ) ) {
			$this->resolver->prime_term_links( $term_ids );
		}

		return $posts;
	}

	/**
	 * Resolve term links to their real translated term target.
	 *
	 * @param string          $url             Prefix-localized URL.
	 * @param string          $original_url    Original term link before localization.
	 * @param string          $target_language Target language code.
	 * @param \WP_Term|object $term            Source term.
	 * @return string
	 */
	public function filter_localized_term_url( $url, $original_url, $target_language, $term ) {
		unset( $original_url );

		if ( $this->resolving || empty( $term->term_id ) || ! $this->resolver_has_translations() ) {
			return $url;
		}

		$this->resolving = true;

		try {
			$resolved = $this->resolver->resolve_term_url( (int) $term->term_id, (string) $target_language );

			return null === $resolved || '' === $resolved ? (string) $url : $resolved;
		} finally {
			$this->resolving = false;
		}
	}

	/**
	 * The fallback URL for a linked internal link with no target translation.
	 *
	 * Mirrors the switcher's `fallback_mode` so links stay consistent with it,
	 * except a link can never be "hidden": the floor is the original (valid) URL
	 * rather than '' or the 404-prone prefix swap.
	 *
	 * @param int    $post_id         Linked post id.
	 * @param string $target_language Target language code (no translation).
	 * @param string $original_url    Original URL before localization (valid floor).
	 * @return string
	 */
	private function fallback_for_missing_link( $post_id, $target_language, $original_url ) {
		if ( 'language_home' === $this->options->fallback_mode() ) {
			$home = $this->builder->home( $target_language );

			return '' !== $home ? $home : $original_url;
		}

		// `default_language` and `hide` both keep the link valid by pointing at the
		// post's default-language version (its existing content).
		$default = $this->repository->default_code();
		if ( '' !== $default && $default !== $target_language ) {
			$url = $this->resolver->resolve_post_url( 'post', $post_id, $default );
			if ( is_string( $url ) && '' !== $url ) {
				return $url;
			}
		}

		return $original_url;
	}

	/**
	 * Resolve a known post id, keeping the shared re-entrancy and fallback rules
	 * identical for permalink and arbitrary-URL callers.
	 *
	 * @param string $url             Prefix-localized URL.
	 * @param string $original_url    Original URL before localization.
	 * @param string $target_language Target language code.
	 * @param int    $post_id         Known source post id.
	 * @return string
	 */
	private function resolve_localized_post_url( $url, $original_url, $target_language, $post_id ) {
		$this->resolving = true;

		try {
			$resolved = $this->resolver->resolve_post_url( 'post', (int) $post_id, (string) $target_language );

			if ( null === $resolved ) {
				// Not linked. An unassigned post belongs to the default language
				// and 404s under another prefix (Issue #878), so keep the link
				// on its own valid URL there instead of the prefix swap.
				if ( $this->is_unlinked_post_served_in( (int) $post_id, (string) $target_language ) ) {
					return $this->remember_post_url( (string) $url, (int) $post_id );
				}

				return (string) $original_url;
			}

			if ( '' !== $resolved ) {
				return $this->remember_post_url( $resolved, (int) $post_id );
			}

			return $this->fallback_for_missing_link( (int) $post_id, (string) $target_language, (string) $original_url );
		} finally {
			$this->resolving = false;
		}
	}

	/**
	 * Whether an unlinked post is served under the target language's prefix.
	 *
	 * @param int    $post_id         Post id.
	 * @param string $target_language Target language code.
	 * @return bool
	 */
	private function is_unlinked_post_served_in( $post_id, $target_language ) {
		return null === $this->scope || $this->scope->is_served_in( (int) $post_id, $target_language );
	}

	/**
	 * Whether the translations table has any rows to resolve.
	 *
	 * @return bool
	 */
	private function resolver_has_translations() {
		return $this->resolver->has_translations();
	}

	/**
	 * Whether $query is the `get_posts()` query `wp_get_nav_menu_items()` runs
	 * for `nav_menu_item` posts. A missing method is treated as false so a
	 * non-WP query double cannot accidentally prime the wrong posts.
	 *
	 * @param mixed $query Query object.
	 * @return bool
	 */
	private function is_nav_menu_item_query( $query ) {
		return is_object( $query ) && method_exists( $query, 'get' ) && 'nav_menu_item' === $query->get( 'post_type' );
	}

	/**
	 * Resolve a URL to a post id (0 when it is not a singular permalink), memoised
	 * per request.
	 *
	 * @param string $url URL.
	 * @return int
	 */
	private function url_to_post_id( $url ) {
		if ( ! array_key_exists( $url, $this->post_id_cache ) && $this->is_prefixed_language_home( $url ) ) {
			// A language home is never a singular permalink: url_to_postid()
			// answers 0 for it, after running a WP_Query (Issue #1083).
			$this->post_id_cache[ $url ] = 0;
		}

		if ( ! array_key_exists( $url, $this->post_id_cache ) ) {
			// url_to_postid() calls home_url() internally to strip the site root
			// from the incoming URL. HomeUrlFilter would prefix that home URL with
			// the current language, causing the host-stripping logic to fail and
			// returning 0 for every permalink. Suppress the filter for this call.
			$this->post_id_cache[ $url ] = function_exists( 'url_to_postid' )
				? (int) HomeUrlFilter::without(
					static function () use ( $url ) {
						return url_to_postid( $url );
					}
				)
				: 0;
		}

		return $this->post_id_cache[ $url ];
	}

	/**
	 * Remember the post behind a URL this filter has just produced.
	 *
	 * WordPress renders a permalink (with its known post) and later hands the
	 * same URL back as plain markup, for example in a navigation block. The URL
	 * belongs to the post or to its translation in the same group, so either id
	 * resolves to the same target. Remembering it saves the url_to_postid()
	 * rewrite lookup and its queries for that markup (Issue #1083). An answer
	 * already in the memo is kept.
	 *
	 * @param string $url     URL produced for the post.
	 * @param int    $post_id Post id the URL was resolved from.
	 * @return string The URL, unchanged.
	 */
	private function remember_post_url( $url, $post_id ) {
		if ( '' !== $url && $post_id > 0 && ! array_key_exists( $url, $this->post_id_cache ) ) {
			$this->post_id_cache[ $url ] = $post_id;
		}

		return $url;
	}

	/**
	 * Whether a URL is exactly the home of an enabled language that carries a
	 * prefix, such as `/en/`. The site root is left to url_to_postid(), which
	 * can map it to a static front page.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	private function is_prefixed_language_home( $url ) {
		$normalized = rtrim( (string) $url, '/\\' );
		if ( '' === $normalized || rtrim( HomeUrlFilter::raw_home_url( '/' ), '/\\' ) === $normalized ) {
			return false;
		}

		foreach ( $this->repository->enabled() as $language ) {
			$home = $this->builder->home( $language->code() );
			if ( '' !== $home && rtrim( $home, '/\\' ) === $normalized ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the current queried object is a taxonomy term.
	 *
	 * @return bool
	 */
	private function is_term_archive() {
		return ( function_exists( 'is_category' ) && is_category() )
			|| ( function_exists( 'is_tag' ) && is_tag() )
			|| ( function_exists( 'is_tax' ) && is_tax() )
			|| $this->queried_object_is_term();
	}

	/**
	 * Whether the queried object looks like a WP_Term.
	 *
	 * @return bool
	 */
	private function queried_object_is_term() {
		if ( ! function_exists( 'get_queried_object' ) ) {
			return false;
		}

		$object = get_queried_object();

		return is_object( $object ) && isset( $object->term_id );
	}
}
