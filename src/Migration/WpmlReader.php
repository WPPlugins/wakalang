<?php
/**
 * Reads WPML's languages and translation groups for migration.
 *
 * @package WakaLang
 */

namespace WakaLang\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * A {@see MigrationSource} backed by WPML's data model:
 *
 * - Languages live in `{$prefix}icl_languages` (code, default locale, English
 *   name); native names in `{$prefix}icl_languages_translations`. The default
 *   language code is in the `icl_sitepress_settings` option.
 * - Translation relationships live in `{$prefix}icl_translations`: rows sharing a
 *   `trid` form one group, each row carrying an `element_type`
 *   (`post_<type>` / `tax_<taxonomy>`), `element_id` and `language_code`.
 *
 * Everything is read locally — no external communication. WPML's schema is
 * version-dependent, so reads degrade safely: when the `icl_translations` table
 * is absent {@see is_available()} is false and the importer never registers a
 * WPML surface. The reads live in overridable `fetch_*` seams so the
 * normalisation can be unit-tested without a database.
 */
class WpmlReader implements MigrationSource {

	/**
	 * WordPress database access.
	 *
	 * @var \wpdb
	 */
	private $wpdb;

	/**
	 * Constructor.
	 *
	 * @param \wpdb $wpdb WordPress database access.
	 */
	public function __construct( \wpdb $wpdb ) {
		$this->wpdb = $wpdb;
	}

	/**
	 * {@inheritDoc}
	 */
	public function id() {
		return 'wpml';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label() {
		return 'WPML';
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_available() {
		return $this->table_exists( $this->wpdb->prefix . 'icl_translations' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function languages() {
		$default   = $this->default_language_code();
		$languages = array();

		foreach ( $this->fetch_language_rows() as $row ) {
			$row  = (array) $row;
			$code = isset( $row['code'] ) ? (string) $row['code'] : '';
			if ( '' === $code ) {
				continue;
			}

			$english = isset( $row['english_name'] ) ? (string) $row['english_name'] : $code;
			$native  = isset( $row['native_name'] ) && '' !== (string) $row['native_name']
				? (string) $row['native_name']
				: $english;

			$languages[] = array(
				'code'        => $code,
				'locale'      => isset( $row['default_locale'] ) ? (string) $row['default_locale'] : '',
				'name'        => $english,
				'native_name' => $native,
				'url_prefix'  => $code,
				'is_default'  => ( '' !== $default && $code === $default ),
			);
		}

		return $languages;
	}

	/**
	 * {@inheritDoc}
	 */
	public function relationships() {
		$by_trid = array();

		foreach ( $this->fetch_translation_rows() as $row ) {
			$row  = (array) $row;
			$trid = isset( $row['trid'] ) ? (string) $row['trid'] : '';
			if ( '' === $trid ) {
				continue;
			}

			list( $object_type, $object_subtype ) = self::map_element_type(
				isset( $row['element_type'] ) ? (string) $row['element_type'] : ''
			);

			$by_trid[ $trid ][] = array(
				'object_type'          => $object_type,
				'object_subtype'       => $object_subtype,
				'object_id'            => isset( $row['element_id'] ) ? (int) $row['element_id'] : 0,
				'language_code'        => isset( $row['language_code'] ) ? (string) $row['language_code'] : '',
				'source_language_code' => isset( $row['source_language_code'] ) ? (string) $row['source_language_code'] : '',
			);
		}

		return array_values( $by_trid );
	}

	/**
	 * Map a WPML element type to a WakaLang [object_type, object_subtype] pair.
	 *
	 * `post_<type>` becomes `['post', '<type>']` and `tax_<taxonomy>` becomes
	 * `['term', '<taxonomy>']`. Anything else (packages, comments, …) maps to
	 * `['', '']` so the importer counts it as unsupported.
	 *
	 * @param string $element_type WPML element type.
	 * @return array{0:string,1:string}
	 */
	public static function map_element_type( $element_type ) {
		$element_type = (string) $element_type;

		if ( 0 === strpos( $element_type, 'post_' ) ) {
			return array( 'post', substr( $element_type, strlen( 'post_' ) ) );
		}

		if ( 0 === strpos( $element_type, 'tax_' ) ) {
			return array( 'term', substr( $element_type, strlen( 'tax_' ) ) );
		}

		return array( '', '' );
	}

	/**
	 * Whether a database table exists (overridable for tests).
	 *
	 * @param string $table Fully-prefixed table name.
	 * @return bool
	 */
	protected function table_exists( $table ) {
		$table = (string) $table;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- schema probe for an optional foreign table.
		$found = $this->wpdb->get_var( $this->wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );

		if ( (string) $found === $table ) {
			return true;
		}

		// Some integration DB setups can leave SHOW TABLES visibility inconsistent
		// across test transactions. DESCRIBE is still a local schema probe and
		// reliably fails with an empty result for an absent optional table.
		$this->wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- schema probe for an optional foreign table; table name is prefix-derived.
		$columns = $this->wpdb->get_results( "DESCRIBE {$table}", ARRAY_A );
		$this->wpdb->suppress_errors( false );

		return is_array( $columns ) && ! empty( $columns );
	}

	/**
	 * The WPML language rows (overridable for tests).
	 *
	 * @return array<int,array<string,mixed>>
	 */
	protected function fetch_language_rows() {
		$languages    = $this->wpdb->prefix . 'icl_languages';
		$translations = $this->wpdb->prefix . 'icl_languages_translations';

		if ( $this->table_exists( $translations ) ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- foreign WPML tables; names are trusted, one-off migration read.
			$rows = $this->wpdb->get_results(
				"SELECT l.code AS code, l.default_locale AS default_locale, l.english_name AS english_name, t.name AS native_name
				 FROM {$languages} AS l
				 LEFT JOIN {$translations} AS t ON t.language_code = l.code AND t.display_language_code = l.code
				 WHERE l.active = 1",
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			return is_array( $rows ) ? $rows : array();
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- foreign WPML table; name is trusted, one-off migration read.
		$rows = $this->wpdb->get_results(
			"SELECT l.code AS code, l.default_locale AS default_locale, l.english_name AS english_name, '' AS native_name
			 FROM {$languages} AS l
			 WHERE l.active = 1",
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * The default language code from icl_sitepress_settings (overridable).
	 *
	 * @return string
	 */
	protected function default_language_code() {
		$settings = get_option( 'icl_sitepress_settings' );

		return is_array( $settings ) && isset( $settings['default_language'] ) ? (string) $settings['default_language'] : '';
	}

	/**
	 * The WPML translation rows (overridable for tests).
	 *
	 * @return array<int,array<string,mixed>>
	 */
	protected function fetch_translation_rows() {
		$table = $this->wpdb->prefix . 'icl_translations';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- foreign WPML table; name is trusted, one-off migration read.
		$rows = $this->wpdb->get_results(
			"SELECT element_type, element_id, trid, language_code, source_language_code
			 FROM {$table}
			 WHERE element_id IS NOT NULL
			 ORDER BY trid ASC",
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return is_array( $rows ) ? $rows : array();
	}
}
