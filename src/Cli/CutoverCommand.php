<?php
/**
 * `wp wakalang cutover` / `wp wakalang cutover-restore` commands.
 *
 * @package WakaLang
 */

namespace WakaLang\Cli;

use WakaLang\Migration\CutoverGuard;
use WakaLang\Migration\MigrationSource;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Runs the Migration Cutover Guard (Issue #285) from the command line. Thin
 * wrapper over {@see CutoverGuard}, shared with the Tools admin screen so both
 * surfaces report the identical plan. Defaults to a read-only preflight;
 * `--execute` performs the cutover (writes translation links, and language
 * rows for a source that has any, after taking a settings/language backup).
 * All reads/writes are local — no external communication.
 */
class CutoverCommand {

	/**
	 * Cutover guard.
	 *
	 * @var CutoverGuard
	 */
	private $guard;

	/**
	 * Migration sources keyed by id.
	 *
	 * @var array<string,MigrationSource>
	 */
	private $sources;

	/**
	 * Constructor.
	 *
	 * @param CutoverGuard               $guard   Cutover guard.
	 * @param array<int,MigrationSource> $sources Candidate migration sources.
	 */
	public function __construct( CutoverGuard $guard, array $sources ) {
		$this->guard   = $guard;
		$this->sources = array();
		foreach ( $sources as $source ) {
			$this->sources[ $source->id() ] = $source;
		}
	}

	/**
	 * Preview, or perform, a safe cutover from another plugin.
	 *
	 * ## OPTIONS
	 *
	 * <source>
	 * : The plugin to cut over from. Accepts `polylang`, `wpml`, or `bogo`.
	 *
	 * [--execute]
	 * : Perform the cutover. Without this flag the command only previews it.
	 *
	 * [--no-languages]
	 * : Do not register the source plugin's languages (import relationships only). Links to languages that are not already registered are reported as `unknown_language` and skipped.
	 *
	 * [--languages]
	 * : Register the source plugin's languages (default). WP-CLI reads `--no-languages` as `--languages=false`, so this flag has to be declared for the negation to be accepted.
	 *
	 * [--skip-url-mode]
	 * : Keep WakaLang's URL mode as it is instead of carrying over the source's URL format (see `wp wakalang migrate`).
	 *
	 * [--skip-translation-redirect]
	 * : Keep the redirect status for language-prefixed old slugs as it is. By default a source with language-prefixed URLs (WPML) switches it to a permanent 301 so search engines move ranking to the translated slug.
	 *
	 * [--skip-language-order]
	 * : Keep the order of WakaLang's languages as it is instead of applying the source's language order (see `wp wakalang migrate`).
	 *
	 * [--skip-switcher]
	 * : Do not keep the source's language switcher look (see `wp wakalang migrate`).
	 *
	 * [--limit=<n>]
	 * : Maximum translation links to import in this run.
	 *
	 * [--format=<format>]
	 * : Output format. Accepts `table` (default), `json`, or `csv` (the 301 redirect list only). With `json` / `csv`, STDOUT carries only that payload; the dry-run notice and the completion summary go to STDERR.
	 *
	 * @param array<int,string>    $args       Positional args (the source).
	 * @param array<string,string> $assoc_args Associative args.
	 * @return void
	 */
	public function run( $args, $assoc_args ) {
		$id     = isset( $args[0] ) ? (string) $args[0] : '';
		$source = MigrationSourceResolver::resolve( $this->sources, $id );
		$opts   = MigrationSourceResolver::opts_from_args( $assoc_args );

		$execute = isset( $assoc_args['execute'] );
		// cutover() already folds in the postflight re-diagnosis (see CutoverGuard),
		// so a dry run and an executed run report through the same shape.
		$result = $execute ? $this->guard->cutover( $source, $opts ) : $this->guard->preflight( $source, $opts );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		$format = isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'table';
		if ( 'csv' === $format ) {
			// The CSV already ends in a newline; WP_CLI::line() adds its own, so
			// trim to avoid an empty trailing record in the redirected file.
			WP_CLI::line( rtrim( (string) $result['redirect_csv'], "\n" ) );
		} elseif ( 'json' === $format ) {
			WP_CLI::line( (string) wp_json_encode( $result ) );
		} else {
			CliOutput::map( 'table', MigrationSourceResolver::with_skip_reasons( $this->summary( $result ), $result ) );
			$this->print_wpml_api_usages( $result );
		}

		$this->warn_wpml_api_usages( $result );

		// `json` / `csv` STDOUT carries the payload only (e.g. `--format=csv >
		// redirects.csv`), so the human-facing notices go to STDERR there (W18).
		if ( ! $execute ) {
			CliOutput::status( $format, __( 'Dry run: nothing was written. Re-run with --execute to cut over.', 'wakalang' ) );

			return;
		}

		$summary = sprintf(
			/* translators: 1: imported link count, 2: imported group count, 3: registered language count. */
			__( 'Cut over %1$d link(s) into %2$d group(s); registered %3$d language(s). A pre-cutover backup was taken.', 'wakalang' ),
			(int) $result['links']['imported'],
			(int) $result['groups']['imported'],
			count( $result['languages']['imported'] )
		);
		if ( CliOutput::is_machine_format( $format ) ) {
			CliOutput::status( $format, $summary );
		} else {
			WP_CLI::success( $summary );
		}
	}

	/**
	 * Restore settings + the language registry from the latest pre-cutover backup.
	 *
	 * ## OPTIONS
	 *
	 * @param array<int,string>    $args       Positional args (unused).
	 * @param array<string,string> $assoc_args Associative args (unused).
	 * @return void
	 */
	public function restore( $args, $assoc_args ) {
		unset( $args, $assoc_args );

		if ( ! $this->guard->restore_backup() ) {
			WP_CLI::error( __( 'No pre-cutover backup was found.', 'wakalang' ) );
		}

		WP_CLI::success( __( 'Settings and the language registry were restored from the pre-cutover backup.', 'wakalang' ) );
	}

	/**
	 * Flatten a cutover result into a readable key=value summary.
	 *
	 * @param array<string,mixed> $result Cutover result.
	 * @return array<string,mixed>
	 */
	private function summary( array $result ) {
		return array(
			'source'                      => $result['source'],
			'mode'                        => $result['executed'] ? 'cutover' : 'dry-run',
			'languages_existing'          => count( $result['languages']['existing'] ),
			'languages_imported'          => count( $result['languages']['imported'] ),
			'languages_conflicts'         => count( $result['languages']['conflicts'] ),
			'groups_total'                => (int) $result['groups']['total'],
			'groups_imported'             => (int) $result['groups']['imported'],
			'links_total'                 => (int) $result['links']['total'],
			'links_imported'              => (int) $result['links']['imported'],
			'links_already_linked'        => (int) $result['links']['already_linked'],
			'links_unknown_language'      => (int) $result['links']['unknown_language'],
			'links_unsupported'           => (int) $result['links']['unsupported'],
			'links_skipped'               => (int) $result['links']['skipped'],
			'links_conflicts'             => (int) $result['links']['conflicts'],
			'links_failed'                => (int) $result['links']['failed'],
			'links_remaining'             => (int) $result['links']['remaining'],
			'url_mode_status'             => isset( $result['url_mode']['status'] ) ? (string) $result['url_mode']['status'] : 'not_applicable',
			'url_mode_proposed'           => isset( $result['url_mode']['proposed'] ) ? (string) $result['url_mode']['proposed'] : '',
			'alias_redirect_status'       => isset( $result['translation_alias_redirect']['status'] ) ? (string) $result['translation_alias_redirect']['status'] : 'not_applicable',
			'language_order_status'       => isset( $result['language_order']['status'] ) ? (string) $result['language_order']['status'] : 'not_applicable',
			'language_order'              => isset( $result['language_order']['proposed'] ) ? implode( ', ', (array) $result['language_order']['proposed'] ) : '',
			'switcher_status'             => isset( $result['switcher']['status'] ) ? (string) $result['switcher']['status'] : 'not_applicable',
			'url_diffs_changed'           => (int) $result['url_diffs_changed'],
			'integrity_duplicates'        => count( $result['integrity']['duplicates'] ),
			'integrity_orphaned'          => count( $result['integrity']['orphaned'] ),
			'integrity_incomplete_groups' => count( $result['integrity']['incomplete_groups'] ),
			'settings_backup_available'   => $result['rollback']['settings_backup_available'] ? 'yes' : 'no',
			'wpml_api_usages'             => isset( $result['wpml_api_usage']['total'] ) ? (int) $result['wpml_api_usage']['total'] : 0,
			'wpml_api_usage_warnings'     => isset( $result['wpml_api_usage']['warnings'] ) ? (int) $result['wpml_api_usage']['warnings'] : 0,
			'wpml_compat'                 => ! empty( $result['wpml_api_usage']['compat_enabled'] ) ? 'on' : 'off',
		);
	}

	/**
	 * List every WPML API usage in site code (table format only, W16).
	 *
	 * @param array<string,mixed> $result Cutover result.
	 * @return void
	 */
	private function print_wpml_api_usages( array $result ) {
		if ( empty( $result['wpml_api_usage']['usages'] ) ) {
			return;
		}

		$rows = array();
		foreach ( $result['wpml_api_usage']['usages'] as $usage ) {
			$rows[] = array(
				'location'    => $usage['location'],
				'line'        => (int) $usage['line'],
				'symbol'      => $usage['symbol'],
				'kind'        => $usage['kind'],
				'compat'      => ! empty( $usage['covered'] ) ? 'yes' : 'no',
				'replacement' => $usage['replacement'],
			);
		}

		WP_CLI::line( __( 'Site code using the WPML API:', 'wakalang' ) );
		CliOutput::rows( 'table', $rows );
	}

	/**
	 * Warn (on STDERR, so a CSV/JSON redirect stays clean) about each WPML API
	 * usage that stops working once WPML is deactivated (W16).
	 *
	 * @param array<string,mixed> $result Cutover result.
	 * @return void
	 */
	private function warn_wpml_api_usages( array $result ) {
		if ( empty( $result['wpml_api_usage']['usages'] ) ) {
			return;
		}

		foreach ( $result['wpml_api_usage']['usages'] as $usage ) {
			if ( ! empty( $usage['covered'] ) ) {
				continue;
			}

			WP_CLI::warning(
				sprintf(
					/* translators: 1: file, snippet or option, 2: line, 3: WPML symbol, 4: WakaLang replacement. */
					__( 'WPML API call stops working without WPML: %1$s:%2$d %3$s → %4$s', 'wakalang' ),
					$usage['location'],
					(int) $usage['line'],
					$usage['symbol'],
					$usage['replacement']
				)
			);
		}

		if ( ! empty( $result['wpml_api_usage']['truncated'] ) ) {
			WP_CLI::warning( __( 'The WPML API scan stopped at its size limit; more calls may exist.', 'wakalang' ) );
		}
	}
}
