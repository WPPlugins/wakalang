<?php
/**
 * Small output helper for the WakaLang WP-CLI commands.
 *
 * @package WakaLang
 */

namespace WakaLang\Cli;

use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Renders command output as either `json` or simple `key=value` lines.
 *
 * Deliberately avoids `WP_CLI\Utils\format_items` so the commands depend only on
 * the `WP_CLI` class (one symbol to stub for analysis and to fake in tests).
 */
class CliOutput {

	/**
	 * Render a list of rows.
	 *
	 * @param string                         $format `json` or `table` (default).
	 * @param array<int,array<string,mixed>> $rows   Rows to render.
	 * @return void
	 */
	public static function rows( $format, array $rows ) {
		if ( 'json' === $format ) {
			WP_CLI::line( (string) wp_json_encode( array_values( $rows ) ) );

			return;
		}

		if ( empty( $rows ) ) {
			WP_CLI::line( '(none)' );

			return;
		}

		foreach ( $rows as $row ) {
			$parts = array();
			foreach ( $row as $key => $value ) {
				$parts[] = $key . '=' . self::scalar( $value );
			}
			WP_CLI::line( implode( '  ', $parts ) );
		}
	}

	/**
	 * Render a single associative map.
	 *
	 * @param string              $format `json` or `table` (default).
	 * @param array<string,mixed> $map    Map to render.
	 * @return void
	 */
	public static function map( $format, array $map ) {
		if ( 'json' === $format ) {
			WP_CLI::line( (string) wp_json_encode( $map ) );

			return;
		}

		foreach ( $map as $key => $value ) {
			WP_CLI::line( $key . '=' . self::scalar( $value ) );
		}
	}

	/**
	 * Stringify a scalar for `key=value` output (booleans as true/false).
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function scalar( $value ) {
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}

		return is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value );
	}
}
