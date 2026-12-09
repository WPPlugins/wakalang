<?php
/**
 * `wp wakalang migrate-strings` command.
 *
 * @package WakaLang
 */

namespace WakaLang\Cli;

use WakaLang\Migration\WpmlStringImporter;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Imports WPML String Translation values (site title, tagline) into WakaLang's
 * per-language string store. Thin wrapper over {@see WpmlStringImporter};
 * previews by default, writes only with `--execute`, never overwrites a value
 * already set in WakaLang. Local reads/writes only.
 */
class MigrateStringsCommand {

	/**
	 * Importer.
	 *
	 * @var WpmlStringImporter
	 */
	private $importer;

	/**
	 * Constructor.
	 *
	 * @param WpmlStringImporter $importer WPML string importer.
	 */
	public function __construct( WpmlStringImporter $importer ) {
		$this->importer = $importer;
	}

	/**
	 * Import WPML site title and tagline translations.
	 *
	 * ## OPTIONS
	 *
	 * <source>
	 * : The plugin to import from. Only `wpml` is supported.
	 *
	 * [--execute]
	 * : Write the values. Without this flag the command only previews.
	 *
	 * [--format=<format>]
	 * : Output format. Accepts `table` (default) or `json`.
	 *
	 * @param array<int,string>    $args       Positional args (the source).
	 * @param array<string,string> $assoc_args Associative args.
	 * @return void
	 */
	public function run( $args, $assoc_args ) {
		$source = isset( $args[0] ) ? (string) $args[0] : '';
		if ( 'wpml' !== $source ) {
			WP_CLI::error( __( 'Unsupported source. Only "wpml" is supported.', 'wakalang' ) );
		}

		$execute = isset( $assoc_args['execute'] );
		$report  = $this->importer->import( $execute );

		if ( ! $report['available'] ) {
			WP_CLI::error( __( 'WPML string translation tables were not found.', 'wakalang' ) );
		}

		if ( isset( $assoc_args['format'] ) && 'json' === $assoc_args['format'] ) {
			WP_CLI::line( (string) wp_json_encode( $report ) );
		} else {
			CliOutput::map(
				'table',
				array(
					'imported' => count( $report['imported'] ),
					'kept'     => count( $report['kept'] ),
					'skipped'  => count( $report['skipped'] ),
				)
			);
		}

		if ( $execute ) {
			WP_CLI::success(
				sprintf(
					/* translators: %d: imported value count. */
					__( 'Imported %d string translation value(s).', 'wakalang' ),
					count( $report['imported'] )
				)
			);
		} else {
			WP_CLI::line( __( 'Dry run: nothing was written. Re-run with --execute to import.', 'wakalang' ) );
		}
	}
}
