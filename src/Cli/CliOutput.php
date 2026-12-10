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
	 * Whether `$format` is a machine-readable format whose STDOUT must hold the
	 * payload only (`json` / `csv`), so it can be redirected to a file intact.
	 *
	 * @param string $format Output format.
	 * @return bool
	 */
	public static function is_machine_format( $format ) {
		return in_array( (string) $format, array( 'json', 'csv' ), true );
	}

	/**
	 * Print a human-facing status message (a dry-run notice, a completion
	 * summary) without polluting a machine-readable payload.
	 *
	 * `table` keeps the message on STDOUT via `WP_CLI::line()`. For `json` /
	 * `csv` it goes through `WP_CLI::warning()`, the only WP-CLI output API that
	 * writes to STDERR, so `--format=csv > redirects.csv` stays a valid CSV.
	 *
	 * @param string $format  Output format.
	 * @param string $message Message.
	 * @return void
	 */
	public static function status( $format, $message ) {
		if ( self::is_machine_format( $format ) ) {
			WP_CLI::warning( $message );

			return;
		}

		WP_CLI::line( $message );
	}

	/**
	 * Print a completion summary: `WP_CLI::success()` for `table`, and for
	 * `json` / `csv` the STDERR route of {@see self::status()}, so a redirected
	 * payload does not end in a `Success:` line.
	 *
	 * @param string $format  Output format.
	 * @param string $message Message.
	 * @return void
	 */
	public static function completed( $format, $message ) {
		if ( self::is_machine_format( $format ) ) {
			self::status( $format, $message );

			return;
		}

		WP_CLI::success( $message );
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
