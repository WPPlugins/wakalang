<?php
/**
 * Post-editor SEO meta box.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

use WakaLang\Seo\SeoMetaRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Lets editors manually manage WakaLang SEO title / meta description per post.
 */
class SeoMetaBox {

	const NONCE = 'wakalang_seo_meta';

	/**
	 * Metadata repository.
	 *
	 * @var SeoMetaRepository
	 */
	private $repository;

	/**
	 * Constructor.
	 *
	 * @param SeoMetaRepository $repository Metadata repository.
	 */
	public function __construct( SeoMetaRepository $repository ) {
		$this->repository = $repository;
	}

	/**
	 * Hook into the post editor.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ) );
		add_action( 'save_post', array( $this, 'save' ) );
	}

	/**
	 * Register the meta box on supported post types.
	 *
	 * @return void
	 */
	public function add_meta_box() {
		foreach ( array( 'post', 'page' ) as $post_type ) {
			add_meta_box(
				'wakalang-seo-meta',
				__( 'WakaLang — SEO Meta', 'wakalang' ),
				array( $this, 'render' ),
				$post_type,
				'side'
			);
		}
	}

	/**
	 * Render the meta box.
	 *
	 * @param \WP_Post $post Current post.
	 * @return void
	 */
	public function render( $post ) {
		$post_id     = (int) $post->ID;
		$title       = $this->repository->title( $post_id );
		$description = $this->repository->description( $post_id );

		wp_nonce_field( self::NONCE, self::NONCE );

		echo '<p><label for="wakalang-seo-title"><strong>' . esc_html__( 'SEO title', 'wakalang' ) . '</strong></label><br />';
		printf(
			'<input type="text" class="widefat" id="wakalang-seo-title" name="wakalang_seo_title" value="%s" />',
			esc_attr( $title )
		);
		echo '</p>';

		echo '<p><label for="wakalang-meta-description"><strong>' . esc_html__( 'Meta description', 'wakalang' ) . '</strong></label><br />';
		printf(
			'<textarea class="widefat" rows="4" id="wakalang-meta-description" name="wakalang_meta_description">%s</textarea>',
			esc_textarea( $description )
		);
		echo '</p>';
	}

	/**
	 * Persist SEO meta fields on save.
	 *
	 * @param int $post_id Post id.
	 * @return void
	 */
	public function save( $post_id ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified inside should_save().
		$post_data = wp_unslash( $_POST );

		if ( ! $this->should_save( (int) $post_id, $post_data ) ) {
			return;
		}

		$title       = $this->scalar_post_value( $post_data, 'wakalang_seo_title' );
		$description = $this->scalar_post_value( $post_data, 'wakalang_meta_description' );

		$this->repository->save( (int) $post_id, $title, $description );
	}

	/**
	 * Read a scalar value from unslashed post data.
	 *
	 * @param array<string,mixed> $post_data Unslashed post data.
	 * @param string              $key       Field key.
	 * @return string
	 */
	private function scalar_post_value( array $post_data, $key ) {
		if ( ! isset( $post_data[ $key ] ) || ! is_scalar( $post_data[ $key ] ) ) {
			return '';
		}

		return (string) $post_data[ $key ];
	}

	/**
	 * Whether the save handler should act.
	 *
	 * @param int                 $post_id   Post id.
	 * @param array<string,mixed> $post_data Unslashed post data.
	 * @return bool
	 */
	public function should_save( $post_id, array $post_data ) {
		if ( empty( $post_data[ self::NONCE ] ) || ! wp_verify_nonce( sanitize_text_field( $post_data[ self::NONCE ] ), self::NONCE ) ) {
			return false;
		}

		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return false;
		}

		if ( wp_is_post_revision( (int) $post_id ) ) {
			return false;
		}

		if ( ! current_user_can( 'edit_post', (int) $post_id ) ) {
			return false;
		}

		return array_key_exists( 'wakalang_seo_title', $post_data )
			|| array_key_exists( 'wakalang_meta_description', $post_data );
	}
}
