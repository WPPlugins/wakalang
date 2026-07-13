<?php
/**
 * Tracks when translated posts need a manual update after source edits.
 *
 * @package WakaLang
 */

namespace WakaLang\Translation;

use WakaLang\Language\LanguageRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Maintains the Free translation-freshness marker.
 */
class TranslationFreshnessTracker {

	const APPROVE_ACTION = 'wakalang_approve_translation_update';
	const APPROVE_NONCE  = 'wakalang_approve_translation_update';

	/**
	 * Translation links repository.
	 *
	 * @var TranslationRepository
	 */
	private $translations;

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $languages;

	/**
	 * Constructor.
	 *
	 * @param TranslationRepository $translations Translation links repository.
	 * @param LanguageRepository    $languages    Language registry.
	 */
	public function __construct( TranslationRepository $translations, LanguageRepository $languages ) {
		$this->translations = $translations;
		$this->languages    = $languages;
	}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'save_post', array( $this, 'handle_save_post' ), 20, 3 );
		add_action( 'admin_post_' . self::APPROVE_ACTION, array( $this, 'handle_approve' ) );
	}

	/**
	 * React to a real post content save.
	 *
	 * @param int      $post_id Post id.
	 * @param \WP_Post $post    Saved post object.
	 * @param bool     $update  Whether this is an existing post update.
	 * @return void
	 */
	public function handle_save_post( $post_id, $post = null, $update = true ) {
		unset( $update );
		$post_id = (int) $post_id;

		if ( ! $this->should_track( $post_id ) ) {
			return;
		}

		$post = is_object( $post ) ? $post : get_post( $post_id );
		if ( ! is_object( $post ) ) {
			return;
		}

		$link = $this->translations->find_for_object( 'post', $post_id );
		if ( null === $link ) {
			return;
		}

		$hash         = self::hash_post( $post );
		$stored_hash  = $link->content_hash();
		$hash_changed = null !== $stored_hash && $stored_hash !== $hash;

		$this->translations->update_content_hash( 'post', $post_id, $hash );

		if ( ! $hash_changed || $link->language_code() !== $this->languages->default_code() ) {
			return;
		}

		$this->translations->mark_group_siblings_needs_update( $link->group_id(), 'post', $post_id );
	}

	/**
	 * Admin action: mark one translation as current.
	 *
	 * @return void
	 */
	public function handle_approve() {
		check_admin_referer( self::APPROVE_NONCE );

		$post_id = isset( $_GET['post'] ) ? (int) $_GET['post'] : 0;

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'wakalang' ) );
		}

		$this->translations->clear_needs_update( 'post', $post_id );

		$redirect = get_edit_post_link( $post_id, 'url' );
		wp_safe_redirect( $redirect ? $redirect : admin_url() );
		exit;
	}

	/**
	 * Build an approval URL for the given post.
	 *
	 * @param int $post_id Post id.
	 * @return string
	 */
	public static function approve_url( $post_id ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => self::APPROVE_ACTION,
					'post'   => (int) $post_id,
				),
				admin_url( 'admin-post.php' )
			),
			self::APPROVE_NONCE
		);
	}

	/**
	 * Hash the source fields that define a substantive content change.
	 *
	 * @param \WP_Post|object $post Post object.
	 * @return string
	 */
	public static function hash_post( $post ) {
		$title   = isset( $post->post_title ) ? (string) $post->post_title : '';
		$content = isset( $post->post_content ) ? (string) $post->post_content : '';

		return hash( 'sha256', wp_json_encode( array( $title, $content ) ) );
	}

	/**
	 * Whether the save event is eligible for freshness checks.
	 *
	 * @param int $post_id Post id.
	 * @return bool
	 */
	private function should_track( $post_id ) {
		if ( $post_id < 1 ) {
			return false;
		}

		if ( function_exists( 'wp_is_post_autosave' ) && wp_is_post_autosave( $post_id ) ) {
			return false;
		}

		if ( wp_is_post_revision( $post_id ) ) {
			return false;
		}

		return true;
	}
}
