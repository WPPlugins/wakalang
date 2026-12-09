<?php
/**
 * Imports WPML "admin texts" (translated theme/plugin option strings).
 *
 * @package WakaLang
 */

namespace WakaLang\Migration;

use WakaLang\Infrastructure\OptionTranslations;
use WakaLang\Language\LanguageRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Copies completed WPML String Translation values of strings registered as
 * admin texts (`icl_strings.context` = `admin_texts_*`) into
 * {@see OptionTranslations}, so options such as the VK ExUnit mobile navigation
 * labels keep their per-language text after a WPML cutover (PRODUCT_SPEC §2.6
 * migration exception).
 *
 * WPML names an admin-text string after the option and the key path inside it:
 * `option` for a scalar option, `[option]key` for a first-level key and
 * `[option][k1]k2` for deeper keys. {@see parse_name()} turns that into an option
 * name plus path.
 *
 * Safety rules mirror {@see WpmlStringImporter}: read-only unless `$execute`;
 * only registered, enabled, non-default languages are written; a value already
 * stored is never overwritten (`kept`); reserved options are skipped. Local
 * reads and one option write only — no external communication.
 */
class WpmlAdminTextImporter {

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
	 * Option translation store.
	 *
	 * @var OptionTranslations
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
	 * @param OptionTranslations $store     Option translation store.
	 * @param LanguageRepository $languages Language registry.
	 */
	public function __construct( \wpdb $wpdb, OptionTranslations $store, LanguageRepository $languages ) {
		$this->wpdb      = $wpdb;
		$this->store     = $store;
		$this->languages = $languages;
	}

	/**
	 * Split a WPML admin-text string name into option name and key path.
	 *
	 * @param string $name WPML string name.
	 * @return array{option:string,path:array<int,string>}|null Null when malformed.
	 */
	public static function parse_name( $name ) {
		$name = (string) $name;

		if ( '' === $name ) {
			return null;
		}

		if ( '[' !== $name[0] ) {
			return array(
				'option' => $name,
				'path'   => array(),
			);
		}

		if ( ! preg_match( '/^((?:\[[^\[\]]+\])+)([^\[\]]+)$/', $name, $matches ) ) {
			return null;
		}

		preg_match_all( '/\[([^\[\]]+)\]/', $matches[1], $segments );
		$segments = $segments[1];
		$option   = array_shift( $segments );
		$path     = $segments;
		$path[]   = $matches[2];

		return array(
			'option' => (string) $option,
			'path'   => array_map( 'strval', $path ),
		);
	}

	/**
	 * Plan (and optionally apply) the import.
	 *
	 * @param bool $execute True to write; false for a read-only preview.
	 * @return array{
	 *     executed:bool,
	 *     imported:array<int,array{language:string,option:string,path:string,value:string}>,
	 *     kept:array<int,array{language:string,option:string,path:string}>,
	 *     skipped:array<int,array{language:string,option:string,path:string,reason:string}>
	 * }
	 */
	public function import( $execute = false ) {
		$report = array(
			'executed' => false,
			'imported' => array(),
			'kept'     => array(),
			'skipped'  => array(),
		);

		$default = $this->languages->default_code();
		$allowed = array();
		foreach ( $this->languages->all() as $language ) {
			if ( $language->is_enabled() && $language->code() !== $default ) {
				$allowed[ $language->code() ] = true;
			}
		}

		$next = $this->store->get_all();

		foreach ( $this->fetch_rows() as $row ) {
			$row   = (array) $row;
			$name  = isset( $row['name'] ) ? (string) $row['name'] : '';
			$lang  = isset( $row['language'] ) ? (string) $row['language'] : '';
			$value = isset( $row['value'] ) ? trim( (string) $row['value'] ) : '';

			if ( '' === $lang || '' === $value || $lang === $default ) {
				continue;
			}

			$parsed = self::parse_name( $name );
			$option = null === $parsed ? '' : $parsed['option'];
			$path   = null === $parsed ? array() : $parsed['path'];
			$label  = null === $parsed ? $name : self::path_label( $path );

			$reason = null;
			if ( null === $parsed ) {
				$reason = 'invalid_name';
			} elseif ( ! OptionTranslations::is_allowed_option( $option ) ) {
				$reason = 'reserved_option';
			} elseif ( ! isset( $allowed[ $lang ] ) ) {
				$reason = 'unknown_language';
			}

			if ( null !== $reason ) {
				$report['skipped'][] = array(
					'language' => $lang,
					'option'   => $option,
					'path'     => $label,
					'reason'   => $reason,
				);
				continue;
			}

			if ( OptionTranslations::has_entry( $next, $lang, $option, $path ) ) {
				$report['kept'][] = array(
					'language' => $lang,
					'option'   => $option,
					'path'     => $label,
				);
				continue;
			}

			$next[ $lang ][ $option ][] = array(
				'path'  => $path,
				'value' => $value,
			);
			$report['imported'][]       = array(
				'language' => $lang,
				'option'   => $option,
				'path'     => $label,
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
	 * Human-readable key path (`a > b`), empty for a scalar option.
	 *
	 * @param array<int,string> $path Key path.
	 * @return string
	 */
	private static function path_label( array $path ) {
		return implode( ' > ', $path );
	}

	/**
	 * Completed translations of admin-text strings (overridable for tests).
	 *
	 * @return array<int,array<string,mixed>> Rows with name, language, value.
	 */
	protected function fetch_rows() {
		$strings      = $this->wpdb->prefix . 'icl_strings';
		$translations = $this->wpdb->prefix . 'icl_string_translations';
		$status       = (int) self::STATUS_COMPLETE;
		$like         = $this->wpdb->esc_like( 'admin_texts_' ) . '%';

		// Table names go through the %i identifier placeholder (WP 6.2+, below
		// the 6.4 floor), so the whole statement stays a prepared literal.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- foreign WPML tables; one-off migration read; the sniff does not see $this->wpdb->prepare().
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				'SELECT s.name AS name, t.language AS language, t.value AS value
				 FROM %i AS s
				 INNER JOIN %i AS t ON t.string_id = s.id
				 WHERE s.context LIKE %s AND t.status = %d
				 ORDER BY s.id ASC, t.language ASC',
				$strings,
				$translations,
				$like,
				$status
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared

		return is_array( $rows ) ? $rows : array();
	}
}
