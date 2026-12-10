<?php
/**
 * "Migrate from another plugin" section for the Tools screen.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin\Tools;

use WakaLang\Admin\ToolsPage;
use WakaLang\Migration\CutoverGuard;
use WakaLang\Migration\MigrationSource;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the Polylang/WPML cutover preflight/import UI and handles the
 * `migrate_<source>` / `restore_migration_backup` POST actions
 * (PRODUCT_SPEC §9.6, issue #285). Split out of {@see \WakaLang\Admin\ToolsPage}.
 *
 * Unlike the doctor/relations panels, this one is always constructed (never
 * null) even when no {@see CutoverGuard} is wired: a `restore_migration_backup`
 * or `migrate_*` POST must still resolve to a "failed" notice rather than a
 * silent no-op, matching the pre-split behaviour.
 */
class MigrationPanel {

	/**
	 * Migration cutover guard, or null when unavailable.
	 *
	 * @var CutoverGuard|null
	 */
	private $cutover_guard;

	/**
	 * Candidate migration sources.
	 *
	 * @var array<int,MigrationSource>
	 */
	private $sources;

	/**
	 * Constructor.
	 *
	 * @param CutoverGuard|null          $cutover_guard Migration cutover guard, or null when unavailable.
	 * @param array<int,MigrationSource> $sources       Candidate migration sources.
	 */
	public function __construct( ?CutoverGuard $cutover_guard, array $sources ) {
		$this->cutover_guard = $cutover_guard;
		$this->sources       = $sources;
	}

	/**
	 * Whether the "Migrate from another plugin" sidebar section should appear.
	 *
	 * @return bool
	 */
	public function has_sources() {
		return null !== $this->cutover_guard && ! empty( $this->available_sources() );
	}

	/**
	 * Render the "Migrate from another plugin" section.
	 *
	 * For each detected source (Polylang / WPML) it shows an import button and a
	 * "Preview" link. The preflight — which walks the whole source translation
	 * graph — runs only for the source the admin explicitly previews
	 * (`?wakalang_migrate=<id>`), so opening the Tools page never triggers it. A
	 * "Restore last backup" action appears once a cutover has actually run, for
	 * undoing the settings/language part of a cutover.
	 *
	 * @param string $active_tab Active sidebar section id, for the hidden `tab` field.
	 * @return void
	 */
	public function render( $active_tab ) {
		$sources = $this->available_sources();

		if ( null === $this->cutover_guard || empty( $sources ) ) {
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
					esc_url(
						add_query_arg(
							array(
								'tab'              => 'migrate',
								'wakalang_migrate' => $source->id(),
							),
							menu_page_url( ToolsPage::PAGE_SLUG, false )
						)
					),
					esc_html__( 'Preview import', 'wakalang' )
				);
			}

