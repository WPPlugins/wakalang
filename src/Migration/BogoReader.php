<?php
/**
 * Reads Bogo's languages and translation groups for migration.
 *
 * @package WakaLang
 */

namespace WakaLang\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * A {@see MigrationSource} backed by Bogo's post-meta model:
 *
 * - Each localised post carries `_locale` (Bogo locale, e.g. `en_US` or `ja`).
 * - Translation siblings share the same `_original_post` value (the original
 *   post's id for back-compat, or a canonical URL both sides store).
 *
 * Everything is read locally through WordPress APIs — no external communication.
 * When no Bogo meta is present {@see is_available()} is false and the importer
 * never registers a Bogo surface. The reads live in overridable `fetch_*` seams
 * so the normalisation can be unit-tested without a database.
 */
class BogoReader implements MigrationSource {

	/**
	 * {@inheritDoc}
	 */
	public function id() {
		return 'bogo';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label() {
		return 'Bogo';
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_available() {
		return $this->has_bogo_meta();
	}

	/**
	 * {@inheritDoc}
	 */
	public function languages() {
		$default   = $this->default_locale();
		$locales   = $this->fetch_distinct_locales();
		$languages = array();

		foreach ( $locales as $locale ) {
			$locale = (string) $locale;
			if ( '' === $locale ) {
				continue;
			}

			$code = self::locale_to_language_code( $locale );
			if ( '' === $code ) {
				continue;
			}

			$languages[] = array(
				'code'        => $code,
				'locale'      => $locale,
				'name'        => self::display_name_for_locale( $locale, $code ),
				'native_name' => self::display_name_for_locale( $locale, $code ),
				'url_prefix'  => $code,
				'is_default'  => ( '' !== $default && $locale === $default ),
			);
		}

		return $languages;
	}

	/**
	 * {@inheritDoc}
	 */
	public function relationships() {
		$rows   = $this->fetch_member_rows();
		$groups = array();

		foreach ( $this->group_rows( $rows ) as $members ) {
			if ( ! empty( $members ) ) {
				$groups[] = $members;
			}
		}

		return $groups;
	}

	/**
	 * Derive a WakaLang language code from a Bogo locale tag.
	 *
	 * @param string $locale Bogo locale (e.g. `en_US`, `ja`).
	 * @return string Sanitised language code, or '' when unparseable.
	 */
	public static function locale_to_language_code( $locale ) {
		$locale = strtolower( str_replace( '-', '_', trim( (string) $locale ) ) );
		if ( '' === $locale ) {
			return '';
		}

		$parts = explode( '_', $locale );
		$code  = sanitize_key( $parts[0] );

		return '' !== $code ? $code : '';
	}

	/**
	 * A human-readable label for a locale when Bogo's own registry is absent.
	 *
	 * @param string $locale Bogo locale tag.
	 * @param string $code   Derived language code.
	 * @return string
	 */
	public static function display_name_for_locale( $locale, $code ) {
		$locale = (string) $locale;
		$code   = (string) $code;

		return '' !== $locale ? $locale : $code;
	}

	/**
	 * Group member rows into normalised translation groups.
	 *
	 * @param array<int,array<string,mixed>> $rows Rows from {@see fetch_member_rows()}.
	 * @return array<string,array<int,array<string,mixed>>>
	 */
	private function group_rows( array $rows ) {
		$bucket = array();

		foreach ( $rows as $row ) {
			$post_id = isset( $row['post_id'] ) ? (int) $row['post_id'] : 0;
			if ( $post_id <= 0 ) {
				continue;
			}

			$post_type = isset( $row['post_type'] ) ? (string) $row['post_type'] : '';
			if ( '' === $post_type || ! $this->is_importable_post_type( $post_type ) ) {
				continue;
			}

			$locale = isset( $row['locale'] ) ? (string) $row['locale'] : '';
			if ( '' === $locale ) {
				$locale = $this->default_locale();
			}

			$language = self::locale_to_language_code( $locale );
			if ( '' === $language ) {
				continue;
			}

			$original = isset( $row['original_post'] ) ? $row['original_post'] : '';
			$key      = $this->group_key( $post_id, $original );

			$bucket[ $key ][] = array(
				'object_type'          => 'post',
				'object_subtype'       => $post_type,
				'object_id'            => $post_id,
				'language_code'        => $language,
				'source_language_code' => '',
			);
		}

		return $bucket;
	}

	/**
	 * Canonical group key for a post and its `_original_post` meta value.
	 *
	 * @param int        $post_id  Post id.
	 * @param string|int $original `_original_post` meta (id, URL, or empty).
	 * @return string
	 */
	private function group_key( $post_id, $original ) {
		if ( is_numeric( $original ) && (int) $original > 0 ) {
			return 'id:' . (int) $original;
		}

		$original = trim( (string) $original );
		if ( '' === $original ) {
			return 'id:' . (int) $post_id;
		}

		$resolved = self::post_id_from_original_reference( $original );
		if ( $resolved > 0 ) {
			return 'id:' . $resolved;
		}

		return 'url:' . $original;
	}

	/**
	 * Resolve a Bogo `_original_post` URL (or bare id string) to a post id.
	 *
	 * @param string $reference Original-post meta value.
	 * @return int Post id, or 0 when it cannot be resolved.
	 */
	public static function post_id_from_original_reference( $reference ) {
		$reference = trim( (string) $reference );
		if ( '' === $reference ) {
			return 0;
		}

		if ( ctype_digit( $reference ) ) {
			return (int) $reference;
		}

		foreach ( array( 'p', 'page_id', 'post_id' ) as $key ) {
			if ( preg_match( '/(?:^|[?&]' . preg_quote( $key, '/' ) . '=)(\d+)/', $reference, $matches ) ) {
				return (int) $matches[1];
			}
		}

		return 0;
	}

	/**
	 * Whether a post type should be imported (overridable for tests).
	 *
	 * @param string $post_type Post type slug.
	 * @return bool
	 */
	protected function is_importable_post_type( $post_type ) {
		$post_type = (string) $post_type;

		return in_array( $post_type, array( 'post', 'page' ), true ) || post_type_exists( $post_type );
	}

	/**
	 * Whether any Bogo `_locale` / `_original_post` meta exists (overridable).
	 *
	 * @return bool
	 */
	protected function has_bogo_meta() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$found = $wpdb->get_var(
			"SELECT 1 FROM {$wpdb->postmeta} WHERE meta_key IN ('_locale','_original_post') LIMIT 1"
		);

		return null !== $found;
	}

	/**
	 * Distinct `_locale` values on the site (overridable for tests).
	 *
	 * @return array<int,string>
	 */
	protected function fetch_distinct_locales() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$locales = $wpdb->get_col(
			"SELECT DISTINCT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_locale' AND meta_value <> ''"
		);

		return is_array( $locales ) ? $locales : array();
	}

	/**
	 * Bogo's default locale (overridable for tests).
	 *
	 * @return string
	 */
	protected function default_locale() {
		$option = get_option( 'bogo' );
		if ( is_array( $option ) && isset( $option['default_locale'] ) && '' !== (string) $option['default_locale'] ) {
			return (string) $option['default_locale'];
		}

		return (string) get_locale();
	}

	/**
	 * Localised posts with their `_locale` and `_original_post` meta (overridable).
	 *
	 * Each row: `post_id`, `post_type`, `locale`, `original_post`.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	protected function fetch_member_rows() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			"SELECT p.ID AS post_id, p.post_type,
				MAX( CASE WHEN pm.meta_key = '_locale' THEN pm.meta_value END ) AS locale,
				MAX( CASE WHEN pm.meta_key = '_original_post' THEN pm.meta_value END ) AS original_post
			FROM {$wpdb->posts} AS p
			INNER JOIN {$wpdb->postmeta} AS pm ON p.ID = pm.post_id
				AND pm.meta_key IN ( '_locale', '_original_post' )
			WHERE p.post_status <> 'auto-draft'
				AND p.post_type NOT IN ( 'revision', 'nav_menu_item', 'custom_css', 'customize_changeset', 'oembed_cache', 'user_request', 'wp_block' )
			GROUP BY p.ID, p.post_type",
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}
}
