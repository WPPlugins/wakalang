<?php
/**
 * Unified WakaLang post-editor meta box.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

use WakaLang\Infrastructure\TranslatablePostTypes;

defined( 'ABSPATH' ) || exit;

/**
 * Groups the WakaLang editor UI into one sidebar box while keeping the
 * underlying save handlers split by feature.
 */
class EditorMetaBox {

	const STYLE_HANDLE = 'wakalang-editor';

	/**
	 * Translation UI.
	 *
	 * @var PostTranslationMetaBox
	 */
	private $translations;

	/**
	 * Category UI.
	 *
	 * @var PostCategoryMetaBox
	 */
	private $categories;

	/**
	 * SEO UI.
	 *
	 * @var SeoMetaBox
	 */
	private $seo;

	/**
	 * Translatable post types.
	 *
	 * @var TranslatablePostTypes
	 */
	private $translatable_post_types;

	/**
	 * Whether the Gutenberg translation sidebar is available in this core.
	 *
	 * @var bool
	 */
	private $translation_sidebar_available;

	/**
	 * Constructor.
	 *
	 * @param PostTranslationMetaBox     $translations Translation meta box.
	 * @param PostCategoryMetaBox        $categories   Category meta box.
	 * @param SeoMetaBox                 $seo          SEO meta box.
	 * @param TranslatablePostTypes|null $translatable_post_types Supported post types.
	 * @param bool|null                  $translation_sidebar_available Whether the
	 *                                                                   Abilities-backed
	 *                                                                   sidebar is available.
	 */
	public function __construct( PostTranslationMetaBox $translations, PostCategoryMetaBox $categories, SeoMetaBox $seo, ?TranslatablePostTypes $translatable_post_types = null, ?bool $translation_sidebar_available = null ) {
		$this->translations                  = $translations;
		$this->categories                    = $categories;
		$this->seo                           = $seo;
		$this->translatable_post_types       = $translatable_post_types ? $translatable_post_types : new TranslatablePostTypes( new \WakaLang\Infrastructure\Options() );
		$this->translation_sidebar_available = null !== $translation_sidebar_available
			? $translation_sidebar_available
			: function_exists( 'wp_get_ability' );
	}

	/**
	 * Hook the unified visible meta box.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_styles' ) );
	}

	/**
	 * Register one WakaLang meta box on supported post types.
	 *
	 * @return void
	 */
	public function add_meta_box() {
		foreach ( $this->translatable_post_types->all() as $post_type ) {
			add_meta_box(
				'wakalang',
				__( 'WakaLang', 'wakalang' ),
				array( $this, 'render' ),
				$post_type,
				'side'
			);
		}
	}

	/**
	 * Render the grouped editor UI.
	 *
	 * @param \WP_Post $post Current post.
	 * @return void
	 */
	public function render( $post ) {
		// Gutenberg has a native translation panel (Issue #713). Keep the PHP
		// section for the classic editor, where it remains the fallback UI, but do
		// not render a second translation surface inside the block editor's legacy
		// meta-box area. SEO and category sections remain available here because
		// their native replacements are outside this issue's scope.
		if ( ! $this->is_block_editor_post( $post ) ) {
			$this->render_section(
				'wakalang-translations',
				__( 'Translations', 'wakalang' ),
				array( $this->translations, 'render' ),
				$post
			);
		}

		$this->render_section(
			'wakalang-seo-meta',
			__( 'SEO', 'wakalang' ),
			array( $this->seo, 'render' ),
			$post
		);

		if ( 'post' === get_post_type( $post ) ) {
			$this->render_section(
				'wakalang-categories',
				__( 'Categories', 'wakalang' ),
				array( $this->categories, 'render' ),
				$post
			);
		}

		if ( $this->is_block_editor_post( $post ) ) {
			$this->translations->render_addon_extensions( $post );
		}
	}

	/**
	 * Enqueue the stylesheet for the grouped sidebar UI.
	 *
	 * @return void
	 */
	public function enqueue_styles() {
		wp_register_style(
			self::STYLE_HANDLE,
			plugins_url( 'assets/admin/editor-meta-box.css', WAKALANG_PLUGIN_FILE ),
			array(),
			defined( 'WAKALANG_VERSION' ) ? WAKALANG_VERSION : false
		);
		wp_enqueue_style( self::STYLE_HANDLE );
	}

	/**
	 * Render a grouped section.
	 *
	 * @param string   $id       Section id.
	 * @param string   $heading  Section heading.
	 * @param callable $callback Renderer.
	 * @param \WP_Post $post     Current post.
	 * @return void
	 */
	private function render_section( $id, $heading, $callback, $post ) {
		printf(
			'<section id="%1$s" class="wakalang-editor-section"><h3 class="wakalang-editor-section-title">%2$s</h3><div class="wakalang-editor-section-body">',
			esc_attr( $id ),
			esc_html( $heading )
		);

		call_user_func( $callback, $post );

		echo '</div></section>';
	}

	/**
	 * Whether the current post is being rendered by the block editor.
	 *
	 * The core helper is feature-detected so the PHP 7.4 / WordPress 6.4 floor
	 * and the DB-less unit stubs remain safe if the helper is unavailable.
	 *
	 * @param mixed $post Current post.
	 * @return bool
	 */
	private function is_block_editor_post( $post ) {
		return $this->translation_sidebar_available
			&& function_exists( 'use_block_editor_for_post' )
			&& use_block_editor_for_post( $post );
	}
}
