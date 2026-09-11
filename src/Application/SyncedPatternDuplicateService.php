<?php
/**
 * Duplicates a synced pattern (wp_block) for another language's editing workflow.
 *
 * @package WakaLang
 */

namespace WakaLang\Application;

defined( 'ABSPATH' ) || exit;

/**
 * Creates a new `wp_block` post copied from a source pattern. Does not link the
 * copy into WakaLang translation groups — administrators map refs in Settings.
 */
class SyncedPatternDuplicateService {

	/**
	 * Duplicate a synced pattern for manual translation.
	 *
	 * @param int    $source_id Source wp_block post id.
	 * @param string $language_code Target language code (used in the title suffix).
	 * @return int|\WP_Error New post id or error.
	 */
	public function duplicate_for_language( $source_id, $language_code ) {
		$source_id = (int) $source_id;
		$source    = get_post( $source_id );

		if ( ! is_object( $source ) || 'wp_block' !== $source->post_type ) {
			return new \WP_Error( 'wakalang_invalid_pattern', __( 'Synced pattern not found.', 'wakalang' ) );
		}

		if ( ! current_user_can( 'edit_post', $source_id ) ) {
			return new \WP_Error( 'wakalang_cannot_duplicate_pattern', __( 'You are not allowed to duplicate this pattern.', 'wakalang' ) );
		}

		$language_code = sanitize_key( (string) $language_code );
		$title         = $source->post_title;
		if ( '' === $title ) {
			/* translators: %d: wp_block post id. */
			$title = sprintf( __( 'Pattern #%d', 'wakalang' ), $source_id );
		}

		/* translators: 1: original pattern title, 2: language code. */
		$new_title = sprintf( __( '%1$s (%2$s copy)', 'wakalang' ), $title, $language_code );

		$new_id = wp_insert_post(
			array(
				'post_type'    => 'wp_block',
				'post_status'  => 'publish',
				'post_title'   => $new_title,
				'post_content' => $source->post_content,
			),
			true
		);

		if ( is_wp_error( $new_id ) ) {
			return $new_id;
		}

		return (int) $new_id;
	}
}
