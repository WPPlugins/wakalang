<?php
/**
 * "Setup Wizard" (Safe Start) admin screen.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

use WakaLang\Language\LanguageValidator;
use WakaLang\Onboarding\SiteInspector;
use WakaLang\Onboarding\WizardApplier;
use WakaLang\Onboarding\WizardPlanner;
use WakaLang\Onboarding\WizardState;

defined( 'ABSPATH' ) || exit;

/**
 * A guided, read-only-until-confirmed onboarding flow (issue #283): scan the
 * existing site, choose languages and URL mode, review exactly what will be
 * written (and whether rewrite rules will be flushed), then confirm.
 *
 * Every step before the final "confirm" POST is read-only — {@see handle_actions()}
 * only ever persists to {@see WizardState}'s own option there, never to
 * `wakalang_settings` / `wakalang_languages`. Skipping is always available
 * (the Languages/Settings screens are never gated on wizard completion), and
 * the wizard can be safely re-run: {@see WizardState::reset()} only clears the
 * wizard's own bookkeeping.
 */
class SetupWizardPage {

	const PAGE_SLUG = 'wakalang-setup-wizard';
	const NONCE     = 'wakalang_setup_wizard';

	const STEP_SCAN    = 'scan';
	const STEP_CONFIRM = 'confirm';
	const STEP_DONE    = 'done';

	/**
	 * Read-only site inspector.
	 *
	 * @var SiteInspector
	 */
	private $inspector;

	/**
	 * Write-plan / warning builder.
	 *
	 * @var WizardPlanner
	 */
	private $planner;

	/**
	 * Confirmed-answer writer.
	 *
	 * @var WizardApplier
	 */
	private $applier;

	/**
	 * Wizard progress state.
	 *
	 * @var WizardState
	 */
	private $state;

