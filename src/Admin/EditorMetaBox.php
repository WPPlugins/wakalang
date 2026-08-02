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
	 * Constructor.
	 *
	 * @param PostTranslationMetaBox     $translations Translation meta box.
	 * @param PostCategoryMetaBox        $categories   Category meta box.
	 * @param SeoMetaBox                 $seo          SEO meta box.
	 * @param TranslatablePostTypes|null $translatable_post_types Supported post types.
	 */
	public function __construct( PostTranslationMetaBox $translations, PostCategoryMetaBox $categories, SeoMetaBox $seo, ?TranslatablePostTypes $translatable_post_types = null ) {
		$this->translations            = $translations;
		$this->categories              = $categories;
		$this->seo                     = $seo;
		$this->translatable_post_types = $translatable_post_types ? $translatable_post_types : new TranslatablePostTypes( new \WakaLang\Infrastructure\Options() );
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
		$this->render_section(
			'wakalang-translations',
			__( 'Translations', 'wakalang' ),
			array( $this->translations, 'render' ),
			$post
		);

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
}
