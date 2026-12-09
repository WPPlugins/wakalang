<?php
/**
 * Registers the `wp wakalang …` WP-CLI commands.
 *
 * @package WakaLang
 */

namespace WakaLang\Cli;

use WakaLang\Application\TranslationDraftService;
use WakaLang\Application\DefaultLanguageAssignmentService;
use WakaLang\Diagnostics\HealthReport;
use WakaLang\Diagnostics\MultilingualDoctor;
use WakaLang\Infrastructure\Options;
use WakaLang\Infrastructure\SettingsTransfer;
use WakaLang\Language\LanguageRepository;
use WakaLang\Infrastructure\OptionTranslations;
use WakaLang\Infrastructure\StringTranslations;
use WakaLang\Migration\CutoverGuard;
use WakaLang\Migration\WpmlAdminTextImporter;
use WakaLang\Migration\WpmlStringImporter;
use WakaLang\Migration\MigrationSource;
use WakaLang\Migration\Migrator;
use WakaLang\Migration\QTranslateImporter;
use WakaLang\Infrastructure\TranslatablePostTypes;
use WakaLang\Seo\SeoMetaRepository;
use WakaLang\Translation\TranslationRepository;
use WakaLang\Translation\TranslationResolver;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the config/diagnostic WP-CLI commands (Free).
 *
 * Self-guards to a WP-CLI context and does not need the Abilities API, so it
 * works on the WP 6.4 floor. The commands are thin wrappers over the same
 * services as the REST/admin/abilities surfaces.
 */
class CliBootstrap {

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
	 * Health-fact generator (for the doctor command).
	 *
	 * @var HealthReport
	 */
	private $health;

	/**
	 * Multilingual doctor rule engine (for the doctor command's findings).
	 *
	 * @var MultilingualDoctor
	 */
	private $doctor;

	/**
	 * Translation links repository.
	 *
	 * @var TranslationRepository
	 */
	private $translations;

	/**
	 * Translation target resolver.
	 *
	 * @var TranslationResolver
	 */
	private $resolver;

	/**
	 * Shared draft-creation logic.
	 *
	 * @var TranslationDraftService
	 */
	private $drafts;

	/**
	 * SEO meta store.
	 *
	 * @var SeoMetaRepository
	 */
	private $seo;

	/**
	 * Settings/languages transfer service.
	 *
	 * @var SettingsTransfer
	 */
	private $transfer;

	/**
	 * Existing-content default-language assignment service.
	 *
	 * @var DefaultLanguageAssignmentService
	 */
	private $assignment;

	/**
	 * Migration importer (Polylang / WPML), or null when not wired.
	 *
	 * @var Migrator|null
	 */
	private $migrator;

	/**
	 * Candidate migration sources.
	 *
	 * @var array<int,MigrationSource>
	 */
	private $migration_sources;

	/**
	 * Migration cutover guard, or null when not wired.
	 *
	 * @var CutoverGuard|null
	 */
	private $cutover_guard;

	/**
	 * Constructor.
	 *
	 * @param LanguageRepository               $languages    Language registry.
	 * @param Options                          $options      Options gateway.
	 * @param HealthReport                     $health       Health-fact generator.
	 * @param MultilingualDoctor               $doctor       Multilingual doctor rule engine.
	 * @param TranslationRepository            $translations Translation links repository.
	 * @param TranslationResolver              $resolver     Translation target resolver.
	 * @param TranslationDraftService          $drafts        Shared draft-creation logic.
	 * @param SeoMetaRepository                $seo          SEO meta store.
	 * @param SettingsTransfer                 $transfer     Settings/languages transfer service.
	 * @param DefaultLanguageAssignmentService $assignment   Existing-content default-language assignment service.
	 * @param Migrator|null                    $migrator     Migration importer, or null to omit the command.
	 * @param array<int,MigrationSource>       $migration_sources Candidate migration sources.
	 * @param CutoverGuard|null                $cutover_guard Migration cutover guard, or null to omit the command.
	 */
	public function __construct(
		LanguageRepository $languages,
		Options $options,
		HealthReport $health,
		MultilingualDoctor $doctor,
		TranslationRepository $translations,
		TranslationResolver $resolver,
		TranslationDraftService $drafts,
		SeoMetaRepository $seo,
		SettingsTransfer $transfer,
		DefaultLanguageAssignmentService $assignment,
		?Migrator $migrator = null,
		array $migration_sources = array(),
		?CutoverGuard $cutover_guard = null
	) {
		$this->languages         = $languages;
		$this->options           = $options;
		$this->health            = $health;
		$this->doctor            = $doctor;
		$this->translations      = $translations;
		$this->resolver          = $resolver;
		$this->drafts            = $drafts;
		$this->seo               = $seo;
		$this->transfer          = $transfer;
		$this->assignment        = $assignment;
		$this->migrator          = $migrator;
		$this->migration_sources = $migration_sources;
		$this->cutover_guard     = $cutover_guard;
	}

