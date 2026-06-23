<?php
/**
 * `wp wakalang migrate` command.
 *
 * @package WakaLang
 */

namespace WakaLang\Cli;

use WakaLang\Migration\MigrationSource;
use WakaLang\Migration\Migrator;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Imports another plugin's translation relationships into WakaLang from the
 * command line (Free). Thin wrapper over {@see Migrator}, shared with the
 * migration abilities. Defaults to a dry run; `--execute` performs the import.
 * All reads/writes are local — no external communication.
 */
class MigrateCommand {

	/**
	 * Import coordinator.
	 *
	 * @var Migrator
	 */
	private $migrator;

	/**
	 * Migration sources keyed by id.
	 *
	 * @var array<string,MigrationSource>
	 */
	private $sources;

	/**
	 * Constructor.
	 *
	 * @param Migrator                   $migrator Import coordinator.
	 * @param array<int,MigrationSource> $sources  Candidate migration sources.
	 */
	public function __construct( Migrator $migrator, array $sources ) {
		$this->migrator = $migrator;
		$this->sources  = array();
		foreach ( $sources as $source ) {
			$this->sources[ $source->id() ] = $source;
		}
	}

	/**
	 * Import language assignments and translation groups from another plugin.
	 *
	 * ## OPTIONS
	 *
	 * <source>
	 * : The plugin to import from. Accepts `polylang` or `wpml`.
	 *
	 * [--execute]
	 * : Perform the import. Without this flag the command only previews the plan.
	 *
	 * [--no-languages]
	 * : Do not register the source plugin's languages (import relationships only).
	 *
	 * [--limit=<n>]
	 * : Maximum translation links to import in this run.
	 *
	 * [--format=<format>]
	 * : Output format. Accepts `table` (default) or `json`.
	 *
	 * @param array<int,string>    $args       Positional args (the source).
	 * @param array<string,string> $assoc_args Associative args.
	 * @return void
	 */
	public function run( $args, $assoc_args ) {
		$id     = isset( $args[0] ) ? (string) $args[0] : '';
		$source = isset( $this->sources[ $id ] ) ? $this->sources[ $id ] : null;

		if ( null === $source ) {
			WP_CLI::error( sprintf( 'Unknown migration source "%s". Use one of: %s.', $id, implode( ', ', array_keys( $this->sources ) ) ) );
		}

		if ( ! $source->is_available() ) {
			WP_CLI::error( sprintf( '%s data was not detected on this site.', $source->label() ) );
		}

		$opts = array(
			'import_languages' => ! isset( $assoc_args['no-languages'] ),
		);
		if ( isset( $assoc_args['limit'] ) ) {
			$opts['limit'] = (int) $assoc_args['limit'];
		}

		$execute = isset( $assoc_args['execute'] );
		$result  = $execute ? $this->migrator->migrate( $source, $opts ) : $this->migrator->plan( $source, $opts );

		$format = isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'table';
		if ( 'json' === $format ) {
			WP_CLI::line( (string) wp_json_encode( $result ) );
		} else {
			CliOutput::map( 'table', $this->summary( $result ) );
		}

		if ( $execute ) {
			WP_CLI::success(
				sprintf(
					'Imported %d link(s) into %d group(s); registered %d language(s).',
					(int) $result['links']['imported'],
					(int) $result['groups']['imported'],
					count( $result['languages']['imported'] )
				)
			);
		} else {
			WP_CLI::line( 'Dry run: nothing was written. Re-run with --execute to import.' );
		}
	}

	/**
	 * Flatten a migration result into a readable key=value summary.
	 *
	 * @param array<string,mixed> $result Migration result.
	 * @return array<string,mixed>
	 */
	private function summary( array $result ) {
		return array(
			'source'                 => $result['source'],
			'mode'                   => $result['executed'] ? 'import' : 'dry-run',
			'languages_existing'     => count( $result['languages']['existing'] ),
			'languages_imported'     => count( $result['languages']['imported'] ),
			'languages_conflicts'    => count( $result['languages']['conflicts'] ),
			'groups_total'           => (int) $result['groups']['total'],
			'groups_imported'        => (int) $result['groups']['imported'],
			'links_total'            => (int) $result['links']['total'],
			'links_imported'         => (int) $result['links']['imported'],
			'links_already_linked'   => (int) $result['links']['already_linked'],
			'links_unknown_language' => (int) $result['links']['unknown_language'],
			'links_unsupported'      => (int) $result['links']['unsupported'],
			'links_failed'           => (int) $result['links']['failed'],
			'links_remaining'        => (int) $result['links']['remaining'],
		);
	}
}
