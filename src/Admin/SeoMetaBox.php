<?php
/**
 * Post-editor SEO meta box.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

use WakaLang\Language\LanguageRepository;
use WakaLang\Seo\SeoMetaRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Lets editors manually manage WakaLang SEO title / meta description per post.
 *
 * This class does not self-register: its visible UI is rendered as a section of
 * the unified {@see EditorMetaBox}, and its save hook is wired centrally in
 * {@see \WakaLang\Plugin::boot()}.
 */
class SeoMetaBox {

	const NONCE = 'wakalang_seo_meta';

	/**
	 * POST field holding per-language values: `[code => [title, description]]`.
	 */
	const LANGUAGE_FIELD = 'wakalang_seo_language';

	/**
	 * Metadata repository.
	 *
	 * @var SeoMetaRepository
	 */
	private $repository;

	/**
	 * Language registry (labels for per-language fields), or null.
	 *
	 * @var LanguageRepository|null
	 */
	private $languages;

	/**
	 * Constructor.
	 *
	 * @param SeoMetaRepository       $repository Metadata repository.
	 * @param LanguageRepository|null $languages  Language registry for field labels.
	 */
	public function __construct( SeoMetaRepository $repository, ?LanguageRepository $languages = null ) {
		$this->repository = $repository;
		$this->languages  = $languages;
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

		$this->render_language_fields( $post_id );
	}

	/**
	 * Per-language fields for a post that serves several languages itself
	 * (Issue #1094). Nothing for an ordinary post.
	 *
	 * @param int $post_id Post id.
	 * @return void
	 */
	private function render_language_fields( $post_id ) {
		$codes = $this->repository->language_variants( $post_id );
		if ( empty( $codes ) ) {
			return;
		}

		echo '<p class="description">' . esc_html__( 'This post shows several languages. The fields above are for the default language. Fill in the fields below for the other languages; when they are empty, WakaLang leaves those pages to your SEO plugin.', 'wakalang' ) . '</p>';

		foreach ( $codes as $code ) {
			$label = $this->language_label( $code );
			$id    = 'wakalang-seo-' . sanitize_html_class( $code );

			// Issue #1124: the heading of the page in that language.
			echo '<p><label for="' . esc_attr( $id . '-post-title' ) . '"><strong>';
			/* translators: %s: language name. */
			echo esc_html( sprintf( __( 'Post title (%s)', 'wakalang' ), $label ) );
			echo '</strong></label><br />';
			printf(
				'<input type="text" class="widefat" id="%1$s" name="%2$s" value="%3$s" />',
				esc_attr( $id . '-post-title' ),
				esc_attr( self::LANGUAGE_FIELD . '[' . $code . '][post_title]' ),
				esc_attr( $this->repository->post_title_for_language( $post_id, $code ) )
			);
			echo '<br /><span class="description">' . esc_html__( 'Shown as the heading of this post on that language\'s page. When empty, the post\'s own title is shown.', 'wakalang' ) . '</span>';
			echo '</p>';

			echo '<p><label for="' . esc_attr( $id . '-title' ) . '"><strong>';
			/* translators: %s: language name. */
			echo esc_html( sprintf( __( 'SEO title (%s)', 'wakalang' ), $label ) );
			echo '</strong></label><br />';
			printf(
				'<input type="text" class="widefat" id="%1$s" name="%2$s" value="%3$s" />',
				esc_attr( $id . '-title' ),
				esc_attr( self::LANGUAGE_FIELD . '[' . $code . '][title]' ),
				esc_attr( $this->repository->title_for_language( $post_id, $code ) )
			);
			echo '</p>';

			echo '<p><label for="' . esc_attr( $id . '-description' ) . '"><strong>';
			/* translators: %s: language name. */
			echo esc_html( sprintf( __( 'Meta description (%s)', 'wakalang' ), $label ) );
			echo '</strong></label><br />';
			printf(
				'<textarea class="widefat" rows="4" id="%1$s" name="%2$s">%3$s</textarea>',
				esc_attr( $id . '-description' ),
				esc_attr( self::LANGUAGE_FIELD . '[' . $code . '][description]' ),
				esc_textarea( $this->repository->description_for_language( $post_id, $code ) )
			);
			echo '</p>';
		}
	}

	/**
	 * Display name of a language code.
	 *
	 * @param string $code Language code.
	 * @return string
	 */
	private function language_label( $code ) {
		$language = null !== $this->languages ? $this->languages->get( $code ) : null;

		return null !== $language ? $language->name() : $code;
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

		if ( array_key_exists( 'wakalang_seo_title', $post_data ) || array_key_exists( 'wakalang_meta_description', $post_data ) ) {
			$this->repository->save( (int) $post_id, $title, $description );
		}

		$this->save_language_fields( (int) $post_id, $post_data );
	}

	/**
	 * Persist per-language values, only for languages the post currently serves.
	 *
	 * @param int                 $post_id   Post id.
	 * @param array<string,mixed> $post_data Unslashed post data.
	 * @return void
	 */
	private function save_language_fields( $post_id, array $post_data ) {
		if ( ! isset( $post_data[ self::LANGUAGE_FIELD ] ) || ! is_array( $post_data[ self::LANGUAGE_FIELD ] ) ) {
			return;
		}

		$submitted = $post_data[ self::LANGUAGE_FIELD ];
		foreach ( $this->repository->language_variants( $post_id ) as $code ) {
			if ( ! isset( $submitted[ $code ] ) || ! is_array( $submitted[ $code ] ) ) {
				continue;
			}

			$this->repository->save_for_language(
				$post_id,
				$code,
				$this->scalar_post_value( $submitted[ $code ], 'title' ),
				$this->scalar_post_value( $submitted[ $code ], 'description' )
			);

			// Only when the field was sent, so an older form keeps the stored title.
			if ( array_key_exists( 'post_title', $submitted[ $code ] ) ) {
				$this->repository->save_post_title_for_language(
					$post_id,
					$code,
					$this->scalar_post_value( $submitted[ $code ], 'post_title' )
				);
			}
		}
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
			|| array_key_exists( 'wakalang_meta_description', $post_data )
			|| array_key_exists( self::LANGUAGE_FIELD, $post_data );
	}
}
