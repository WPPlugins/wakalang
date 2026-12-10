<?php
/**
 * `wp wakalang migrate` command.
 *
 * @package WakaLang
 */

namespace WakaLang\Cli;

use WakaLang\Integrations\WpmlSwitcherSettings;
use WakaLang\Migration\MigrationSource;
use WakaLang\Migration\Migrator;
use WakaLang\Migration\QTranslateImporter;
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
	 * The qTranslate-XT post-splitting importer (Issue #739), or null.
	 *
	 * @var QTranslateImporter|null
	 */
	private $qtranslate;

	/**
	 * Constructor.
	 *
	 * @param Migrator                   $migrator   Import coordinator.
	 * @param array<int,MigrationSource> $sources    Candidate migration sources.
	 * @param QTranslateImporter|null    $qtranslate qTranslate-XT importer, or null to omit `qtranslate`.
	 */
	public function __construct( Migrator $migrator, array $sources, ?QTranslateImporter $qtranslate = null ) {
		$this->migrator   = $migrator;
		$this->qtranslate = $qtranslate;
		$this->sources    = array();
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
	 * : The plugin to import from. Accepts `polylang`, `wpml`, `bogo`, or `qtranslate`. `qtranslate` splits each multilingual post into one post per language (the original keeps the default language) instead of linking existing posts.
	 *
	 * [--execute]
	 * : Perform the import. Without this flag the command only previews the plan.
	 *
	 * [--no-languages]
	 * : Do not register the source plugin's languages (import relationships only). Links to languages that are not already registered are reported as `unknown_language` and skipped.
	 *
	 * [--languages]
	 * : Register the source plugin's languages (default). WP-CLI reads `--no-languages` as `--languages=false`, so this flag has to be declared for the negation to be accepted.
	 *
	 * [--skip-url-mode]
	 * : Keep WakaLang's URL mode as it is. By default the source's URL format is carried over when it maps onto a WakaLang URL mode (WPML: languages in directories with the default language at the root become `hide_default_prefix`, with a directory for every language `prefix_all`).
	 *
	 * [--skip-translation-redirect]
	 * : Keep the redirect status for language-prefixed old slugs as it is. By default a source with language-prefixed URLs (WPML) switches it to a permanent 301 so search engines move ranking to the translated slug.
	 *
	 * [--skip-language-order]
	 * : Keep the order of WakaLang's languages as it is. By default the source's language order (WPML: the language switcher order) is applied to the registry.
	 *
	 * [--skip-switcher]
	 * : Do not keep the source's language switcher look. By default a WPML migration stores the look of WPML's shortcode switcher (flags, names, current language, horizontal list or dropdown) for `[wpml_language_selector_widget]`, so it renders the same once WPML's options are deleted. When WPML showed flags, the switcher flag style becomes `image` (bundled SVG) and English shows the United Kingdom flag.
	 *
	 * [--limit=<n>]
	 * : Maximum translation links to import in this run (`qtranslate`: maximum posts to split, default 200).
	 *
	 * [--format=<format>]
	 * : Output format. Accepts `table` (default) or `json`. With `json`, STDOUT carries only the JSON document; the dry-run notice and the completion summary go to STDERR.
	 *
	 * @param array<int,string>    $args       Positional args (the source).
	 * @param array<string,string> $assoc_args Associative args.
	 * @return void
	 */
	public function run( $args, $assoc_args ) {
		$id = isset( $args[0] ) ? (string) $args[0] : '';

		if ( null !== $this->qtranslate && $this->qtranslate->id() === $id ) {
			$this->run_qtranslate( $assoc_args );
			return;
		}

		$source = MigrationSourceResolver::resolve( $this->sources, $id );
		$opts   = MigrationSourceResolver::opts_from_args( $assoc_args );

		$execute = isset( $assoc_args['execute'] );
		$result  = $execute ? $this->migrator->migrate( $source, $opts ) : $this->migrator->plan( $source, $opts );

		$format = self::format( $assoc_args );
		if ( 'json' === $format ) {
			WP_CLI::line( (string) wp_json_encode( $result ) );
		} else {
			CliOutput::map( 'table', MigrationSourceResolver::with_skip_reasons( $this->summary( $result ), $result ) );
			// The JSON document already carries `language_order`.
			$this->report_language_order( $result );
		}

		// `json` STDOUT carries the payload only (`--format=json > result.json`),
		// so the human-facing notices go to STDERR there (W18).
		if ( $execute ) {
			CliOutput::completed(
				$format,
				sprintf(
					'Imported %d link(s) into %d group(s); registered %d language(s).',
					(int) $result['links']['imported'],
					(int) $result['groups']['imported'],
					count( $result['languages']['imported'] )
				)
			);
		} else {
			CliOutput::status( $format, 'Dry run: nothing was written. Re-run with --execute to import.' );
		}
	}

	/**
	 * The effective output format: `json`, or `table` for anything else (the
	 * command has no other renderer, so e.g. `csv` prints the table as before).
	 *
	 * @param array<string,string> $assoc_args Associative args.
	 * @return string
	 */
	private static function format( array $assoc_args ) {
		return isset( $assoc_args['format'] ) && 'json' === $assoc_args['format'] ? 'json' : 'table';
	}

	/**
	 * Print the language order the run applies or would apply (W22).
	 *
	 * @param array<string,mixed> $result Migration result.
	 * @return void
	 */
	private function report_language_order( array $result ) {
		$status = isset( $result['language_order']['status'] ) ? (string) $result['language_order']['status'] : '';
		if ( 'would_change' !== $status && 'changed' !== $status ) {
			return;
		}

		WP_CLI::line(
			sprintf(
				'Language order: %1$s -> %2$s (%3$s)',
				implode( ', ', (array) $result['language_order']['current'] ),
				implode( ', ', (array) $result['language_order']['proposed'] ),
				'changed' === $status ? 'changed' : 'would change'
			)
		);
	}

	/**
	 * `wp wakalang migrate qtranslate`: split multilingual posts (Issue #739).
	 *
	 * @param array<string,string> $assoc_args Associative args.
	 * @return void
	 */
	private function run_qtranslate( array $assoc_args ) {
		$importer = $this->qtranslate;
		if ( null === $importer ) {
			return;
		}

		if ( ! $importer->is_available() ) {
			WP_CLI::error( 'qTranslate-XT data was not detected on this site.' );
		}

		$opts    = MigrationSourceResolver::opts_from_args( $assoc_args );
		$execute = isset( $assoc_args['execute'] );
		$result  = $execute ? $importer->migrate( $opts ) : $importer->plan( $opts );

		$format = self::format( $assoc_args );
		if ( 'json' === $format ) {
			WP_CLI::line( (string) wp_json_encode( $result ) );
		} else {
			CliOutput::map(
				'table',
				array(
					'source'               => $result['source'],
					'mode'                 => $result['executed'] ? 'import' : 'dry-run',
					'default_language'     => $result['default_language'],
					'languages_existing'   => count( $result['languages']['existing'] ),
					'languages_imported'   => count( $result['languages']['imported'] ),
					'languages_conflicts'  => count( $result['languages']['conflicts'] ),
					'posts_total'          => (int) $result['posts']['total'],
					'posts_split'          => (int) $result['posts']['split'],
					'posts_created'        => (int) $result['posts']['created'],
					'posts_skipped'        => (int) $result['posts']['skipped'],
					'posts_failed'         => (int) $result['posts']['failed'],
					'posts_remaining'      => (int) $result['posts']['remaining'],
					'posts_slug_conflicts' => (int) $result['posts']['slug_conflicts'],
				)
			);
		}

		if ( $execute ) {
			CliOutput::completed(
				$format,
				sprintf(
					'Split %d post(s) and created %d translation post(s); registered %d language(s).',
					(int) $result['posts']['split'],
					(int) $result['posts']['created'],
					count( $result['languages']['imported'] )
				)
			);
		} else {
			CliOutput::status( $format, 'Dry run: nothing was written. Re-run with --execute to split the posts.' );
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
			'links_skipped'          => (int) $result['links']['skipped'],
			'links_conflicts'        => (int) $result['links']['conflicts'],
			'links_failed'           => (int) $result['links']['failed'],
			'links_remaining'        => (int) $result['links']['remaining'],
			'url_mode_status'        => isset( $result['url_mode']['status'] ) ? (string) $result['url_mode']['status'] : 'not_applicable',
			'url_mode_current'       => isset( $result['url_mode']['current'] ) ? (string) $result['url_mode']['current'] : '',
			'url_mode_proposed'      => isset( $result['url_mode']['proposed'] ) ? (string) $result['url_mode']['proposed'] : '',
			'url_mode_reason'        => isset( $result['url_mode']['reason'] ) ? (string) $result['url_mode']['reason'] : '',
			'alias_redirect_status'  => isset( $result['translation_alias_redirect']['status'] ) ? (string) $result['translation_alias_redirect']['status'] : 'not_applicable',
			'alias_redirect_current' => isset( $result['translation_alias_redirect']['current'] ) ? (string) $result['translation_alias_redirect']['current'] : '',
			'language_order_status'  => isset( $result['language_order']['status'] ) ? (string) $result['language_order']['status'] : 'not_applicable',
			'language_order'         => isset( $result['language_order']['proposed'] ) ? implode( ', ', (array) $result['language_order']['proposed'] ) : '',
			'switcher_status'        => isset( $result['switcher']['status'] ) ? (string) $result['switcher']['status'] : 'not_applicable',
			'switcher'               => isset( $result['switcher']['proposed'] ) ? WpmlSwitcherSettings::describe( (array) $result['switcher']['proposed'] ) : '',
			'switcher_flags'         => isset( $result['switcher']['flag_settings'] ) ? WpmlSwitcherSettings::describe( (array) $result['switcher']['flag_settings'] ) : '',
		);
	}
}
