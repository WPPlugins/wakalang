<?php
/**
 * "Tools" admin screen — maintenance utilities.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

use WakaLang\Infrastructure\SettingsTransfer;
use WakaLang\Infrastructure\StringTranslations;
use WakaLang\Language\LanguageRepository;
use WakaLang\Migration\MigrationSource;
use WakaLang\Migration\Migrator;
use WakaLang\Translation\CoverageReport;
use WakaLang\Translation\OrphanScanner;

defined( 'ABSPATH' ) || exit;

/**
 * Hosts the free-edition maintenance tools (PRODUCT_SPEC §9.5):
 * rewrite-rule flush, orphaned-record check + cleanup, and settings JSON
 * export/import. Every state-changing action is a nonce-protected POST handled
 * on admin_init, then redirects back with a status notice (PRG).
 */
class ToolsPage {

	const PAGE_SLUG = 'wakalang-tools';
	const NONCE     = 'wakalang_tools';
	const ACTION    = 'wakalang_tools_action';

	/**
	 * Orphaned-record scanner.
	 *
	 * @var OrphanScanner
	 */
	private $scanner;

	/**
	 * Settings export/import service.
	 *
	 * @var SettingsTransfer
	 */
	private $transfer;

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $repository;

	/**
	 * Site title / tagline translation store.
	 *
	 * @var StringTranslations
	 */
	private $strings;

	/**
	 * "Translation coverage" panel.
	 *
	 * @var ToolsCoveragePanel
	 */
	private $coverage_panel;

	/**
	 * Migration importer (Polylang / WPML), or null when unavailable.
	 *
	 * @var Migrator|null
	 */
	private $migrator;

	/**
	 * Candidate migration sources.
	 *
	 * @var array<int,MigrationSource>
	 */
	private $sources;

	/**
	 * Constructor.
	 *
	 * @param OrphanScanner              $scanner    Orphaned-record scanner.
	 * @param SettingsTransfer           $transfer   Settings export/import service.
	 * @param LanguageRepository         $repository Language registry.
	 * @param StringTranslations         $strings    Site title / tagline translation store.
	 * @param CoverageReport             $coverage   Untranslated-content coverage report.
	 * @param Migrator|null              $migrator   Migration importer, or null to hide the section.
	 * @param array<int,MigrationSource> $sources    Candidate migration sources.
	 */
	public function __construct( OrphanScanner $scanner, SettingsTransfer $transfer, LanguageRepository $repository, StringTranslations $strings, CoverageReport $coverage, Migrator $migrator = null, array $sources = array() ) {
		$this->scanner        = $scanner;
		$this->transfer       = $transfer;
		$this->repository     = $repository;
		$this->strings        = $strings;
		$this->coverage_panel = new ToolsCoveragePanel( $coverage );
		$this->migrator       = $migrator;
		$this->sources        = $sources;
	}

