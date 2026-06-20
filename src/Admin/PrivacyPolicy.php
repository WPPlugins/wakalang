<?php
/**
 * Privacy policy guide content.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the default privacy policy template text for WakaLang.
 */
class PrivacyPolicy {

	/**
	 * Register the privacy policy content with WordPress.
	 *
	 * @return void
	 */
	public function register() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		wp_add_privacy_policy_content(
			'WakaLang',
			wp_kses_post( $this->content() )
		);
	}

	/**
	 * Build the privacy policy template.
	 *
	 * @return string
	 */
	public function content() {
		$cookie_name = '<code>wakalang_preferred_language</code>';

		$intro = sprintf(
			// translators: %s is the privacy-policy cookie name wrapped in <code> tags.
			__( 'WakaLang uses a first-party cookie named %s when a visitor explicitly chooses a language.', 'wakalang' ),
			$cookie_name
		);

		// translators: %s is the privacy-policy cookie name wrapped in <code> tags.
		$cookie_label = sprintf( __( 'Cookie name: %s', 'wakalang' ), $cookie_name );

		$content  = '<p>' . $intro . '</p>';
		$content .= '<p>' . __( 'The cookie stores the selected language code so the site can remember that choice on later visits. By default, the cookie expires after one year.', 'wakalang' ) . '</p>';
		$content .= '<ul>';
		$content .= '<li>' . __( 'Cookie purpose: remember the visitor\'s language preference.', 'wakalang' ) . '</li>';
		$content .= '<li>' . $cookie_label . '</li>';
		$content .= '<li>' . __( 'Cookie data: the selected language code only.', 'wakalang' ) . '</li>';
		$content .= '<li>' . __( 'Cookie lifetime: up to one year.', 'wakalang' ) . '</li>';
		$content .= '</ul>';
		$content .= '<p>' . __( 'WakaLang does not send personal data to external services, telemetry, tracking systems, or license-check endpoints in its default configuration. No external communication happens unless an administrator explicitly enables an optional feature that requires it.', 'wakalang' ) . '</p>';

		return $content;
	}
}
