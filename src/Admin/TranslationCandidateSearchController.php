<?php
/**
 * Admin-ajax endpoint backing the translation-candidate search UI.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

use WakaLang\Translation\TranslationCandidateFinder;

defined( 'ABSPATH' ) || exit;

/**
 * Handles the post-editor "search for a translation target" request (issue
 * #282). Kept on admin-ajax.php rather than the `wakalang/v1` REST namespace:
 * this is an admin-only, WP-6.4-floor feature, and docs/AI_NATIVE.md reserves
 * new `wakalang/v1` surface for the Abilities/MCP-facing (WP 6.9+) layer.
 * Mirrors the nonce/capability/admin-ajax shape already used by Pro's
 * PostAiTranslationPanel.
 */
class TranslationCandidateSearchController {

	const AJAX_ACTION  = 'wakalang_search_translation_candidates';
	const NONCE_ACTION = 'wakalang_search_translation_candidates';

	/**
	 * Candidate search logic.
	 *
	 * @var TranslationCandidateFinder
	 */
	private $finder;

	/**
	 * Constructor.
	 *
	 * @param TranslationCandidateFinder $finder Candidate search logic.
	 */
	public function __construct( TranslationCandidateFinder $finder ) {
		$this->finder = $finder;
	}

	/**
	 * Hook the ajax action.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( $this, 'handle_ajax' ) );
	}

	/**
	 * Handle the search request: verify the nonce/capability, run the search,
	 * and send the shaped candidate list as JSON.
	 *
	 * @return void
	 */
	public function handle_ajax() {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );

		$exclude = (int) $this->post_key( 'exclude', '0' );

		$authorized = $exclude > 0 ? current_user_can( 'edit_post', $exclude ) : current_user_can( 'edit_posts' );
		if ( ! $authorized ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to search for posts.', 'wakalang' ) ), 403 );
		}

		$candidates = $this->finder->search(
			array(
				'search'           => trim( sanitize_text_field( $this->post_key( 'search' ) ) ),
				'language'         => sanitize_key( $this->post_key( 'language' ) ),
				'post_type'        => sanitize_key( $this->post_key( 'post_type' ) ),
				'status'           => sanitize_key( $this->post_key( 'status' ) ),
				'exclude'          => $exclude,
				'current_language' => sanitize_key( $this->post_key( 'current_language' ) ),
			)
		);

		wp_send_json_success( array( 'candidates' => $candidates ) );
	}

	/**
	 * Read and unslash one $_POST field, or a fallback when it is absent.
	 *
	 * @param string $name     Field name.
	 * @param string $fallback Value when the field is absent.
	 * @return string
	 */
	private function post_key( $name, $fallback = '' ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by check_ajax_referer() in handle_ajax().
		if ( ! isset( $_POST[ $name ] ) ) {
			return $fallback;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by check_ajax_referer() in handle_ajax().
		$value = wp_unslash( $_POST[ $name ] );

		return is_string( $value ) ? $value : $fallback;
	}
}
