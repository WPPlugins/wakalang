<?php
/**
 * Reads Polylang's languages and translation groups for migration.
 *
 * @package WakaLang
 */

namespace WakaLang\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * A {@see MigrationSource} backed by Polylang's data model:
 *
 * - Languages are terms in the `language` taxonomy (term slug = language code,
 *   serialized description carries the locale). The default language slug is in
 *   the `polylang` option (`default_lang`).
 * - Post translation groups are terms in the `post_translations` taxonomy and
 *   term translation groups are terms in `term_translations`; each such term's
 *   serialized description maps a language slug to the object id.
 *
 * Everything is read locally through WordPress APIs — no external communication.
 * The data model is version-dependent, so reads degrade safely: when the Polylang
 * taxonomies are absent {@see is_available()} is false and the importer never
 * registers a Polylang surface. The actual reads live in overridable `fetch_*`
 * seams so the normalisation can be unit-tested without a database.
 */
class PolylangReader implements MigrationSource {

	/**
	 * {@inheritDoc}
	 */
	public function id() {
		return 'polylang';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label() {
		return 'Polylang';
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_available() {
		return $this->taxonomies_exist();
	}

	/**
	 * {@inheritDoc}
	 */
	public function languages() {
		$default   = $this->default_language_slug();
		$languages = array();

		foreach ( $this->fetch_language_terms() as $term ) {
			$slug = isset( $term->slug ) ? (string) $term->slug : '';
			if ( '' === $slug ) {
				continue;
			}

			$meta   = self::decode_description( isset( $term->description ) ? $term->description : '' );
			$name   = isset( $term->name ) ? (string) $term->name : $slug;
			$locale = isset( $meta['locale'] ) ? (string) $meta['locale'] : '';

			$languages[] = array(
				'code'        => $slug,
				'locale'      => $locale,
				'name'        => $name,
				'native_name' => $name,
				'url_prefix'  => $slug,
				'is_default'  => ( '' !== $default && $slug === $default ),
			);
		}

		return $languages;
	}

	/**
	 * {@inheritDoc}
	 */
	public function relationships() {
		$groups = array();

		foreach ( $this->fetch_translation_terms( 'post_translations' ) as $term ) {
			$group = $this->group_from_map(
				self::decode_map( isset( $term->description ) ? $term->description : '' ),
				'post'
			);
			if ( ! empty( $group ) ) {
				$groups[] = $group;
			}
		}

		foreach ( $this->fetch_translation_terms( 'term_translations' ) as $term ) {
			$group = $this->group_from_map(
				self::decode_map( isset( $term->description ) ? $term->description : '' ),
				'term'
			);
			if ( ! empty( $group ) ) {
				$groups[] = $group;
			}
		}

		return $groups;
	}

	/**
	 * Build a normalised group from a Polylang [language => object id] map.
	 *
	 * @param array<string,int> $map         Language-slug to object-id map.
	 * @param string            $object_type `post` or `term`.
	 * @return array<int,array<string,mixed>>
	 */
	private function group_from_map( array $map, $object_type ) {
		$members = array();

		foreach ( $map as $language => $object_id ) {
			$subtype = 'post' === $object_type
				? $this->post_subtype( $object_id )
				: $this->term_taxonomy( $object_id );

			if ( '' === $subtype ) {
				continue;
			}

			$members[] = array(
				'object_type'          => $object_type,
				'object_subtype'       => $subtype,
				'object_id'            => $object_id,
				'language_code'        => $language,
				'source_language_code' => '',
			);
		}

		return $members;
	}

	/**
	 * Decode a Polylang translation-group description into [language => id].
	 *
	 * Polylang stores the group as a serialized array keyed by language slug. A
	 * non-language bookkeeping entry (numeric key) and any non-positive id are
	 * dropped. Object instantiation is disabled when unserialising.
	 *
	 * @param mixed $description Serialized term description.
	 * @return array<string,int>
	 */
	public static function decode_map( $description ) {
		$data = self::unserialize_array( $description );
		$map  = array();

		foreach ( $data as $language => $object_id ) {
			if ( ! is_scalar( $object_id ) ) {
				continue;
			}

			$language  = sanitize_key( (string) $language );
			$object_id = (int) $object_id;

			// Language slugs are non-numeric (en, ja, pt-br); drop Polylang's
			// numeric bookkeeping key and any non-positive id.
			if ( '' === $language || is_numeric( $language ) || $object_id <= 0 ) {
				continue;
			}

			$map[ $language ] = $object_id;
		}

		return $map;
	}

	/**
	 * Decode a Polylang language term description into its settings array.
	 *
	 * @param mixed $description Serialized term description.
	 * @return array<string,mixed>
	 */
	public static function decode_description( $description ) {
		return self::unserialize_array( $description );
	}

	/**
	 * Safely unserialize a string into an array (no object instantiation).
	 *
	 * @param mixed $value Serialized string.
	 * @return array<mixed>
	 */
	private static function unserialize_array( $value ) {
		if ( ! is_string( $value ) || '' === $value ) {
			return array();
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- trusted local Polylang data; object instantiation disabled.
		$data = @unserialize( $value, array( 'allowed_classes' => false ) );

		return is_array( $data ) ? $data : array();
	}

	/**
	 * Whether Polylang's taxonomies are registered (overridable for tests).
	 *
	 * @return bool
	 */
	protected function taxonomies_exist() {
		return taxonomy_exists( 'language' ) && taxonomy_exists( 'post_translations' );
	}

	/**
	 * The Polylang language terms (overridable for tests).
	 *
	 * @return array<int,object>
	 */
	protected function fetch_language_terms() {
		$terms = get_terms(
			array(
				'taxonomy'   => 'language',
				'hide_empty' => false,
			)
		);

		return is_array( $terms ) ? $terms : array();
	}

	/**
	 * The default language slug from the polylang option (overridable for tests).
	 *
	 * @return string
	 */
	protected function default_language_slug() {
		$option = get_option( 'polylang' );

		return is_array( $option ) && isset( $option['default_lang'] ) ? (string) $option['default_lang'] : '';
	}

	/**
	 * The translation-group terms of a taxonomy (overridable for tests).
	 *
	 * @param string $taxonomy `post_translations` or `term_translations`.
	 * @return array<int,object>
	 */
	protected function fetch_translation_terms( $taxonomy ) {
		$terms = get_terms(
			array(
				'taxonomy'   => (string) $taxonomy,
				'hide_empty' => false,
			)
		);

		return is_array( $terms ) ? $terms : array();
	}

	/**
	 * The post type of a post id, or '' when it cannot be resolved (overridable).
	 *
	 * @param int $object_id Post id.
	 * @return string
	 */
	protected function post_subtype( $object_id ) {
		$type = get_post_type( (int) $object_id );

		return is_string( $type ) && '' !== $type ? $type : '';
	}

	/**
	 * The taxonomy of a term id, or '' when it cannot be resolved (overridable).
	 *
	 * @param int $object_id Term id.
	 * @return string
	 */
	protected function term_taxonomy( $object_id ) {
		$term = get_term( (int) $object_id );

		return is_object( $term ) && isset( $term->taxonomy ) ? (string) $term->taxonomy : '';
	}
}