	/**
	 * Register the commands when running under WP-CLI.
	 *
	 * @return void
	 */
	public function register() {
		if ( ! defined( 'WP_CLI' ) || ! constant( 'WP_CLI' ) ) {
			return;
		}

		$this->add_commands();
	}

	/**
	 * Register every `wp wakalang …` subcommand.
	 *
	 * @return void
	 */
	public function add_commands() {
		$language = new LanguageCommand( $this->languages );
		WP_CLI::add_command( 'wakalang language list', array( $language, 'list_items' ) );
		WP_CLI::add_command( 'wakalang language add', array( $language, 'add' ) );

		$settings = new SettingsCommand( $this->options );
		WP_CLI::add_command( 'wakalang settings get', array( $settings, 'get' ) );
		WP_CLI::add_command( 'wakalang settings update', array( $settings, 'update' ) );

		$translation = new TranslationCommand( $this->translations, $this->resolver, $this->drafts, $this->languages );
		WP_CLI::add_command( 'wakalang translation link', array( $translation, 'link' ) );
		WP_CLI::add_command( 'wakalang translation unlink', array( $translation, 'unlink' ) );
		WP_CLI::add_command( 'wakalang translation list-group', array( $translation, 'list_group' ) );
		WP_CLI::add_command( 'wakalang translation create-draft', array( $translation, 'create_draft' ) );
		WP_CLI::add_command( 'wakalang translation resolve', array( $translation, 'resolve' ) );
		WP_CLI::add_command( 'wakalang translation backfill-source', array( $translation, 'backfill_source' ) );

		$seo = new SeoCommand( $this->seo );
		WP_CLI::add_command( 'wakalang seo get', array( $seo, 'get' ) );
		WP_CLI::add_command( 'wakalang seo set', array( $seo, 'set' ) );

		$config = new ConfigCommand( $this->transfer );
		WP_CLI::add_command( 'wakalang config export', array( $config, 'export' ) );
		WP_CLI::add_command( 'wakalang config import', array( $config, 'import' ) );

		$content = new ContentCommand( $this->assignment );
		WP_CLI::add_command( 'wakalang content assign-default-language', array( $content, 'assign_default_language' ) );

		WP_CLI::add_command( 'wakalang doctor', array( new DiagnosticsCommand( $this->health, $this->doctor ), 'run' ) );

		if ( null !== $this->migrator ) {
			// qTranslate-XT splits posts instead of linking existing ones (Issue #739),
			// so it is a dedicated importer behind `wp wakalang migrate qtranslate`.
			$qtranslate = new QTranslateImporter( $this->languages, $this->translations, $this->migrator, $this->drafts, new TranslatablePostTypes( $this->options ) );
			$migrate    = new MigrateCommand( $this->migrator, $this->migration_sources, $qtranslate );
			WP_CLI::add_command( 'wakalang migrate', array( $migrate, 'run' ) );
		}

		if ( null !== $this->cutover_guard ) {
			$cutover = new CutoverCommand( $this->cutover_guard, $this->migration_sources );
			WP_CLI::add_command( 'wakalang cutover', array( $cutover, 'run' ) );
			WP_CLI::add_command( 'wakalang cutover-restore', array( $cutover, 'restore' ) );
		}

		// WPML String Translation (site title, tagline) -> WakaLang string store.
		$strings = new MigrateStringsCommand(
			new WpmlStringImporter( $GLOBALS['wpdb'], new StringTranslations(), $this->languages ),
			new WpmlAdminTextImporter( $GLOBALS['wpdb'], new OptionTranslations(), $this->languages )
		);
		WP_CLI::add_command( 'wakalang migrate-strings', array( $strings, 'run' ) );
	}
}
