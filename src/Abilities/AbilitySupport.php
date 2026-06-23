<?php
/**
 * Shared helpers for WakaLang ability providers.
 *
 * @package WakaLang
 */

namespace WakaLang\Abilities;

defined( 'ABSPATH' ) || exit;

/**
 * Cross-cutting helpers for the `wakalang/*` ability providers.
 *
 * The WordPress Abilities API `permission_callback` returns a **bool** (unlike the
 * REST `true|WP_Error` contract), so capability gating lives here as a bool-returning
 * closure factory shared by every provider — the `current_user_can()` logic stays in
 * one place while the return shape matches the abilities contract.
 */
trait AbilitySupport {

	/**
	 * A bool-returning permission callback that gates on a capability.
	 *
	 * @param string $capability Required capability (e.g. `manage_options`).
	 * @return callable fn(mixed $input = null): bool
	 */
	protected function require_capability( $capability ) {
		return static function ( $input = null ) use ( $capability ) {
			unset( $input );

			return current_user_can( $capability );
		};
	}

	/**
	 * A bool-returning permission callback that gates on a per-object capability.
	 *
	 * Reads the object id from the ability input (e.g. `post_id`) and passes it to
	 * {@see current_user_can()}, so `edit_post`-style meta capabilities resolve
	 * against the specific object the agent is acting on.
	 *
	 * @param string $capability Required capability (e.g. `edit_post`).
	 * @param string $id_key     Input key holding the object id.
	 * @return callable fn(mixed $input = null): bool
	 */
	protected function require_capability_for( $capability, $id_key ) {
		return static function ( $input = null ) use ( $capability, $id_key ) {
			$input = is_array( $input ) ? $input : array();
			$id    = isset( $input[ $id_key ] ) ? (int) $input[ $id_key ] : 0;

			return current_user_can( $capability, $id );
		};
	}
}
