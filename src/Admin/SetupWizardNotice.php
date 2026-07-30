<?php
/**
 * Admin notice pointing at the Safe Start setup wizard.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

use WakaLang\Onboarding\WizardState;

defined( 'ABSPATH' ) || exit;

/**
 * A dismissible (not forced-redirect) admin notice offering the Safe Start
 * wizard while it is still pending. Deliberately not a hard redirect on
 * activation: that would break bulk-activation and is unnecessary since the
 * wizard is purely additive (issue #283 acceptance: "the wizard can be
 * skipped and the traditional screens used instead").
 *
 * The "Skip" button posts the same `wakalang_wizard_action=skip` + nonce that
 * {@see SetupWizardPage::handle_actions()} already handles (registered on
 * `admin_init` for every admin page), so this class only renders — it adds
 * no new action-handling path of its own.
 */
class SetupWizardNotice {

	/**
	 * Per-user dismissal key (issue #444): distinct from — and additional to —
	 * {@see WizardState::mark_skipped()}, which is sitewide. Dismissing this
	 * notice only hides the nudge for the user who dismissed it; the wizard
	 * itself stays reachable and still nudges other administrators.
	 */
	const NOTICE_KEY = 'setup_wizard';

	/**
	 * Wizard progress state.
	 *
	 * @var WizardState
	 */
	private $state;

	/**
	 * Per-user notice dismissal.
	 *
	 * @var NoticeDismissal
	 */
	private $dismissal;

	/**
	 * Constructor.
	 *
	 * @param WizardState     $state     Wizard progress state.
	 * @param NoticeDismissal $dismissal Per-user notice dismissal, or null for a new instance.
	 */
	public function __construct( WizardState $state, ?NoticeDismissal $dismissal = null ) {
		$this->state     = $state;
		$this->dismissal = null !== $dismissal ? $dismissal : new NoticeDismissal();
	}

	/**
	 * Hook into the admin.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_notices', array( $this, 'render' ) );
	}

	/**
	 * Render the notice.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( ! $this->state->is_pending() ) {
			return;
		}

		if ( $this->dismissal->is_dismissed( self::NOTICE_KEY ) ) {
			return;
		}
		?>
		<div class="notice notice-info is-dismissible" <?php echo $this->dismissal->data_attributes( self::NOTICE_KEY ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- data_attributes() returns pre-escaped HTML. ?>>
			<p>
				<?php esc_html_e( 'Set up WakaLang safely with the Safe Start wizard: it scans your site and shows exactly what will be saved before anything is written.', 'wakalang' ); ?>
				<a href="<?php echo esc_url( menu_page_url( SetupWizardPage::PAGE_SLUG, false ) ); ?>"><?php esc_html_e( 'Start setup wizard', 'wakalang' ); ?></a>
			</p>
			<form method="post" action="" style="display:inline">
				<?php wp_nonce_field( SetupWizardPage::NONCE ); ?>
				<input type="hidden" name="wakalang_wizard_action" value="skip" />
				<button type="submit" class="button-link"><?php esc_html_e( 'Skip', 'wakalang' ); ?></button>
			</form>
		</div>
		<?php
	}
}
