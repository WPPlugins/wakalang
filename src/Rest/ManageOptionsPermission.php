<?php
/**
 * Shared `manage_options` REST permission helper.
 *
 * @package WakaLang
 */

namespace WakaLang\Rest;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Cross-cutting `true|WP_Error` permission gate for the administrator-only
 * `wakalang/v1` controllers.
 *
 * The Abilities surface gates with a bool (`AbilitySupport::require_capability`);
 * REST's contract is `true|WP_Error`, so the same `manage_options` idiom lives
 * here once instead of being copy-pasted into every controller.
 */
trait ManageOptionsPermission {

	/**
	 * Allow the request only for users who can manage options.
	 *
	 * @param string $message Forbidden message (controller-specific copy).
	 * @return true|WP_Error
	 */
	protected function manage_options_or_error( $message ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error(
				'wakalang_rest_forbidden',
				$message,
				array( 'status' => rest_authorization_required_code() )
			);
		}

		return true;
	}
}
