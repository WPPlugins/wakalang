<?php
/**
 * Pre-cutover safety check over a migration source.
 *
 * @package WakaLang
 */

namespace WakaLang\Migration;

use WakaLang\Infrastructure\Options;
use WakaLang\Integrations\WpmlCompatLayer;
use WakaLang\Language\LanguageRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Extends the {@see Migrator} import preview into a full pre-cutover safety
 * check (Issue #285): the same {@see Migrator::plan()} projection, plus an
 * old-URL to planned-WakaLang-URL diff, source-data integrity findings
 * (duplicate / orphaned / incomplete-group references — unknown-language
 * members and language-prefix conflicts are already reported by the wrapped
 * plan), a ready-to-export 301 redirect CSV, and what a post-cutover rollback
 * can and cannot undo.
 *
 * {@see preflight()} is read-only and safe to call on its own or again after
 * {@see cutover()}. {@see cutover()} itself always ends with exactly that
 * re-read — the "re-diagnose after cutover" step the issue calls for — folded
 * into its own return value, so every caller (the Tools screen, WP-CLI) gets
 * the post-write picture (imported links now show as already-linked instead
 * of importable) without having to know to call preflight() a second time
 * itself. It also snapshots the current settings/language registry first (so
 * {@see restore_backup()} can undo that part) and delegates the write itself
 * to {@see Migrator::migrate()} — it never duplicates that logic. The UI
 * (Tools screen) and WP-CLI both call this one service, so their reported
 * plans can never drift apart.
 */
class CutoverGuard {

	/**
	 * Import coordinator.
	 *
	 * @var Migrator
	 */
	private $migrator;

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $languages;

	/**
	 * Options gateway.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Settings/language registry backup manager.
	 *
	 * @var BackupManager
	 */
	private $backup;

	/**
	 * WPML API usage scanner (W16), or null to skip that report.
	 *
	 * @var WpmlApiUsageScanner|null
	 */
	private $wpml_api_scanner;

	/**
	 * Constructor.
	 *
	 * @param Migrator                 $migrator         Import coordinator.
	 * @param LanguageRepository       $languages        Language registry.
	 * @param Options|null             $options          Options gateway.
	 * @param BackupManager|null       $backup           Settings/language registry backup manager.
	 * @param WpmlApiUsageScanner|null $wpml_api_scanner Site-code WPML API scanner (W16); null skips the report.
	 */
	public function __construct( Migrator $migrator, LanguageRepository $languages, ?Options $options = null, ?BackupManager $backup = null, ?WpmlApiUsageScanner $wpml_api_scanner = null ) {
		$this->migrator         = $migrator;
		$this->languages        = $languages;
		$this->options          = $options ? $options : new Options();
		$this->backup           = $backup ? $backup : new BackupManager( $this->options );
		$this->wpml_api_scanner = $wpml_api_scanner;
	}

	/**
	 * Read-only preflight: the base import plan plus URL diffs, integrity
	 * findings, a redirect CSV, and a rollback report. Writes nothing.
	 *
	 * @param MigrationSource     $source Source to read.
	 * @param array<string,mixed> $opts   Options ({@see Migrator::plan()}).
	 * @return array<string,mixed>
	 */
	public function preflight( MigrationSource $source, array $opts = array() ) {
		// Wrapped once per call so Migrator::plan() and the reads below share a
		// single relationships()/languages() fetch instead of re-querying the
		// source twice (WpmlReader in particular has no cache of its own).
		$source = new CachingMigrationSource( $source );
		$plan   = $this->migrator->plan( $source, $opts );

		$result                      = $plan;
		$result['url_diffs']         = array();
		$result['url_diffs_changed'] = 0;
		$result['integrity']         = IntegrityChecker::empty_result();
		$result['redirect_csv']      = '';
		$result['rollback']          = $this->rollback_info();
		$result['wpml_api_usage']    = $this->wpml_api_usage( $source );

		if ( ! $plan['available'] ) {
			return $result;
		}

		$relationships = $source->relationships();

		$result['integrity'] = ( new IntegrityChecker() )->check( $relationships, $this->languages->codes() );

		$diff_builder = new UrlDiffBuilder(
			$this->projected_prefixes( $source, $plan ),
			$this->languages->default_code(),
			self::projected_hides_default_prefix( $plan, $this->options->hides_default_prefix() ),
			$source->legacy_url_scheme()
		);

		$result['url_diffs']         = $diff_builder->build( $relationships );
		$result['url_diffs_changed'] = self::count_changed( $result['url_diffs'] );
		$result['redirect_csv']      = RedirectCsvBuilder::build( $result['url_diffs'] );

		return $result;
	}

	/**
	 * Whether the default language will be unprefixed once the plan is applied.
	 *
	 * The import may switch url_mode to the source's URL format (Issue W9); the
	 * preflight URL diff has to describe the URLs as they will be after cutover,
	 * not as they are now.
	 *
	 * @param array<string,mixed> $plan    Migrator plan.
	 * @param bool                $current Whether the default prefix is hidden now.
	 * @return bool
	 */
	private static function projected_hides_default_prefix( array $plan, $current ) {
		if ( isset( $plan['url_mode']['status'], $plan['url_mode']['proposed'] ) && 'would_change' === $plan['url_mode']['status'] ) {
			return 'hide_default_prefix' === $plan['url_mode']['proposed'];
		}

		return (bool) $current;
	}

	/**
	 * Perform the cutover: snapshot settings/languages, import, then fold in
	 * the same postflight re-diagnosis a manual {@see preflight()} call would
	 * produce (see the class docblock) — every caller gets it automatically.
	 *
	 * @param MigrationSource     $source Source to read.
	 * @param array<string,mixed> $opts   Options ({@see Migrator::migrate()}).
	 * @return array<string,mixed>|\WP_Error The migrate() result, or an error before any migration write.
	 */
	public function cutover( MigrationSource $source, array $opts = array() ) {
		$backup = $this->backup->backup();
		if ( is_wp_error( $backup ) ) {
			return $backup;
		}
		$result = $this->migrator->migrate( new CachingMigrationSource( $source ), $opts );

		// A fresh preflight() call (its own cache, not the one migrate() used
		// above) so the diagnosis reflects the write just made rather than the
		// pre-write state.
		$postflight = $this->preflight( $source, $opts );

		$result['url_diffs']         = $postflight['url_diffs'];
		$result['url_diffs_changed'] = $postflight['url_diffs_changed'];
		$result['integrity']         = $postflight['integrity'];
		$result['redirect_csv']      = $postflight['redirect_csv'];
		$result['backup']            = $backup;
		$result['rollback']          = $this->rollback_info();
		$result['wpml_api_usage']    = $postflight['wpml_api_usage'];

		return $result;
	}

	/**
	 * Site code that calls WPML's API (W16), for a WPML cutover only.
	 *
	 * Each usage is a warning unless the WPML compatibility layer is enabled
	 * by the settings and provides it, so it keeps working once WPML is off.
	 *
	 * @param MigrationSource $source Source being cut over.
	 * @return array<string,mixed> {@see WpmlApiUsageScanner::scan()} shape.
	 */
	private function wpml_api_usage( MigrationSource $source ) {
		$compat = WpmlCompatLayer::is_enabled_by_setting( $this->options );

		if ( null === $this->wpml_api_scanner || 'wpml' !== $source->id() ) {
			return WpmlApiUsageScanner::empty_result( $compat );
		}

		return $this->wpml_api_scanner->scan( $compat );
	}

	/**
	 * Restore settings + language registry from the latest pre-cutover backup.
	 *
	 * @return bool Whether a backup existed and was restored.
	 */
	public function restore_backup() {
		return $this->backup->restore();
	}

	/**
	 * Whether a pre-cutover backup exists to restore.
	 *
	 * @return bool
	 */
	public function has_backup() {
		return null !== $this->backup->latest();
	}

	/**
	 * The language-code => URL-prefix map a URL diff should resolve against:
	 * the current registry plus any language this plan would actually import
	 * (skips conflicted/not-imported source languages).
	 *
	 * @param MigrationSource     $source Source.
	 * @param array<string,mixed> $plan   Migrator::plan() result.
	 * @return array<string,string>
	 */
	private function projected_prefixes( MigrationSource $source, array $plan ) {
		$prefixes = array();

		foreach ( $this->languages->all() as $language ) {
			$prefixes[ $language->code() ] = $language->url_prefix();
		}

		$imported = array_flip( $plan['languages']['imported'] );

		foreach ( $source->languages() as $row ) {
			$code = isset( $row['code'] ) ? (string) $row['code'] : '';

			if ( '' === $code || isset( $prefixes[ $code ] ) || ! isset( $imported[ $code ] ) ) {
				continue;
			}

			$prefixes[ $code ] = isset( $row['url_prefix'] ) ? (string) $row['url_prefix'] : $code;
		}

		return $prefixes;
	}

	/**
	 * Count the URL diffs that would actually change a URL.
	 *
	 * @param array<int,array<string,mixed>> $url_diffs UrlDiffBuilder::build() output.
	 * @return int
	 */
	private static function count_changed( array $url_diffs ) {
		$count = 0;

		foreach ( $url_diffs as $diff ) {
			if ( ! empty( $diff['changed'] ) ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * What a rollback can and cannot undo.
	 *
	 * @return array<string,mixed>
	 */
	private function rollback_info() {
		return array(
			'settings_backup_available' => $this->has_backup(),
			'reversible'                => array(
				array(
					'code'    => 'settings_and_languages',
					'message' => __( 'Settings and the language registry can be restored from the pre-cutover backup.', 'wakalang' ),
				),
			),
			'not_reversible'            => array(
				array(
					'code'    => 'imported_translation_links',
					'message' => __( 'Translation links created during the cutover are not automatically removed; review and unlink them manually (Tools → Translation records) if needed.', 'wakalang' ),
				),
				array(
					'code'    => 'external_redirects',
					'message' => __( 'Redirect rules applied outside WakaLang from the generated CSV are not undone by WakaLang.', 'wakalang' ),
				),
			),
		);
	}
}
