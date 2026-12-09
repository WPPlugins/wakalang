<?php
/**
 * Imports WPML String Translation values for the site title and tagline.
 *
 * @package WakaLang
 */

namespace WakaLang\Migration;

use WakaLang\Infrastructure\StringTranslations;
use WakaLang\Language\LanguageRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Copies the per-language site title ("Blog Title") and tagline ("Tagline")
 * that WPML String Translation keeps in `icl_strings` / `icl_string_translations`
 * (context `WP`) into WakaLang's `wakalang_string_translations` store
 * (PRODUCT_SPEC §4.1, Issue #709), so a WPML cutover does not need the
 * String translations panel re-typed by hand.
 *
 * Safety rules: read-only unless `$execute` is true; only registered, non-default
 * languages are written; a value already present in the store is never
 * overwritten (reported as `kept`); only completed WPML translations count.
 * Local reads and one option write only — no external communication.
 */
class WpmlStringImporter {

	/**
	 * WPML (context `WP`) string name => WakaLang store field.
	 */
	const FIELD_MAP = array(
		'Blog Title' => 'blogname',
		'Tagline'    => 'blogdescription',
	);

	/**
	 * WPML translation status meaning "complete".
	 */
	const STATUS_COMPLETE = 10;

	/**
	 * WordPress database access.
	 *
	 * @var \wpdb
	 */
	private $wpdb;

	/**
	 * Per-language string store.
	 *
	 * @var StringTranslations
	 */
	private $store;

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $languages;

	/**
	 * Constructor.
	 *
	 * @param \wpdb              $wpdb      WordPress database access.
	 * @param StringTranslations $store     Per-language string store.
	 * @param LanguageRepository $languages Language registry.
	 */
	public function __construct( \wpdb $wpdb, StringTranslations $store, LanguageRepository $languages ) {
		$this->wpdb      = $wpdb;
		$this->store     = $store;
		$this->languages = $languages;
	}

	/**
	 * Whether WPML's string tables are present.
	 *
	 * @return bool
	 */
	public function is_available() {
		return $this->table_exists( $this->wpdb->prefix . 'icl_strings' )
			&& $this->table_exists( $this->wpdb->prefix . 'icl_string_translations' );
	}

	/**
	 * Plan (and optionally apply) the import.
	 *
	 * @param bool $execute True to write; false for a read-only preview.
	 * @return array{
	 *     available:bool,
	 *     executed:bool,
	 *     imported:array<int,array{language:string,field:string,value:string}>,
	 *     kept:array<int,array{language:string,field:string}>,
	 *     skipped:array<int,array{language:string,field:string,reason:string}>
	 * }
	 */
	public function import( $execute = false ) {
		$report = array(
			'available' => $this->is_available(),
			'executed'  => false,
			'imported'  => array(),
			'kept'      => array(),
			'skipped'   => array(),
		);

		if ( ! $report['available'] ) {
			return $report;
		}

		$default = $this->languages->default_code();
		$allowed = array();
		foreach ( $this->languages->all() as $language ) {
			if ( $language->is_enabled() && $language->code() !== $default ) {
				$allowed[ $language->code() ] = true;
			}
		}

		$current = $this->store->get_all();
		$next    = $current;

		foreach ( $this->fetch_rows() as $row ) {
			$row   = (array) $row;
			$name  = isset( $row['name'] ) ? (string) $row['name'] : '';
			$lang  = isset( $row['language'] ) ? (string) $row['language'] : '';
			$value = isset( $row['value'] ) ? trim( (string) $row['value'] ) : '';

			if ( ! isset( self::FIELD_MAP[ $name ] ) || '' === $lang || '' === $value ) {
				continue;
			}

			$field = self::FIELD_MAP[ $name ];

			if ( $lang === $default ) {
				// The default language keeps the WordPress original.
				continue;
			}

			if ( ! isset( $allowed[ $lang ] ) ) {
				$report['skipped'][] = array(
					'language' => $lang,
					'field'    => $field,
					'reason'   => 'unknown_language',
				);
				continue;
			}

			if ( isset( $next[ $lang ][ $field ] ) && '' !== (string) $next[ $lang ][ $field ] ) {
				$report['kept'][] = array(
					'language' => $lang,
					'field'    => $field,
				);
				continue;
			}

			$next[ $lang ][ $field ] = $value;
			$report['imported'][]    = array(
				'language' => $lang,
				'field'    => $field,
				'value'    => $value,
			);
		}

		if ( $execute && ! empty( $report['imported'] ) ) {
			$this->store->update( $next, array_keys( $allowed ) );
			$report['executed'] = true;
		}

		return $report;
	}

	/**
	 * Completed WPML translations plus each string's own source-language value
	 * (overridable for tests).
	 *
	 * @return array<int,array<string,mixed>> Rows with name, language, value.
	 */
	protected function fetch_rows() {
		$strings      = $this->wpdb->prefix . 'icl_strings';
		$translations = $this->wpdb->prefix . 'icl_string_translations';
		$names        = array_map( 'esc_sql', array_keys( self::FIELD_MAP ) );
		$name_list    = "'" . implode( "','", $names ) . "'"; // Constant names, escaped above.
		$status       = (int) self::STATUS_COMPLETE;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- foreign WPML tables; names are trusted constants/prefix, one-off migration read.
		$rows = $this->wpdb->get_results(
			"SELECT s.name AS name, t.language AS language, t.value AS value
			 FROM {$strings} AS s
			 INNER JOIN {$translations} AS t ON t.string_id = s.id
			 WHERE s.context = 'WP' AND s.name IN ({$name_list}) AND t.status = {$status}
			 UNION ALL
			 SELECT s2.name AS name, s2.language AS language, s2.value AS value
			 FROM {$strings} AS s2
			 WHERE s2.context = 'WP' AND s2.name IN ({$name_list})",
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return $rows;
	}

	/**
	 * Whether a database table exists (overridable for tests).
	 *
	 * @param string $table Fully-prefixed table name.
	 * @return bool
	 */
	protected function table_exists( $table ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- schema probe for an optional foreign table.
		$found = $this->wpdb->get_var( $this->wpdb->prepare( 'SHOW TABLES LIKE %s', (string) $table ) );

		return (string) $found === (string) $table;
	}
}