	/**
	 * Hook into the admin.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_init', array( $this, 'handle_actions' ) );
	}

	/**
	 * Add the Tools submenu under the WakaLang menu.
	 *
	 * @return void
	 */
	public function register_menu() {
		$hook = add_submenu_page(
			LanguagesPage::MENU_SLUG,
			__( 'WakaLang Tools', 'wakalang' ),
			__( 'Tools', 'wakalang' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render' )
		);

		( new HelpTabs() )->register( $hook );
	}

	/**
	 * Dispatch a POSTed maintenance action.
	 *
	 * @return void
	 */
	public function handle_actions() {
		if ( ! isset( $_POST[ self::ACTION ] ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		check_admin_referer( self::NONCE );

		$action = sanitize_key( wp_unslash( $_POST[ self::ACTION ] ) );

		if ( 'flush_rewrite' === $action ) {
			flush_rewrite_rules();
			$this->redirect( 'flushed' );
		} elseif ( 'purge_orphans' === $action ) {
			$this->redirect( 'purged', $this->scanner->purge_orphans() );
		} elseif ( 'import_settings' === $action ) {
			$this->handle_import();
		} elseif ( 'save_string_translations' === $action ) {
			$this->handle_string_translations();
		} elseif ( 0 === strpos( $action, 'migrate_' ) ) {
			$this->handle_migrate( substr( $action, strlen( 'migrate_' ) ) );
		}
	}

	/**
	 * Import translation relationships from a detected source plugin.
	 *
	 * Nonce + capability are verified in handle_actions() before dispatching here.
	 * Imported languages may add URL prefixes, so rewrite rules are refreshed.
	 *
	 * @param string $source_id Source id (e.g. `polylang`).
	 * @return void
	 */
	private function handle_migrate( $source_id ) {
		$source = $this->available_source( (string) $source_id );

		if ( null === $this->migrator || null === $source ) {
			$this->redirect( 'migrate_failed' );
		}

		$result = $this->migrator->migrate( $source );

		// Newly registered languages introduce URL prefixes — refresh rewrite rules.
		flush_rewrite_rules();
		$this->redirect( 'migrated', (int) $result['links']['imported'] );
	}

	/**
	 * Persist the submitted site title / tagline translations.
	 *
	 * Only enabled, non-default languages are accepted; every value is sanitised
	 * by {@see StringTranslations::sanitize()}. Nonce is verified in
	 * handle_actions() before dispatching here.
	 *
	 * @return void
	 */
	private function handle_string_translations() {
		// Per-value sanitisation happens inside StringTranslations::update(); only
		// unslash the raw nested array here.
		$raw = isset( $_POST['wakalang_string_translations'] ) && is_array( $_POST['wakalang_string_translations'] )
			? wp_unslash( $_POST['wakalang_string_translations'] ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised per-value by StringTranslations::sanitize().
			: array();

		$allowed = array();
		foreach ( $this->translatable_languages() as $language ) {
			$allowed[] = $language->code();
		}

		$this->strings->update( (array) $raw, $allowed );
		$this->redirect( 'strings_saved' );
	}

	/**
	 * Apply a pasted settings export, refreshing rewrite rules on success.
	 *
	 * @return void
	 */
	private function handle_import() {
		// Raw JSON: only unslash here, then sanitise per-value inside the importer
		// (running sanitize_text_field over the whole blob would corrupt it). Nonce
		// is verified in handle_actions() before dispatching here.
		$json = isset( $_POST['wakalang_import_json'] ) ? wp_unslash( $_POST['wakalang_import_json'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- see note above; JSON sanitised per-value after json_decode by SettingsTransfer.

		if ( ! $this->transfer->import_json( (string) $json ) ) {
			$this->redirect( 'import_failed' );
		}

		// Imported languages may change URL prefixes — refresh rewrite rules.
		flush_rewrite_rules();
		$this->redirect( 'imported' );
	}

	/**
	 * Redirect back to the Tools screen with a status notice (and exit).
	 *
	 * @param string   $status Status slug for the notice.
	 * @param int|null $count  Optional count to surface in the notice.
	 * @return void
	 */
	private function redirect( $status, $count = null ) {
		$args = array( 'wakalang_tools' => $status );

		if ( null !== $count ) {
			$args['count'] = (int) $count;
		}

		wp_safe_redirect( add_query_arg( $args, menu_page_url( self::PAGE_SLUG, false ) ) );
		exit;
	}

	/**
	 * Render the Tools screen.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$report = $this->scanner->report();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'WakaLang — Tools', 'wakalang' ); ?></h1>

			<?php $this->render_notice(); ?>

			<h2><?php esc_html_e( 'Rewrite rules', 'wakalang' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'Rebuild the language URL rules if prefixed URLs stop resolving.', 'wakalang' ); ?>
			</p>
			<?php $this->render_action_form( 'flush_rewrite', __( 'Flush rewrite rules', 'wakalang' ), 'secondary' ); ?>

			<h2><?php esc_html_e( 'Translation records', 'wakalang' ); ?></h2>
			<p>
				<?php
				printf(
					/* translators: 1: total link count, 2: orphaned link count. */
					esc_html__( 'Translation links: %1$d total, %2$d orphaned.', 'wakalang' ),
					(int) $report['total'],
					(int) $report['orphans']
				);
				?>
			</p>
			<p class="description">
				<?php esc_html_e( 'Orphaned links point at posts that no longer exist. Removing them is safe.', 'wakalang' ); ?>
			</p>
			<?php $this->render_action_form( 'purge_orphans', __( 'Delete orphaned records', 'wakalang' ), 'delete' ); ?>

			<?php $this->coverage_panel->render(); ?>

			<?php $this->render_string_translations(); ?>

			<?php $this->render_migration(); ?>

			<h2><?php esc_html_e( 'Export settings', 'wakalang' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'Copy this JSON to back up your languages and settings.', 'wakalang' ); ?>
			</p>
			<textarea class="large-text code" rows="8" readonly="readonly"><?php echo esc_textarea( $this->transfer->export_json() ); ?></textarea>

			<h2><?php esc_html_e( 'Import settings', 'wakalang' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'Paste a previously exported JSON to restore languages and settings.', 'wakalang' ); ?>
			</p>
			<form method="post">
				<?php wp_nonce_field( self::NONCE ); ?>
				<input type="hidden" name="<?php echo esc_attr( self::ACTION ); ?>" value="import_settings" />
				<textarea class="large-text code" rows="8" name="wakalang_import_json"></textarea>
				<?php submit_button( __( 'Import settings', 'wakalang' ), 'secondary' ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Render the "String translations" section (site title / tagline per language).
	 *
	 * Lists each enabled, non-default language with two inputs (title + tagline).
	 * Arbitrary theme-string translation is a Pro concern (PRODUCT_SPEC §3.3); the
	 * free edition covers only the site's "face".
	 *
	 * @return void
	 */
	private function render_string_translations() {
		$languages = $this->translatable_languages();

		?>
		<h2><?php esc_html_e( 'String translations', 'wakalang' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Translate the site title and tagline for each language. The default language keeps the values from Settings → General.', 'wakalang' ); ?>
		</p>
		<?php

		if ( empty( $languages ) ) {
			?>
			<p class="description">
				<?php esc_html_e( 'Add an enabled, non-default language to translate these strings.', 'wakalang' ); ?>
			</p>
			<?php
			return;
		}

		$stored = $this->strings->get_all();
		?>
		<form method="post">
			<?php wp_nonce_field( self::NONCE ); ?>
			<input type="hidden" name="<?php echo esc_attr( self::ACTION ); ?>" value="save_string_translations" />
			<table class="form-table" role="presentation">
				<tbody>
					<?php foreach ( $languages as $language ) : ?>
						<?php
						$code     = $language->code();
						$blogname = isset( $stored[ $code ]['blogname'] ) ? $stored[ $code ]['blogname'] : '';
						$tagline  = isset( $stored[ $code ]['blogdescription'] ) ? $stored[ $code ]['blogdescription'] : '';
						$name_id  = 'wakalang-string-' . $code . '-blogname';
						$desc_id  = 'wakalang-string-' . $code . '-blogdescription';
						?>
						<tr>
							<th scope="row"><?php echo esc_html( $language->display_name() ); ?></th>
							<td>
								<p>
									<label for="<?php echo esc_attr( $name_id ); ?>"><?php esc_html_e( 'Site title', 'wakalang' ); ?></label><br />
									<input
										type="text"
										class="regular-text"
										id="<?php echo esc_attr( $name_id ); ?>"
										name="wakalang_string_translations[<?php echo esc_attr( $code ); ?>][blogname]"
										value="<?php echo esc_attr( $blogname ); ?>" />
								</p>
								<p>
									<label for="<?php echo esc_attr( $desc_id ); ?>"><?php esc_html_e( 'Tagline', 'wakalang' ); ?></label><br />
									<input
										type="text"
										class="regular-text"
										id="<?php echo esc_attr( $desc_id ); ?>"
										name="wakalang_string_translations[<?php echo esc_attr( $code ); ?>][blogdescription]"
										value="<?php echo esc_attr( $tagline ); ?>" />
								</p>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<?php submit_button( __( 'Save string translations', 'wakalang' ), 'primary' ); ?>
		</form>
		<?php
	}

	/**
	 * The enabled, non-default {@see \WakaLang\Language\Language} objects.
	 *
	 * @return array<int,\WakaLang\Language\Language>
	 */
	private function translatable_languages() {
		$default   = $this->repository->default_code();
		$languages = array();

		foreach ( $this->repository->enabled() as $language ) {
			if ( $language->code() !== $default ) {
				$languages[] = $language;
			}
		}

		return $languages;
	}

	/**
	 * Render the "Migrate from another plugin" section.
	 *
	 * For each detected source (Polylang / WPML) it shows an import button and a
	 * "Preview" link. The dry-run plan — which walks the whole source translation
	 * graph — runs only for the source the admin explicitly previews
	 * (`?wakalang_migrate=<id>`), so opening the Tools page never triggers it. The
	 * section is hidden entirely when no migrator is wired or no source is present.
	 *
	 * @return void
	 */
	private function render_migration() {
		$sources = $this->available_sources();

		if ( null === $this->migrator || empty( $sources ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only preview selector (GET).
		$selected = isset( $_GET['wakalang_migrate'] ) ? sanitize_key( wp_unslash( $_GET['wakalang_migrate'] ) ) : '';
		?>
		<h2><?php esc_html_e( 'Migrate from another plugin', 'wakalang' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Import existing language assignments and translation groups into WakaLang. Post content and slugs are never moved, and nothing is sent anywhere.', 'wakalang' ); ?>
		</p>
		<?php
		foreach ( $sources as $source ) {
			?>
			<h3><?php echo esc_html( $source->label() ); ?></h3>
			<?php
			if ( $source->id() === $selected ) {
				$this->render_migration_preview( $source );
			} else {
				printf(
					'<p><a href="%s">%s</a></p>',
					esc_url( add_query_arg( 'wakalang_migrate', $source->id(), menu_page_url( self::PAGE_SLUG, false ) ) ),
					esc_html__( 'Preview import', 'wakalang' )
				);
			}

			$this->render_action_form(
				'migrate_' . $source->id(),
				sprintf(
					/* translators: %s: source plugin name (e.g. Polylang). */
					__( 'Import from %s', 'wakalang' ),
					$source->label()
				),
				'primary'
			);
		}
	}

	/**
	 * Render the dry-run preview counts for one migration source.
	 *
	 * @param MigrationSource $source Source to preview.
	 * @return void
	 */
	private function render_migration_preview( MigrationSource $source ) {
		$plan = $this->migrator->plan( $source );
		?>
		<p>
			<?php
			printf(
				/* translators: 1: translation group count, 2: importable link count, 3: new language count. */
				esc_html__( 'Detected %1$d translation group(s), %2$d importable link(s), and %3$d new language(s).', 'wakalang' ),
				(int) $plan['groups']['total'],
				(int) $plan['links']['imported'],
				count( $plan['languages']['imported'] )
			);
			?>
		</p>
		<?php if ( (int) $plan['links']['already_linked'] > 0 || (int) $plan['links']['unknown_language'] > 0 ) : ?>
			<p class="description">
				<?php
				printf(
					/* translators: 1: already-linked link count, 2: unmapped-language link count. */
					esc_html__( '%1$d already linked in WakaLang, %2$d in a language not registered here.', 'wakalang' ),
					(int) $plan['links']['already_linked'],
					(int) $plan['links']['unknown_language']
				);
				?>
			</p>
			<?php
		endif;
	}

	/**
	 * The detected (available) migration sources.
	 *
	 * @return array<int,MigrationSource>
	 */
	private function available_sources() {
		$available = array();

		foreach ( $this->sources as $source ) {
			if ( $source->is_available() ) {
				$available[] = $source;
			}
		}

		return $available;
	}

	/**
	 * The available migration source with a given id, or null.
	 *
	 * @param string $source_id Source id.
	 * @return MigrationSource|null
	 */
	private function available_source( $source_id ) {
		foreach ( $this->available_sources() as $source ) {
			if ( $source->id() === (string) $source_id ) {
				return $source;
			}
		}

		return null;
	}

	/**
	 * Render a single nonce-protected action form with a submit button.
	 *
	 * @param string $action Action slug.
	 * @param string $label  Button label.
	 * @param string $type   Button type (primary/secondary/delete).
	 * @return void
	 */
	private function render_action_form( $action, $label, $type ) {
		?>
		<form method="post">
			<?php wp_nonce_field( self::NONCE ); ?>
			<input type="hidden" name="<?php echo esc_attr( self::ACTION ); ?>" value="<?php echo esc_attr( $action ); ?>" />
			<?php submit_button( $label, $type, 'submit', false ); ?>
		</form>
		<?php
	}

	/**
	 * Render the post-action status notice, if any.
	 *
	 * @return void
	 */
	private function render_notice() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only status flag for a notice.
		$status = isset( $_GET['wakalang_tools'] ) ? sanitize_key( wp_unslash( $_GET['wakalang_tools'] ) ) : '';

		if ( '' === $status ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only count for a notice.
		$count = isset( $_GET['count'] ) ? (int) $_GET['count'] : 0;

		$messages = array(
			'flushed'        => __( 'Rewrite rules flushed.', 'wakalang' ),
			'purged'         => sprintf(
				/* translators: %d: number of orphaned records removed. */
				_n( '%d orphaned record removed.', '%d orphaned records removed.', $count, 'wakalang' ),
				$count
			),
			'imported'       => __( 'Settings imported.', 'wakalang' ),
			'import_failed'  => __( 'Import failed: the pasted text is not a valid WakaLang export.', 'wakalang' ),
			'strings_saved'  => __( 'String translations saved.', 'wakalang' ),
			'migrated'       => sprintf(
				/* translators: %d: number of translation links imported. */
				_n( 'Imported %d translation link.', 'Imported %d translation links.', $count, 'wakalang' ),
				$count
			),
			'migrate_failed' => __( 'Migration failed: the source plugin was not detected.', 'wakalang' ),
		);

		if ( ! isset( $messages[ $status ] ) ) {
			return;
		}

		$class = in_array( $status, array( 'import_failed', 'migrate_failed' ), true ) ? 'notice-error' : 'notice-success';
		printf(
			'<div class="notice %s is-dismissible"><p>%s</p></div>',
			esc_attr( $class ),
			esc_html( $messages[ $status ] )
		);
	}
}