	/**
	 * Constructor.
	 *
	 * @param SiteInspector $inspector Read-only site inspector.
	 * @param WizardPlanner $planner   Write-plan / warning builder.
	 * @param WizardApplier $applier   Confirmed-answer writer.
	 * @param WizardState   $state     Wizard progress state.
	 */
	public function __construct( SiteInspector $inspector, WizardPlanner $planner, WizardApplier $applier, WizardState $state ) {
		$this->inspector = $inspector;
		$this->planner   = $planner;
		$this->applier   = $applier;
		$this->state     = $state;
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
	 * Register the Setup Wizard submenu.
	 *
	 * @return void
	 */
	public function register_menu() {
		add_submenu_page(
			LanguagesPage::MENU_SLUG,
			__( 'Setup Wizard', 'wakalang' ),
			__( 'Setup Wizard', 'wakalang' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * The active step, allowlisted from the read-only step query parameter.
	 *
	 * @return string
	 */
	public function active_step() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only step selection for display; value is allowlisted below.
		$step = isset( $_GET['step'] ) ? sanitize_key( wp_unslash( $_GET['step'] ) ) : self::STEP_SCAN;

		$known = array( self::STEP_SCAN, self::STEP_CONFIRM, self::STEP_DONE );

		return in_array( $step, $known, true ) ? $step : self::STEP_SCAN;
	}

	/**
	 * Handle the wizard's step POSTs.
	 *
	 * @return void
	 */
	public function handle_actions() {
		if ( ! isset( $_POST['wakalang_wizard_action'] ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		check_admin_referer( self::NONCE );

		$action = sanitize_key( wp_unslash( $_POST['wakalang_wizard_action'] ) );

		if ( 'save_languages' === $action ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above.
			$this->state->save_step( 'languages', $this->parse_language_answers( $_POST ) );
			$this->redirect_to_step( self::STEP_CONFIRM );
		} elseif ( 'confirm' === $action ) {
			$this->applier->apply( $this->state->answers() );
			$this->redirect_to_step( self::STEP_DONE );
		} elseif ( 'skip' === $action ) {
			$this->state->mark_skipped();
			wp_safe_redirect( menu_page_url( LanguagesPage::MENU_SLUG, false ) );
			exit;
		} elseif ( 'restart' === $action ) {
			$this->state->reset();
			$this->redirect_to_step( self::STEP_SCAN );
		}
	}

	/**
	 * Redirect back to the wizard at the given step (and exit).
	 *
	 * @param string $step Target step.
	 * @return void
	 */
	private function redirect_to_step( $step ) {
		wp_safe_redirect( add_query_arg( array( 'step' => $step ), menu_page_url( self::PAGE_SLUG, false ) ) );
		exit;
	}

	/**
	 * Parse the "languages" step form into a wizard answers array.
	 *
	 * A pure function of its input (no `$_POST` access), so it is directly unit
	 * testable; {@see handle_actions()} is the only caller that reads `$_POST`.
	 *
	 * @param array<string,mixed> $post Raw submitted fields.
	 * @return array{languages:array<int,array<string,mixed>>,default_code:string,url_mode:string}
	 */
	public function parse_language_answers( array $post ) {
		$languages = array();

		$default = $this->parse_language_row( $post, 'default' );
		if ( '' !== $default['code'] ) {
			$languages[] = $default;
		}

		$second = $this->parse_language_row( $post, 'second' );
		if ( '' !== $second['code'] ) {
			$languages[] = $second;
		}

		$url_mode = isset( $post['url_mode'] ) ? sanitize_key( wp_unslash( $post['url_mode'] ) ) : '';
		if ( ! in_array( $url_mode, array( 'prefix_all', 'hide_default_prefix' ), true ) ) {
			$url_mode = 'prefix_all';
		}

		return array(
			'languages'    => $languages,
			'default_code' => $default['code'],
			'url_mode'     => $url_mode,
		);
	}

	/**
	 * Parse one language row (`{$field_prefix}_code`, `{$field_prefix}_locale`, …).
	 *
	 * @param array<string,mixed> $post         Raw submitted fields.
	 * @param string              $field_prefix Field name prefix (`default` or `second`).
	 * @return array{code:string,locale:string,name:string,native_name:string,url_prefix:string}
	 */
	private function parse_language_row( array $post, $field_prefix ) {
		$code = isset( $post[ $field_prefix . '_code' ] ) ? LanguageValidator::sanitize_code( wp_unslash( $post[ $field_prefix . '_code' ] ) ) : '';

		if ( '' === $code ) {
			return array(
				'code'        => '',
				'locale'      => '',
				'name'        => '',
				'native_name' => '',
				'url_prefix'  => '',
			);
		}

		$url_prefix = isset( $post[ $field_prefix . '_prefix' ] ) ? LanguageValidator::sanitize_prefix( wp_unslash( $post[ $field_prefix . '_prefix' ] ) ) : '';

		// The scan-step form (render_scan_step()) has no `{prefix}_locale` field
		// of its own, so a real submission never carries one here. Defaulting to
		// the code (rather than '') is what keeps Flag::for_language() able to
		// resolve a flag for a wizard-created language (#441) — an explicitly
		// posted locale (e.g. from a future form field) still wins.
		$locale = isset( $post[ $field_prefix . '_locale' ] ) ? sanitize_text_field( wp_unslash( $post[ $field_prefix . '_locale' ] ) ) : '';

		return array(
			'code'        => $code,
			'locale'      => '' !== $locale ? $locale : $code,
			'name'        => isset( $post[ $field_prefix . '_name' ] ) ? sanitize_text_field( wp_unslash( $post[ $field_prefix . '_name' ] ) ) : '',
			'native_name' => isset( $post[ $field_prefix . '_native_name' ] ) ? sanitize_text_field( wp_unslash( $post[ $field_prefix . '_native_name' ] ) ) : '',
			'url_prefix'  => '' !== $url_prefix ? $url_prefix : $code,
		);
	}

	/**
	 * The saved "default" or "second" language row from wizard answers, for
	 * pre-filling the scan-step form when it is re-rendered (e.g. the confirm
	 * step's "Back" link) instead of discarding what was already saved (#441).
	 *
	 * Matched by comparing each saved row's code against `default_code` rather
	 * than by array position, since `parse_language_answers()` omits either row
	 * entirely when its own code was left blank.
	 *
	 * @param array<string,mixed> $answers      Wizard answers ({@see render()}).
	 * @param string              $field_prefix `default` or `second`.
	 * @return array<string,mixed> Empty when nothing was saved for this field prefix yet.
	 */
	private function saved_language_row( array $answers, $field_prefix ) {
		if ( empty( $answers['languages'] ) ) {
			return array();
		}

		$default_code = isset( $answers['default_code'] ) ? $answers['default_code'] : '';

		foreach ( $answers['languages'] as $row ) {
			$row_code   = isset( $row['code'] ) ? $row['code'] : '';
			$is_default = '' !== $default_code && $row_code === $default_code;

			if ( ( 'default' === $field_prefix ) === $is_default ) {
				return $row;
			}
		}

		return array();
	}

	/**
	 * One field from a saved language row (or '' when the row/field is absent),
	 * for filling a scan-step form field's `value` attribute.
	 *
	 * @param array<string,mixed> $row   Row from {@see saved_language_row()}.
	 * @param string              $field Row field name (`code`, `url_prefix`, `name`, …).
	 * @return string
	 */
	private function row_field( array $row, $field ) {
		return isset( $row[ $field ] ) ? (string) $row[ $field ] : '';
	}

	/**
	 * Render the wizard.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$step    = $this->active_step();
		$answers = $this->state->answers();
		?>
		<div class="wrap">
			<?php ( new AdminHeader() )->render( LanguagesPage::MENU_SLUG ); ?>
			<h1><?php esc_html_e( 'Safe Start Setup Wizard', 'wakalang' ); ?></h1>
			<hr class="wp-header-end" />
			<div class="wakalang-shell__content">
				<?php
				if ( self::STEP_CONFIRM === $step && array() !== $answers ) {
					$this->render_confirm_step( $answers );
				} elseif ( self::STEP_DONE === $step ) {
					$this->render_done_step();
				} else {
					$this->render_scan_step( $answers );
				}
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the scan step: site facts + the language/URL-mode form.
	 *
	 * The confirm step's "Back" link returns here with no query args, i.e. the
	 * same render path as a first visit — so the form must be pre-filled from
	 * whatever `save_languages` already saved, or a "Back" silently discards
	 * the user's input (#441).
	 *
	 * @param array<string,mixed> $answers The wizard's saved answers ({@see render()}), empty before any step is saved.
	 * @return void
	 */
	private function render_scan_step( array $answers = array() ) {
		$inspection  = $this->inspector->inspect();
		$default_row = $this->saved_language_row( $answers, 'default' );
		$second_row  = $this->saved_language_row( $answers, 'second' );
		$url_mode    = isset( $answers['url_mode'] ) && '' !== $answers['url_mode'] ? $answers['url_mode'] : (string) $inspection['current_url_mode'];
		?>
		<p class="description"><?php esc_html_e( 'This scan is read-only. Nothing is written until you confirm on the next screen.', 'wakalang' ); ?></p>

		<?php if ( $inspection['has_existing_settings'] ) : ?>
			<div class="notice notice-warning inline">
				<p><?php esc_html_e( 'This site already has WakaLang settings. Anything you add here will be added on top of them, not replace them.', 'wakalang' ); ?></p>
			</div>
		<?php endif; ?>

		<?php foreach ( $inspection['conflicting_plugins'] as $plugin ) : ?>
			<div class="notice notice-warning inline">
				<p>
					<?php
					printf(
						/* translators: %s: other plugin's name. */
						esc_html__( '%s is active and may already manage multilingual URLs on this site.', 'wakalang' ),
						esc_html( $plugin['label'] )
					);
					?>
				</p>
			</div>
		<?php endforeach; ?>

		<h2><?php esc_html_e( 'What this site already has', 'wakalang' ); ?></h2>
		<table class="widefat striped">
			<tbody>
				<?php foreach ( $inspection['content_counts'] as $post_type => $count ) : ?>
					<tr>
						<th scope="row"><?php echo esc_html( $post_type ); ?></th>
						<td><?php echo esc_html( (string) $count ); ?></td>
					</tr>
				<?php endforeach; ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Static front page', 'wakalang' ); ?></th>
					<td><?php echo $inspection['static_front_page']['enabled'] ? esc_html__( 'Yes', 'wakalang' ) : esc_html__( 'No', 'wakalang' ); ?></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Classic menu locations', 'wakalang' ); ?></th>
					<td><?php echo esc_html( (string) $inspection['navigation']['classic_menu_locations'] ); ?></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Block navigation menus', 'wakalang' ); ?></th>
					<td><?php echo esc_html( (string) $inspection['navigation']['block_navigation_refs'] ); ?></td>
				</tr>
			</tbody>
		</table>

		<h2><?php esc_html_e( 'Languages and URL mode', 'wakalang' ); ?></h2>
		<form method="post" action="">
			<?php wp_nonce_field( self::NONCE ); ?>
			<input type="hidden" name="wakalang_wizard_action" value="save_languages" />
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="wakalang-default-code"><?php esc_html_e( 'Default language code', 'wakalang' ); ?></label></th>
					<td><input name="default_code" id="wakalang-default-code" type="text" class="regular-text" placeholder="ja" required value="<?php echo esc_attr( $this->row_field( $default_row, 'code' ) ); ?>" /></td>
				</tr>
				<tr>
					<th scope="row"><label for="wakalang-default-prefix"><?php esc_html_e( 'Default language URL prefix', 'wakalang' ); ?></label></th>
					<td><input name="default_prefix" id="wakalang-default-prefix" type="text" class="regular-text" placeholder="ja" required value="<?php echo esc_attr( $this->row_field( $default_row, 'url_prefix' ) ); ?>" /></td>
				</tr>
				<tr>
					<th scope="row"><label for="wakalang-default-name"><?php esc_html_e( 'Default language name', 'wakalang' ); ?></label></th>
					<td><input name="default_name" id="wakalang-default-name" type="text" class="regular-text" value="<?php echo esc_attr( $this->row_field( $default_row, 'name' ) ); ?>" /></td>
				</tr>
				<tr>
					<th scope="row"><label for="wakalang-second-code"><?php esc_html_e( 'Second language code (optional)', 'wakalang' ); ?></label></th>
					<td><input name="second_code" id="wakalang-second-code" type="text" class="regular-text" placeholder="en" value="<?php echo esc_attr( $this->row_field( $second_row, 'code' ) ); ?>" /></td>
				</tr>
				<tr>
					<th scope="row"><label for="wakalang-second-prefix"><?php esc_html_e( 'Second language URL prefix', 'wakalang' ); ?></label></th>
					<td><input name="second_prefix" id="wakalang-second-prefix" type="text" class="regular-text" placeholder="en" value="<?php echo esc_attr( $this->row_field( $second_row, 'url_prefix' ) ); ?>" /></td>
				</tr>
				<tr>
					<th scope="row"><label for="wakalang-second-name"><?php esc_html_e( 'Second language name', 'wakalang' ); ?></label></th>
					<td><input name="second_name" id="wakalang-second-name" type="text" class="regular-text" value="<?php echo esc_attr( $this->row_field( $second_row, 'name' ) ); ?>" /></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'URL mode', 'wakalang' ); ?></th>
					<td>
						<label><input type="radio" name="url_mode" value="prefix_all" <?php checked( $url_mode, 'prefix_all' ); ?> /> <?php esc_html_e( 'Every language uses a URL prefix', 'wakalang' ); ?></label><br />
						<label><input type="radio" name="url_mode" value="hide_default_prefix" <?php checked( $url_mode, 'hide_default_prefix' ); ?> /> <?php esc_html_e( 'Default language uses the bare site root', 'wakalang' ); ?></label>
					</td>
				</tr>
			</table>
			<?php submit_button( __( 'Review changes', 'wakalang' ) ); ?>
		</form>

		<?php $this->render_action_button( 'skip', __( 'Skip setup wizard', 'wakalang' ) ); ?>
		<?php
	}

	/**
	 * Render the confirm step: the plan built from the saved answers, and the
	 * final confirm/back actions.
	 *
	 * @param array<string,mixed> $answers The wizard's saved answers ({@see render()}).
	 * @return void
	 */
	private function render_confirm_step( array $answers ) {
		$plan = $this->planner->build( $answers, $this->inspector->inspect() );
		?>
		<h2><?php esc_html_e( 'Review before saving', 'wakalang' ); ?></h2>

		<?php foreach ( $plan['warnings'] as $warning ) : ?>
			<div class="notice notice-warning inline">
				<p><?php echo esc_html( $warning['message'] ); ?></p>
			</div>
		<?php endforeach; ?>

		<h3><?php esc_html_e( 'Languages to add', 'wakalang' ); ?></h3>
		<?php if ( empty( $plan['languages_to_add'] ) ) : ?>
			<p><?php esc_html_e( 'No new languages will be added.', 'wakalang' ); ?></p>
		<?php else : ?>
			<ul>
				<?php foreach ( $plan['languages_to_add'] as $language ) : ?>
					<li><code><?php echo esc_html( $language['code'] ); ?></code> — /<?php echo esc_html( $language['url_prefix'] ); ?>/</li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>

		<h3><?php esc_html_e( 'Settings to save', 'wakalang' ); ?></h3>
		<?php if ( empty( $plan['settings_patch'] ) ) : ?>
			<p><?php esc_html_e( 'No settings will change.', 'wakalang' ); ?></p>
		<?php else : ?>
			<ul>
				<?php foreach ( $plan['settings_patch'] as $key => $value ) : ?>
					<li><code><?php echo esc_html( $key ); ?></code>: <code><?php echo esc_html( (string) $value ); ?></code></li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>

		<p>
			<?php
			echo $plan['will_flush_rewrite']
				? esc_html__( 'Rewrite rules will be flushed.', 'wakalang' )
				: esc_html__( 'Rewrite rules will not need to be flushed.', 'wakalang' );
			?>
		</p>

		<form method="post" action="">
			<?php wp_nonce_field( self::NONCE ); ?>
			<input type="hidden" name="wakalang_wizard_action" value="confirm" />
			<?php submit_button( __( 'Confirm & save', 'wakalang' ) ); ?>
		</form>
		<p><a href="<?php echo esc_url( menu_page_url( self::PAGE_SLUG, false ) ); ?>"><?php esc_html_e( 'Back', 'wakalang' ); ?></a></p>
		<?php $this->render_action_button( 'restart', __( 'Run the wizard again', 'wakalang' ) ); ?>
		<?php
	}

	/**
	 * Render the done step: confirmation + links to the next operations.
	 *
	 * @return void
	 */
	private function render_done_step() {
		?>
		<div class="notice notice-success inline">
			<p><?php esc_html_e( 'Setup complete.', 'wakalang' ); ?></p>
		</div>
		<h2><?php esc_html_e( 'Next steps', 'wakalang' ); ?></h2>
		<ul>
			<li><a href="<?php echo esc_url( menu_page_url( LanguagesPage::MENU_SLUG, false ) ); ?>"><?php esc_html_e( 'Review and add more languages', 'wakalang' ); ?></a></li>
			<li><a href="<?php echo esc_url( menu_page_url( ToolsPage::PAGE_SLUG, false ) ); ?>"><?php esc_html_e( 'Assign the default language to existing content', 'wakalang' ); ?></a></li>
			<li><?php esc_html_e( 'Open a post or page and use the WakaLang editor panel to create a translation.', 'wakalang' ); ?></li>
			<li><?php esc_html_e( 'Run "wp wakalang doctor" to check translation coverage and site health.', 'wakalang' ); ?></li>
		</ul>
		<?php $this->render_action_button( 'restart', __( 'Run the wizard again', 'wakalang' ) ); ?>
		<?php
	}

	/**
	 * Render a self-contained action-button form (nonce + action field + submit).
	 *
	 * @param string $action Value for the `wakalang_wizard_action` field.
	 * @param string $label  Button label.
	 * @return void
	 */
	private function render_action_button( $action, $label ) {
		?>
		<form method="post" action="" style="display:inline">
			<?php wp_nonce_field( self::NONCE ); ?>
			<input type="hidden" name="wakalang_wizard_action" value="<?php echo esc_attr( $action ); ?>" />
			<button type="submit" class="button-link"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}
}
