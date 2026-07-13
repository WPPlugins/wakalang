<?php
/**
 * `wp wakalang doctor` command.
 *
 * @package WakaLang
 */

namespace WakaLang\Cli;

use WakaLang\Diagnostics\Finding;
use WakaLang\Diagnostics\HealthReport;
use WakaLang\Diagnostics\MultilingualDoctor;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Prints the multilingual health audit (config CLI, Free).
 *
 * Shares {@see HealthReport} (facts) and {@see MultilingualDoctor} (severity /
 * evidence / fix findings) with the `wakalang/diagnose` ability and the Tools
 * screen / Site Health, so every surface reports identical results (issue #286).
 */
class DiagnosticsCommand {

	/**
	 * Health-fact generator.
	 *
	 * @var HealthReport
	 */
	private $health;

	/**
	 * Multilingual doctor rule engine.
	 *
	 * @var MultilingualDoctor
	 */
	private $doctor;

	/**
	 * Constructor.
	 *
	 * @param HealthReport       $health Health-fact generator.
	 * @param MultilingualDoctor $doctor Multilingual doctor rule engine.
	 */
	public function __construct( HealthReport $health, MultilingualDoctor $doctor ) {
		$this->health = $health;
		$this->doctor = $doctor;
	}

	/**
	 * Print untranslated coverage, orphaned links, the default language and the
	 * Multilingual Doctor findings.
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

		$data             = $this->health->generate();
		$data['findings'] = $this->doctor->to_array();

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

		foreach ( $data['static_front_page']['missing'] as $row ) {
			WP_CLI::line( sprintf( 'Static front page missing translation [%s]: %s', $row['language'], $row['role'] ) );
		}

		$summary = $this->doctor->summary();
		WP_CLI::line( sprintf( 'Diagnostics: %d critical, %d recommended, %d passed', $summary['critical'], $summary['recommended'], $summary['good'] ) );

		foreach ( $data['findings'] as $finding ) {
			if ( Finding::GOOD === $finding['severity'] ) {
				continue;
			}

			WP_CLI::line( sprintf( '[%s] %s: %s', strtoupper( $finding['severity'] ), $finding['check_label'], $finding['message'] ) );
		}
	}
}
