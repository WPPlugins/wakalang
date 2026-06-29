<?php
/**
 * Per-language navigation-block (wp_navigation) assignments for block themes.
 *
 * @package WakaLang
 */

namespace WakaLang\Infrastructure;

defined( 'ABSPATH' ) || exit;

/**
 * Stores which `wp_navigation` post the `core/navigation` block should render per
 * language, in the autoloaded `wakalang_navigation_refs` option. This is the
 * block-theme (FSE) counterpart of {@see MenuLocations} (which targets classic
 * theme menu locations): a block theme renders its menu through `core/navigation`,
 * which references a `wp_navigation` post by id (`ref`), not a theme menu location.
 *
 * The shape is **source-first** `['<source_ref:int>' => ['<lang>' => <target_ref:int>]]`:
 * each row of the admin table is a source navigation, each column a language. The
 * default language is never stored — the block keeps its own `ref`
 * ({@see \WakaLang\Frontend\NavigationRefFilter}).
 *
 * Autoloaded because {@see \WakaLang\Frontend\NavigationRefFilter} reads it on
 * (almost) every front-end request via the `render_block_data` filter.
 */
class NavigationRefs {

	const OPTION = 'wakalang_navigation_refs';

	/**
	 * Read the raw (already-sanitised on write) assignment map.
	 *
	 * @return array<int,array<string,int>>
	 */
	public function get_all() {
		$saved = get_option( self::OPTION, array() );

		return is_array( $saved ) ? $saved : array();
	}

	/**
	 * Resolve the navigation assigned to a source ref for a language, or null.
	 *
	 * @param int    $source_ref Source wp_navigation post id (the block's own ref).
	 * @param string $code       Target language code.
	 * @return int|null Positive wp_navigation post id, or null when nothing is assigned.
	 */
	public function get( $source_ref, $code ) {
		$all        = $this->get_all();
		$source_ref = (int) $source_ref;

		if ( isset( $all[ $source_ref ][ $code ] ) && $all[ $source_ref ][ $code ] > 0 ) {
			return (int) $all[ $source_ref ][ $code ];
		}

		return null;
	}

	/**
	 * Sanitise an untrusted assignment map.
	 *
	 * Keeps only sources and targets that exist (passed in as $allowed_refs, the
	 * site's wp_navigation post ids — so this store never calls get_post), allowed
	 * languages, casts each ref with absint, drops zero / non-existent / self
	 * (target === source) targets, and drops any source left empty. Operates purely
	 * on the passed-in value — it does not read the stored option. Persistence is
	 * the caller's concern; the admin registers this as a Settings API
	 * `sanitize_callback`.
	 *
	 * @param array<int|string,mixed> $raw          Untrusted assignment map.
	 * @param array<int,int|string>   $allowed_refs Existing wp_navigation post ids.
	 * @param array<int,string>       $allowed_codes Language codes that may be stored.
	 * @return array<int,array<string,int>>
	 */
	public function sanitize( array $raw, array $allowed_refs, array $allowed_codes ) {
		$refs = array();
		foreach ( $allowed_refs as $ref ) {
			$refs[ (int) $ref ] = true;
		}

		$codes = array();
		foreach ( $allowed_codes as $code ) {
			$codes[ sanitize_key( $code ) ] = true;
		}

		$clean = array();

		foreach ( $raw as $source => $by_language ) {
			$source = (int) $source;

			if ( ! isset( $refs[ $source ] ) || ! is_array( $by_language ) ) {
				continue;
			}

			$entry = array();

			foreach ( $by_language as $code => $target ) {
				$code   = sanitize_key( $code );
				$target = absint( $target );

				if ( '' === $code || ! isset( $codes[ $code ] ) || 0 === $target ) {
					continue;
				}

				// Drop assignments to a navigation that no longer exists, and no-op
				// self-maps (a source pointing at itself).
				if ( ! isset( $refs[ $target ] ) || $target === $source ) {
					continue;
				}

				$entry[ $code ] = $target;
			}

			if ( ! empty( $entry ) ) {
				$clean[ $source ] = $entry;
			}
		}

		return $clean;
	}

	/**
	 * Remove every reference to a deleted navigation from the stored map.
	 *
	 * A `wp_navigation` id can appear both as a source key and as a target value, so
	 * the prune is bidirectional. Called from `before_delete_post` so the option
	 * never points at a post that no longer exists. Persists only when something
	 * actually changed.
	 *
	 * @param int $ref The deleted wp_navigation post id.
	 * @return void
	 */
	public function forget_ref( $ref ) {
		$ref     = (int) $ref;
		$all     = $this->get_all();
		$changed = false;

		foreach ( $all as $source => $by_language ) {
			// Drop a whole source that is the deleted navigation.
			if ( (int) $source === $ref ) {
				unset( $all[ $source ] );
				$changed = true;
				continue;
			}

			// Drop any target that is the deleted navigation.
			foreach ( $by_language as $code => $target ) {
				if ( (int) $target === $ref ) {
					unset( $all[ $source ][ $code ] );
					$changed = true;
				}
			}

			if ( empty( $all[ $source ] ) ) {
				unset( $all[ $source ] );
			}
		}

		if ( $changed ) {
			update_option( self::OPTION, $all, true );
		}
	}

	/**
	 * Prune references to a deleted post when it is a `wp_navigation`.
	 *
	 * Thin `before_delete_post` adapter (kept a named method, not a closure, so it
	 * is unit-testable). Ignores every other post type.
	 *
	 * @param int         $post_id Deleted post id.
	 * @param object|null $post    The post being deleted (WP_Post in WordPress).
	 * @return void
	 */
	public function forget_for_deleted_post( $post_id, $post = null ) {
		if ( is_object( $post ) && isset( $post->post_type ) && 'wp_navigation' === $post->post_type ) {
			$this->forget_ref( (int) $post_id );
		}
	}
}
