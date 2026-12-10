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
			'import_languages'           => ! self::languages_disabled( $assoc_args ),
			'apply_url_mode'             => ! isset( $assoc_args['skip-url-mode'] ),
			'apply_translation_redirect' => ! isset( $assoc_args['skip-translation-redirect'] ),
			'apply_language_order'       => ! isset( $assoc_args['skip-language-order'] ),
			'apply_switcher'             => ! isset( $assoc_args['skip-switcher'] ),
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

	/**
	 * Insert one `links_skipped_<reason>` row per skip reason after `links_skipped`.
	 *
	 * The per-reason counts already live in the result's `links.skip_reasons`
	 * (JSON output); this makes the table output show them too, so a dry run
	 * says why links were skipped (e.g. `post_not_found`, `revision`).
	 *
	 * @param array<string,mixed> $summary Flat summary map holding `links_skipped`.
	 * @param array<string,mixed> $result  Migration / cutover result.
	 * @return array<string,mixed>
	 */
	public static function with_skip_reasons( array $summary, array $result ) {
		$reasons = isset( $result['links']['skip_reasons'] ) && is_array( $result['links']['skip_reasons'] ) ? $result['links']['skip_reasons'] : array();

		if ( empty( $reasons ) ) {
			return $summary;
		}

		ksort( $reasons );
		$out = array();
		foreach ( $summary as $key => $value ) {
			$out[ $key ] = $value;
			if ( 'links_skipped' === $key ) {
				foreach ( $reasons as $reason => $count ) {
					$out[ 'links_skipped_' . $reason ] = (int) $count;
				}
			}
		}

		return $out;
	}
}
