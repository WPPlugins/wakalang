<?php
/**
 * Admin UI to duplicate a synced pattern for another language.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

use WakaLang\Application\SyncedPatternDuplicateService;
use WakaLang\Language\LanguageRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Renders duplicate actions on the `wp_block` edit screen and handles the
 * admin-post duplicate request.
 */
class SyncedPatternDuplicatePanel {

	const ACTION = 'wakalang_duplicate_synced_pattern';
	const NONCE  = 'wakalang_duplicate_synced_pattern';

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $languages;

	/**
	 * Pattern duplicate service.
	 *
	 * @var SyncedPatternDuplicateService
	 */
	private $duplicator;

	/**
	 * Constructor.
	 *
	 * @param LanguageRepository            $languages  Language registry.
	 * @param SyncedPatternDuplicateService $duplicator Duplicate service.
	 */
	public function __construct( LanguageRepository $languages, SyncedPatternDuplicateService $duplicator ) {
		$this->languages  = $languages;
		$this->duplicator = $duplicator;
	}

	/**
	 * Register meta box and admin-post handler.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_duplicate' ) );
	}

	/**
	 * Register the side meta box on wp_block edit screens.
	 *
	 * @return void
	 */
	public function add_meta_box() {
		add_meta_box(
			'wakalang-synced-pattern-duplicate',
			__( 'WakaLang language copy', 'wakalang' ),
			array( $this, 'render' ),
			'wp_block',
			'side',
			'default'
		);
	}

	/**
	 * Render duplicate links for each non-default language.
	 *
	 * @param \WP_Post $post Current post.
	 * @return void
	 */
	public function render( $post ) {
		if ( 'wp_block' !== $post->post_type ) {
			return;
		}

		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}

		$targets = array();
		foreach ( $this->languages->enabled() as $language ) {
			if ( ! $language->is_default() ) {
				$targets[] = $language;
			}
		}

		if ( empty( $targets ) ) {
			echo '<p class="description">' . esc_html__( 'Add another enabled language to create a copy for it.', 'wakalang' ) . '</p>';
			return;
		}

		echo '<p class="description">' . esc_html__( 'Duplicate this synced pattern, translate the copy, then map it under Settings → Navigation menus.', 'wakalang' ) . '</p>';
		echo '<ul>';
		foreach ( $targets as $language ) {
			$url = wp_nonce_url(
				admin_url(
					'admin-post.php?action=' . self::ACTION . '&post_id=' . (int) $post->ID . '&language=' . rawurlencode( $language->code() )
				),
				self::NONCE,
				'_wpnonce'
			);
			echo '<li><a class="button button-secondary" href="' . esc_url( $url ) . '">';
			/* translators: %s: language display name. */
			echo esc_html( sprintf( __( 'Create %s copy', 'wakalang' ), $language->display_name() ) );
			echo '</a></li>';
		}
		echo '</ul>';
	}

	/**
	 * Handle the admin-post duplicate action.
	 *
	 * @return void
	 */
	public function handle_duplicate() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'You are not allowed to duplicate patterns.', 'wakalang' ) );
		}

		check_admin_referer( self::NONCE );

		$post_id = isset( $_GET['post_id'] ) ? absint( $_GET['post_id'] ) : 0;
		$code    = isset( $_GET['language'] ) ? sanitize_key( wp_unslash( (string) $_GET['language'] ) ) : '';

		$result = $this->duplicator->duplicate_for_language( $post_id, $code );
		if ( is_wp_error( $result ) ) {
			wp_die( esc_html( $result->get_error_message() ) );
		}

		wp_safe_redirect( get_edit_post_link( $result, 'raw' ) );
		exit;
	}
}
