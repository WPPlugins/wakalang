<?php
/**
 * Admin-ajax endpoint backing the term-editor translation-candidate search UI.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

use WakaLang\Translation\TermCandidateFinder;

defined( 'ABSPATH' ) || exit;

/**
 * Handles the term-editor "search for a translation target" request (issue
 * #442), mirroring {@see TranslationCandidateSearchController} (posts). Kept
 * on admin-ajax.php for the same reason: an admin-only, WP-6.4-floor feature.
 */
class TermTranslationCandidateSearchController {

	const AJAX_ACTION  = 'wakalang_search_term_translation_candidates';
	const NONCE_ACTION = 'wakalang_search_term_translation_candidates';

	/**
	 * Candidate search logic.
	 *
	 * @var TermCandidateFinder
	 */
	private $finder;

	/**
	 * Constructor.
	 *
	 * @param TermCandidateFinder $finder Candidate search logic.
	 */
	public function __construct( TermCandidateFinder $finder ) {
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

		$authorized = $exclude > 0 ? current_user_can( 'edit_term', $exclude ) : current_user_can( 'manage_categories' );
		if ( ! $authorized ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to search for terms.', 'wakalang' ) ), 403 );
		}

		$candidates = $this->finder->search(
			array(
				'search'           => trim( sanitize_text_field( $this->post_key( 'search' ) ) ),
				'language'         => sanitize_key( $this->post_key( 'language' ) ),
				'taxonomy'         => sanitize_key( $this->post_key( 'taxonomy' ) ),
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

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verified by check_ajax_referer(); callers apply field-specific sanitization after this scalar helper returns.
		$value = wp_unslash( $_POST[ $name ] );

		return is_string( $value ) ? $value : $fallback;
	}
}
