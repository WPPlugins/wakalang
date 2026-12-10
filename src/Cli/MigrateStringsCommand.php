<?php
/**
 * `wp wakalang migrate-strings` command.
 *
 * @package WakaLang
 */

namespace WakaLang\Cli;

use WakaLang\Migration\WpmlAdminTextImporter;
use WakaLang\Migration\WpmlStringImporter;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Imports WPML String Translation values (site title, tagline) into WakaLang's
 * per-language string store, and WPML admin texts (translated theme/plugin
 * option strings) into the option translation store. Thin wrapper over
 * {@see WpmlStringImporter} and {@see WpmlAdminTextImporter};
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
	 * Admin-text importer (null keeps the title/tagline-only behaviour).
	 *
	 * @var WpmlAdminTextImporter|null
	 */
	private $admin_texts;

	/**
	 * Constructor.
	 *
	 * @param WpmlStringImporter         $importer    WPML string importer.
	 * @param WpmlAdminTextImporter|null $admin_texts WPML admin-text importer.
	 */
	public function __construct( WpmlStringImporter $importer, $admin_texts = null ) {
		$this->importer    = $importer;
		$this->admin_texts = $admin_texts instanceof WpmlAdminTextImporter ? $admin_texts : null;
	}

	/**
	 * Import WPML site title, tagline and admin-text (option string) translations.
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
	 * : Output format. Accepts `table` (default) or `json`. With `json`, STDOUT carries only the JSON document; the dry-run notice and the completion summary go to STDERR.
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

		$admin = null !== $this->admin_texts ? $this->admin_texts->import( $execute ) : null;

		$format = isset( $assoc_args['format'] ) && 'json' === $assoc_args['format'] ? 'json' : 'table';
		if ( 'json' === $format ) {
			if ( null !== $admin ) {
				$report['admin_texts'] = $admin;
			}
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

			if ( null !== $admin ) {
				WP_CLI::line( __( 'Admin texts (theme/plugin option strings):', 'wakalang' ) );
				CliOutput::map(
					'table',
					array(
						'imported' => count( $admin['imported'] ),
						'kept'     => count( $admin['kept'] ),
						'skipped'  => count( $admin['skipped'] ),
					)
				);
				CliOutput::rows( 'table', self::admin_rows( $admin ) );
			}
		}

		// `json` STDOUT carries the payload only, so the human-facing notices
		// go to STDERR there (W18).
		if ( $execute ) {
			CliOutput::completed(
				$format,
				sprintf(
					/* translators: %d: imported value count. */
					__( 'Imported %d string translation value(s).', 'wakalang' ),
					count( $report['imported'] ) + ( null !== $admin ? count( $admin['imported'] ) : 0 )
				)
			);
		} else {
			CliOutput::status( $format, __( 'Dry run: nothing was written. Re-run with --execute to import.', 'wakalang' ) );
		}
	}

	/**
	 * One listing row per admin-text item, with its outcome.
	 *
	 * @param array<string,mixed> $admin Admin-text report.
	 * @return array<int,array<string,string>>
	 */
	private static function admin_rows( array $admin ) {
		$rows = array();

		foreach ( array( 'imported', 'kept', 'skipped' ) as $status ) {
			foreach ( $admin[ $status ] as $item ) {
				$rows[] = array(
					'status'   => isset( $item['reason'] ) ? $status . ':' . $item['reason'] : $status,
					'language' => (string) $item['language'],
					'option'   => (string) $item['option'],
					'path'     => (string) $item['path'],
				);
			}
		}

		return $rows;
	}
}
