<?php
/**
 * `wp wakalang doctor` command.
 *
 * @package WakaLang
 */

namespace WakaLang\Cli;

use WakaLang\Diagnostics\HealthReport;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Prints the multilingual health audit (config CLI, Free).
 *
 * Shares {@see HealthReport} with the `wakalang/diagnose` ability so the CLI and
 * the agent surface report identical facts.
 */
class DiagnosticsCommand {

	/**
	 * Health-fact generator.
	 *
	 * @var HealthReport
	 */
	private $health;

	/**
	 * Constructor.
	 *
	 * @param HealthReport $health Health-fact generator.
	 */
	public function __construct( HealthReport $health ) {
		$this->health = $health;
	}

	/**
	 * Print untranslated coverage, orphaned links and the default language.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format. Accepts `table` (default) or `json`.
	 *
	 * @param array<int,string>    $args       Positional args (unused).
	 * @param array<string,string> $assoc_args Associative args.
	 * @return void
	 */
	public function run( $args, $assoc_args ) {
		unset( $args );

		$data = $this->health->generate();

		if ( isset( $assoc_args['format'] ) && 'json' === $assoc_args['format'] ) {
			WP_CLI::line( (string) wp_json_encode( $data ) );

			return;
		}

		WP_CLI::line( sprintf( 'Default language: %s', $data['default_language'] ) );
		WP_CLI::line( sprintf( 'Enabled languages: %d', $data['enabled_languages'] ) );

		foreach ( $data['coverage'] as $row ) {
			WP_CLI::line( sprintf( 'Untranslated [%s]: %d', $row['language'], $row['untranslated'] ) );
		}

		WP_CLI::line( sprintf( 'Translation links: %d total, %d orphaned', $data['links']['total'], $data['links']['orphaned'] ) );
	}
}