			ToolsPage::render_action_form(
				'migrate_' . $source->id(),
				sprintf(
					/* translators: %s: source plugin name (e.g. Polylang). */
					__( 'Import from %s', 'wakalang' ),
					$source->label()
				),
				'primary',
				sprintf(
					/* translators: %s: source plugin name (e.g. Polylang). */
					__( 'Import translation relationships from %s? This writes language assignments and translation groups into WakaLang.', 'wakalang' ),
					$source->label()
				),
				$active_tab
			);
		}

		if ( $this->cutover_guard->has_backup() ) {
			?>
			<h3><?php esc_html_e( 'Undo a cutover', 'wakalang' ); ?></h3>
			<p class="description">
				<?php esc_html_e( 'Restores settings and the language registry from immediately before the last cutover. Translation links that were imported are not removed — review them on the Translation records tab.', 'wakalang' ); ?>
			</p>
			<?php
			ToolsPage::render_action_form(
				'restore_migration_backup',
				__( 'Restore last backup', 'wakalang' ),
				'secondary',
				__( 'Restore settings and the language registry from the pre-cutover backup? Current settings will be overwritten.', 'wakalang' ),
				$active_tab
			);
			?>
			<?php
		}
	}

	/**
	 * Render the preflight report for one migration source: the base plan, a URL
	 * diff summary, integrity findings, a downloadable redirect CSV, and the
	 * rollback report — all from the single {@see CutoverGuard::preflight()} call
	 * WP-CLI's `wakalang cutover` command also uses.
	 *
	 * @param MigrationSource $source Source to preview.
	 * @return void
	 */
	private function render_migration_preview( MigrationSource $source ) {
		$plan = $this->cutover_guard->preflight( $source );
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

		if ( isset( $plan['language_order']['status'] ) && 'would_change' === $plan['language_order']['status'] ) {
			?>
			<p>
				<?php
				printf(
					/* translators: %s: comma-separated language codes in their new order. */
					esc_html__( 'Language order will change to: %s', 'wakalang' ),
					esc_html( implode( ', ', (array) $plan['language_order']['proposed'] ) )
				);
				?>
			</p>
			<?php
		}

		if ( isset( $plan['switcher']['status'] ) && 'would_change' === $plan['switcher']['status'] ) {
			?>
			<p><?php esc_html_e( 'The look of the WPML language switcher (flags, names, current language, list or dropdown) will be kept for [wpml_language_selector_widget].', 'wakalang' ); ?></p>
			<?php
			if ( ! empty( $plan['switcher']['flag_settings'] ) ) {
				?>
				<p><?php esc_html_e( 'Flags will be drawn with the bundled images, and English will show the United Kingdom flag, like WPML. You can change both in the language switcher settings.', 'wakalang' ); ?></p>
				<?php
			}
		}

		$this->render_integrity_findings( $plan['integrity'] );

		if ( isset( $plan['wpml_api_usage'] ) ) {
			$this->render_wpml_api_usage( $plan['wpml_api_usage'] );
		}

		if ( (int) $plan['url_diffs_changed'] > 0 ) {
			?>
			<p>
				<?php
				printf(
					/* translators: %d: number of URLs that would change. */
					esc_html__( '%d URL(s) would change. Redirect CSV (old_url, new_url, status) for your redirect mechanism of choice:', 'wakalang' ),
					(int) $plan['url_diffs_changed']
				);
				?>
			</p>
			<textarea class="large-text code" rows="6" readonly="readonly"><?php echo esc_textarea( $plan['redirect_csv'] ); ?></textarea>
			<?php
		}
	}

	/**
	 * Render the site-code WPML API usages of a WPML preflight (W16).
	 *
	 * @param array<string,mixed> $report CutoverGuard::preflight()'s `wpml_api_usage` entry.
	 * @return void
	 */
	private function render_wpml_api_usage( array $report ) {
		if ( empty( $report['usages'] ) ) {
			return;
		}
		?>
		<div class="<?php echo (int) $report['warnings'] > 0 ? 'notice notice-warning inline' : 'notice notice-info inline'; ?>">
			<p>
				<?php
				printf(
					/* translators: 1: number of WPML API calls, 2: number that stop working without WPML. */
					esc_html__( 'Site code calls the WPML API %1$d time(s); %2$d of them stop working once WPML is deactivated. Rewrite those with the WakaLang replacement shown, or enable the WPML compatibility layer (Settings → General) for the calls it supports.', 'wakalang' ),
					(int) $report['total'],
					(int) $report['warnings']
				);
				?>
			</p>
		</div>
		<table class="widefat striped">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Location', 'wakalang' ); ?></th>
					<th scope="col"><?php esc_html_e( 'WPML API', 'wakalang' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Without WPML', 'wakalang' ); ?></th>
					<th scope="col"><?php esc_html_e( 'WakaLang replacement', 'wakalang' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $report['usages'] as $usage ) : ?>
					<tr>
						<td><code><?php echo esc_html( $usage['location'] . ':' . (int) $usage['line'] ); ?></code></td>
						<td><code><?php echo esc_html( $usage['symbol'] ); ?></code> (<?php echo esc_html( $usage['kind'] ); ?>)</td>
						<td><?php echo ! empty( $usage['covered'] ) ? esc_html__( 'Works (compatibility layer)', 'wakalang' ) : '<strong>' . esc_html__( 'Stops working', 'wakalang' ) . '</strong>'; ?></td>
						<td><?php echo esc_html( $usage['replacement'] ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php if ( ! empty( $report['truncated'] ) ) : ?>
			<p class="description"><?php esc_html_e( 'The scan stopped at its size limit; more calls may exist.', 'wakalang' ); ?></p>
		<?php endif; ?>
		<?php
	}

	/**
	 * Render the duplicate / orphaned / incomplete-group findings of a preflight.
	 *
	 * @param array<string,array<int,array<string,mixed>>> $integrity CutoverGuard::preflight()'s `integrity` entry.
	 * @return void
	 */
	private function render_integrity_findings( array $integrity ) {
		$duplicates = count( $integrity['duplicates'] );
		$orphaned   = count( $integrity['orphaned'] );
		$incomplete = count( $integrity['incomplete_groups'] );

		if ( 0 === $duplicates && 0 === $orphaned && 0 === $incomplete ) {
			return;
		}
		?>
		<p class="description">
			<?php
			printf(
				/* translators: 1: duplicate reference count, 2: orphaned reference count, 3: incomplete group count. */
				esc_html__( 'Source data findings: %1$d duplicate reference(s), %2$d reference(s) to content that no longer exists, %3$d translation group(s) missing a language.', 'wakalang' ),
				(int) $duplicates,
				(int) $orphaned,
				(int) $incomplete
			);
			?>
		</p>
		<?php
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
	 * Cut over translation relationships from a detected source plugin, and
	 * redirect back to the Tools screen with a status notice.
	 *
	 * Nonce + capability are verified in {@see \WakaLang\Admin\ToolsPage::handle_actions()}
	 * before dispatching here. {@see CutoverGuard::cutover()} snapshots
	 * settings/languages first, then imports exactly what {@see Migrator::migrate()}
	 * would. Imported languages may add URL prefixes, so rewrite rules are refreshed.
	 *
	 * @param string $source_id Source id (e.g. `polylang`).
	 * @param string $tab       Allowlisted `tab` value to carry through the redirect.
	 * @return void
	 */
	public function handle_migrate( $source_id, $tab ) {
		$source = $this->available_source( (string) $source_id );

		if ( null === $this->cutover_guard || null === $source ) {
			ToolsPage::redirect_with_args( array( 'wakalang_tools' => 'migrate_failed' ), $tab );
		}

		$result = $this->cutover_guard->cutover( $source );

		// Newly registered languages introduce URL prefixes — refresh rewrite rules.
		flush_rewrite_rules();
		ToolsPage::redirect_with_args(
			array(
				'wakalang_tools' => 'migrated',
				'count'          => (int) $result['links']['imported'],
			),
			$tab
		);
	}

	/**
	 * Restore settings + the language registry from the pre-cutover backup, and
	 * redirect back to the Tools screen with a status notice.
	 *
	 * Nonce + capability are verified in {@see \WakaLang\Admin\ToolsPage::handle_actions()}
	 * before dispatching here. Does not touch translation links (see
	 * {@see CutoverGuard}'s rollback report — those are not tracked for
	 * automated rollback).
	 *
	 * @param string $tab Allowlisted `tab` value to carry through the redirect.
	 * @return void
	 */
	public function handle_restore_backup( $tab ) {
		if ( null === $this->cutover_guard || ! $this->cutover_guard->restore_backup() ) {
			ToolsPage::redirect_with_args( array( 'wakalang_tools' => 'migration_restore_failed' ), $tab );
		}

		// The restored registry may reintroduce or drop URL prefixes.
		flush_rewrite_rules();
		ToolsPage::redirect_with_args( array( 'wakalang_tools' => 'migration_restored' ), $tab );
	}
}
