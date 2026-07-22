<?php
/**
 * Site-portable identity for the objects a translation link points at.
 *
 * @package WakaLang
 */

namespace WakaLang\Translation;

defined( 'ABSPATH' ) || exit;

/**
 * Translates between a translation link's site-local `object_id` and an identity
 * that survives a site-to-site move (issue #347).
 *
 * A WXR export/import renumbers every post and term, so `object_id` is worthless
 * on the receiving site. What WXR *does* preserve is the WordPress slug and the
 * post type / taxonomy (PRODUCT_SPEC §4.1 keeps the standard slug as the source
 * of truth), so that pair is the matching key here:
 *
 * - posts are described by post type + full path (`get_page_uri()`, i.e. the slug
 *   with its parent chain) and resolved back with {@see get_page_by_path()},
 *   falling back to the bare slug when the parent chain changed;
 * - terms are described by taxonomy + slug, which is unique per taxonomy (a term
 *   has no path — its slug is the whole identity).
 *
 * Nothing here writes: {@see identify()} reads an object to describe it and
 * {@see resolve()} looks one up. A member that cannot be matched is reported with
 * a reason rather than guessed at.
 */
class RelationshipIdentityResolver {

	/**
	 * No local object carries this identity.
	 */
	const REASON_NOT_FOUND = 'not_found';

	/**
	 * The member does not carry enough identity to match on (or names an object
	 * type WakaLang does not link).
	 */
	const REASON_UNSUPPORTED = 'unsupported';

	/**
	 * Describe the object a link points at, in a site-portable shape.
	 *
	 * @param TranslationLink $link Link to describe.
	 * @return array<string,mixed>|null Portable member, or null when the object is
	 *                                  gone or has no slug to match on.
	 */
	public function identify( TranslationLink $link ) {
		if ( 'post' === $link->object_type() ) {
			$identity = $this->identify_post( $link->object_id() );
		} elseif ( 'term' === $link->object_type() ) {
			$identity = $this->identify_term( $link->object_id() );
		} else {
			return null;
		}

		if ( null === $identity ) {
			return null;
		}

		return array_merge(
			array(
				'object_type'          => $link->object_type(),
				'language_code'        => $link->language_code(),
				'source_language_code' => $link->source_language_code(),
			),
			$identity
		);
	}

	/**
	 * Find the local object a portable member describes.
	 *
	 * @param array<string,mixed> $member Portable member.
	 * @return array{object_id:int,reason:string} Object id (0 when unmatched) and
	 *                                            the reason it went unmatched ('' on success).
	 */
	public function resolve( array $member ) {
		$type    = isset( $member['object_type'] ) ? (string) $member['object_type'] : '';
		$subtype = isset( $member['object_subtype'] ) ? (string) $member['object_subtype'] : '';
		$slug    = isset( $member['slug'] ) ? (string) $member['slug'] : '';
		$path    = isset( $member['path'] ) ? (string) $member['path'] : '';

		if ( '' === $slug || '' === $subtype || ! in_array( $type, array( 'post', 'term' ), true ) ) {
			return $this->miss( self::REASON_UNSUPPORTED );
		}

		$object_id = 'post' === $type
			? $this->find_post( $subtype, $slug, $path )
			: $this->find_term( $subtype, $slug );

		return $object_id > 0
			? array(
				'object_id' => $object_id,
				'reason'    => '',
			)
			: $this->miss( self::REASON_NOT_FOUND );
	}

	/**
	 * Describe a post by type, slug and path.
	 *
	 * @param int $post_id Post id.
	 * @return array<string,mixed>|null
	 */
	private function identify_post( $post_id ) {
		$post = get_post( $post_id );

		// get_post() falls back to the global post for an unknown id, so the id is
		// re-checked rather than trusted.
		if ( ! is_object( $post ) || (int) $post->ID !== (int) $post_id ) {
			return null;
		}

		$slug = (string) $post->post_name;
		if ( '' === $slug ) {
			return null;
		}

		return array(
			'object_subtype' => (string) $post->post_type,
			'slug'           => $slug,
			'path'           => (string) get_page_uri( $post ),
			'title'          => (string) $post->post_title,
		);
	}

	/**
	 * Describe a term by taxonomy and slug.
	 *
	 * @param int $term_id Term id.
	 * @return array<string,mixed>|null
	 */
	private function identify_term( $term_id ) {
		$term = get_term( $term_id );

		if ( ! is_object( $term ) || is_wp_error( $term ) ) {
			return null;
		}

		$slug = (string) $term->slug;
		if ( '' === $slug ) {
			return null;
		}

		return array(
			'object_subtype' => (string) $term->taxonomy,
			'slug'           => $slug,
			'title'          => (string) $term->name,
		);
	}

	/**
	 * Look up a post by path, then by bare slug.
	 *
	 * @param string $post_type Post type.
	 * @param string $slug      Post slug.
	 * @param string $path      Full path (slug with its parent chain).
	 * @return int Post id, or 0.
	 */
	private function find_post( $post_type, $slug, $path ) {
		foreach ( array_unique( array_filter( array( $path, $slug ) ) ) as $candidate ) {
			$post = get_page_by_path( $candidate, OBJECT, $post_type );

			if ( is_object( $post ) ) {
				return (int) $post->ID;
			}
		}

		return 0;
	}

	/**
	 * Look up a term by taxonomy and slug.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @param string $slug     Term slug.
	 * @return int Term id, or 0.
	 */
	private function find_term( $taxonomy, $slug ) {
		$term = get_term_by( 'slug', $slug, $taxonomy );

		return is_object( $term ) ? (int) $term->term_id : 0;
	}

	/**
	 * An unmatched result carrying a reason.
	 *
	 * @param string $reason Reason code.
	 * @return array{object_id:int,reason:string}
	 */
	private function miss( $reason ) {
		return array(
			'object_id' => 0,
			'reason'    => $reason,
		);
	}
}
