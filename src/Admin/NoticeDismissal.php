<?php
/**
 * Per-user persistent dismissal for admin notices.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Backs the `is-dismissible` admin notices that need to actually stay hidden
 * after their native dismiss ("X") button is clicked: core only fades the
 * notice out of the current page, with no server-side persistence, so a
 * notice that appears on every admin screen (like
 * {@see SetupWizardNotice}) or that has no dismiss handling at all (like
 * {@see MenuAssignmentNotice}) reappears on the very next page (issue #444).
 *
 * A notice using this service prints {@see data_attributes()} on its outer
 * `.notice` element and gates its own render on {@see is_dismissed()};
 * `assets/admin/admin-actions.js` reads those attributes to call
 * {@see handle_ajax()} when the native dismiss button is clicked.
 */
class NoticeDismissal {

	/**
	 * Ajax action name (also used as the nonce action).
	 */
	const AJAX_ACTION = 'wakalang_dismiss_notice';

	/**
	 * Nonce action name.
	 */
	const NONCE_ACTION = 'wakalang_dismiss_notice';

	/**
	 * User meta key storing the list of dismissed notice keys.
	 */
	const META_KEY = 'wakalang_dismissed_notices';

	/**
	 * Hook the ajax action.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( $this, 'handle_ajax' ) );
	}

	/**
	 * Whether the current user has dismissed a given notice.
	 *
	 * @param string $key Notice key.
	 * @return bool
	 */
	public function is_dismissed( $key ) {
		$user_id = get_current_user_id();

		if ( $user_id <= 0 ) {
			return false;
		}

		$dismissed = get_user_meta( $user_id, self::META_KEY, true );

		return is_array( $dismissed ) && in_array( (string) $key, $dismissed, true );
	}

	/**
	 * Record that the current user dismissed a given notice.
	 *
	 * @param string $key Notice key.
	 * @return void
	 */
	public function dismiss( $key ) {
		$user_id = get_current_user_id();

		if ( $user_id <= 0 ) {
			return;
		}

		$dismissed = get_user_meta( $user_id, self::META_KEY, true );
		$dismissed = is_array( $dismissed ) ? $dismissed : array();
		$key       = (string) $key;

		if ( ! in_array( $key, $dismissed, true ) ) {
			$dismissed[] = $key;
			update_user_meta( $user_id, self::META_KEY, $dismissed );
		}
	}

	/**
	 * Handle the "dismiss this notice" ajax request fired by admin-actions.js.
	 *
	 * @return void
	 */
	public function handle_ajax() {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to dismiss this notice.', 'wakalang' ) ), 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by check_ajax_referer() above.
		$key = isset( $_POST['notice'] ) ? sanitize_key( wp_unslash( $_POST['notice'] ) ) : '';

		if ( '' === $key ) {
			wp_send_json_error( array( 'message' => __( 'Missing notice key.', 'wakalang' ) ), 400 );
		}

		$this->dismiss( $key );

		wp_send_json_success();
	}

	/**
	 * The data attributes an is-dismissible notice needs so admin-actions.js can
	 * persist a click on its native dismiss button. `data-ajax-url` / `data-nonce`
	 * match the convention {@see PostTranslationMetaBox::render_translation_search()}
	 * already established for a JS widget's admin-ajax config.
	 *
	 * @param string $key Notice key.
	 * @return string Escaped HTML attribute fragment.
	 */
	public function data_attributes( $key ) {
		return sprintf(
			'data-wakalang-notice="%1$s" data-ajax-url="%2$s" data-nonce="%3$s"',
			esc_attr( $key ),
			esc_url( admin_url( 'admin-ajax.php' ) ),
			esc_attr( wp_create_nonce( self::NONCE_ACTION ) )
		);
	}
}
