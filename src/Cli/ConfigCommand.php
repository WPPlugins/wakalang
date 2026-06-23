<?php
/**
 * `wp wakalang config` commands.
 *
 * @package WakaLang
 */

namespace WakaLang\Cli;

use WakaLang\Infrastructure\SettingsTransfer;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Exports and imports the WakaLang configuration (settings + language registry).
 *
 * Thin wrapper over {@see SettingsTransfer}, shared with the config-transfer
 * abilities. Export is allow-listed, so the JSON never carries foreign keys.
 */
class ConfigCommand {

	/**
	 * Settings/languages transfer service.
	 *
	 * @var SettingsTransfer
	 */
	private $transfer;

	/**
	 * Constructor.
	 *
	 * @param SettingsTransfer $transfer Settings/languages transfer service.
	 */
	public function __construct( SettingsTransfer $transfer ) {
		$this->transfer = $transfer;
	}

	/**
	 * Export the configuration as JSON.
	 *
	 * ## OPTIONS
	 *
	 * [--file=<path>]
	 * : Write to this file instead of standard output.
	 *
	 * @param array<int,string>    $args       Positional args (unused).
	 * @param array<string,string> $assoc_args Associative args.
	 * @return void
	 */
	public function export( $args, $assoc_args ) {
		unset( $args );

		$json = $this->transfer->export_json();

		if ( isset( $assoc_args['file'] ) && '' !== $assoc_args['file'] ) {
			$path = (string) $assoc_args['file'];

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- CLI-only export to an operator-specified path.
			if ( false === file_put_contents( $path, $json ) ) {
				WP_CLI::error( sprintf( 'Could not write to "%s".', $path ) );
			}

			WP_CLI::success( sprintf( 'Wrote configuration to %s.', $path ) );
			return;
		}

		WP_CLI::line( $json );
	}

	/**
	 * Import the configuration from a JSON file.
	 *
	 * ## OPTIONS
	 *
	 * --file=<path>
	 * : Read the configuration JSON from this file.
	 *
	 * @param array<int,string>    $args       Positional args (unused).
	 * @param array<string,string> $assoc_args Associative args.
	 * @return void
	 */
	public function import( $args, $assoc_args ) {
		unset( $args );

		$path = isset( $assoc_args['file'] ) ? (string) $assoc_args['file'] : '';
		if ( '' === $path || ! is_readable( $path ) ) {
			WP_CLI::error( sprintf( 'Cannot read configuration file "%s".', $path ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- CLI-only import from an operator-specified path.
		$json = file_get_contents( $path );

		if ( ! $this->transfer->import_json( (string) $json ) ) {
			WP_CLI::error( 'The file was not a valid WakaLang configuration export.' );
		}

		WP_CLI::success( 'Imported WakaLang configuration.' );
	}
}
