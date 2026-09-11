<?php
/**
 * Per-language synced-pattern and template-part assignments for block themes.
 *
 * @package WakaLang
 */

namespace WakaLang\Infrastructure;

defined( 'ABSPATH' ) || exit;

/**
 * Stores which `wp_block` post a `core/block` should render per language, and
 * which template-part slug a `core/template-part` should use, in the
 * autoloaded `wakalang_block_refs` option. Shape mirrors {@see NavigationRefs}
 * (source-first maps; default language is never stored).
 */
class BlockRefs {

	const OPTION = 'wakalang_block_refs';

	/**
	 * Read the stored pattern assignment map.
	 *
	 * @return array<int,array<string,int>>
	 */
	public function get_pattern_assignments() {
		$all = $this->read_option();

		return isset( $all['patterns'] ) && is_array( $all['patterns'] ) ? $all['patterns'] : array();
	}

	/**
	 * Read the stored template-part slug assignment map.
	 *
	 * @return array<string,array<string,string>>
	 */
	public function get_part_assignments() {
		$all = $this->read_option();

		return isset( $all['template_parts'] ) && is_array( $all['template_parts'] ) ? $all['template_parts'] : array();
	}

	/**
	 * Resolve a pattern target for a source ref and language, or null.
	 *
	 * @param int    $source_ref Source wp_block post id.
	 * @param string $code       Target language code.
	 * @return int|null
	 */
	public function get_pattern( $source_ref, $code ) {
		$all        = $this->get_pattern_assignments();
		$source_ref = (int) $source_ref;
		$code       = sanitize_key( $code );

		if ( isset( $all[ $source_ref ][ $code ] ) && $all[ $source_ref ][ $code ] > 0 ) {
			return (int) $all[ $source_ref ][ $code ];
		}

		return null;
	}

	/**
	 * Resolve a template-part slug for a source slug and language, or null.
	 *
	 * @param string $source_slug Source template-part slug.
	 * @param string $code        Target language code.
	 * @return string|null
	 */
	public function get_part_slug( $source_slug, $code ) {
		$all         = $this->get_part_assignments();
		$source_slug = sanitize_title( (string) $source_slug );
		$code        = sanitize_key( $code );

		if ( '' === $source_slug || '' === $code ) {
			return null;
		}

		if ( isset( $all[ $source_slug ][ $code ] ) ) {
			$target = sanitize_title( (string) $all[ $source_slug ][ $code ] );
			if ( '' !== $target && $target !== $source_slug ) {
				return $target;
			}
		}

		return null;
	}

	/**
	 * Sanitise pattern assignments.
	 *
	 * @param array<int|string,mixed> $raw           Untrusted map.
	 * @param array<int,int|string>   $allowed_refs  Existing wp_block post ids.
	 * @param array<int,string>       $allowed_codes Non-default language codes.
	 * @return array<int,array<string,int>>
	 */
	public function sanitize_patterns( array $raw, array $allowed_refs, array $allowed_codes ) {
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
	 * Sanitise template-part slug assignments.
	 *
	 * @param array<string,mixed> $raw            Untrusted map.
	 * @param array<int,string>   $allowed_slugs  Known template-part slugs.
	 * @param array<int,string>   $allowed_codes  Non-default language codes.
	 * @return array<string,array<string,string>>
	 */
	public function sanitize_template_parts( array $raw, array $allowed_slugs, array $allowed_codes ) {
		$slugs = array();
		foreach ( $allowed_slugs as $slug ) {
			$slug = sanitize_title( (string) $slug );
			if ( '' !== $slug ) {
				$slugs[ $slug ] = true;
			}
		}

		$codes = array();
		foreach ( $allowed_codes as $code ) {
			$codes[ sanitize_key( $code ) ] = true;
		}

		$clean = array();

		foreach ( $raw as $source => $by_language ) {
			$source = sanitize_title( (string) $source );

			if ( '' === $source || ! isset( $slugs[ $source ] ) || ! is_array( $by_language ) ) {
				continue;
			}

			$entry = array();

			foreach ( $by_language as $code => $target ) {
				$code   = sanitize_key( $code );
				$target = sanitize_title( (string) $target );

				if ( '' === $code || ! isset( $codes[ $code ] ) || '' === $target ) {
					continue;
				}

				if ( ! isset( $slugs[ $target ] ) || $target === $source ) {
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
	 * Remove every reference to a deleted synced pattern from the stored map.
	 *
	 * @param int $ref Deleted wp_block post id.
	 * @return void
	 */
	public function forget_pattern( $ref ) {
		$ref     = (int) $ref;
		$all     = $this->read_option();
		$changed = false;

		$patterns = isset( $all['patterns'] ) && is_array( $all['patterns'] ) ? $all['patterns'] : array();

		foreach ( $patterns as $source => $by_language ) {
			if ( (int) $source === $ref ) {
				unset( $patterns[ $source ] );
				$changed = true;
				continue;
			}

			foreach ( $by_language as $code => $target ) {
				if ( (int) $target === $ref ) {
					unset( $patterns[ $source ][ $code ] );
					$changed = true;
				}
			}

			if ( isset( $patterns[ $source ] ) && empty( $patterns[ $source ] ) ) {
				unset( $patterns[ $source ] );
			}
		}

		if ( $changed ) {
			$all['patterns'] = $patterns;
			update_option( self::OPTION, $all, true );
		}
	}

	/**
	 * Prune references to a deleted post when it is a `wp_block`.
	 *
	 * @param int         $post_id Deleted post id.
	 * @param object|null $post    The post being deleted.
	 * @return void
	 */
	public function forget_for_deleted_post( $post_id, $post = null ) {
		if ( is_object( $post ) && isset( $post->post_type ) && 'wp_block' === $post->post_type ) {
			$this->forget_pattern( (int) $post_id );
		}
	}

	/**
	 * Read the raw option value.
	 *
	 * @return array<string,mixed>
	 */
	private function read_option() {
		$saved = get_option( self::OPTION, array() );

		return is_array( $saved ) ? $saved : array();
	}
}
