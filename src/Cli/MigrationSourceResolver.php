<?php
/**
 * Shared `<source>` positional-arg resolution for the migration CLI commands.
 *
 * @package WakaLang
 */

namespace WakaLang\Cli;

use WakaLang\Migration\MigrationSource;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves a WP-CLI `<source>` positional argument to an available
 * {@see MigrationSource}, and builds the shared `import_languages`/`limit`
 * options — identical logic used by both `wp wakalang migrate` and
 * `wp wakalang cutover` ({@see MigrateCommand}, {@see CutoverCommand}).
 */
class MigrationSourceResolver {

	/**
	 * Resolve `<source>` to an available source, or exit via WP_CLI::error().
	 *
	 * @param array<string,MigrationSource> $sources Sources keyed by id.
	 * @param string                        $id      Requested source id.
	 * @return MigrationSource
	 */
	public static function resolve( array $sources, $id ) {
		$source = isset( $sources[ $id ] ) ? $sources[ $id ] : null;

		if ( null === $source ) {
			WP_CLI::error( sprintf( 'Unknown migration source "%s". Use one of: %s.', $id, implode( ', ', array_keys( $sources ) ) ) );
		}

		if ( ! $source->is_available() ) {
			WP_CLI::error( sprintf( '%s data was not detected on this site.', $source->label() ) );
		}

		return $source;
	}

	/**
	 * Build the shared `import_languages`/`limit` options from `--no-languages`/`--limit`.
	 *
	 * @param array<string,string> $assoc_args WP-CLI associative args.
	 * @return array<string,mixed>
	 */
	public static function opts_from_args( array $assoc_args ) {
		$opts = array(
			'import_languages' => ! self::languages_disabled( $assoc_args ),
		);

		if ( isset( $assoc_args['limit'] ) ) {
			$opts['limit'] = (int) $assoc_args['limit'];
		}

		return $opts;
	}

	/**
	 * Whether `--no-languages` was passed.
	 *
	 * WP-CLI rewrites `--no-languages` to `languages => false` before the command
	 * runs; the literal `no-languages` key is kept for direct callers.
	 *
	 * @param array<string,mixed> $assoc_args WP-CLI associative args.
	 * @return bool
	 */
	private static function languages_disabled( array $assoc_args ) {
		if ( isset( $assoc_args['no-languages'] ) ) {
			return true;
		}

		return array_key_exists( 'languages', $assoc_args )
			&& ( false === $assoc_args['languages'] || 'false' === $assoc_args['languages'] );
	}
}
