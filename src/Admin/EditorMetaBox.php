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
	 * Enqueue scoped styling for the grouped sidebar UI.
	 *
	 * @return void
	 */
	public function enqueue_styles() {
		wp_register_style(
			self::STYLE_HANDLE,
			false,
			array(),
			defined( 'WAKALANG_VERSION' ) ? WAKALANG_VERSION : false
		);
		wp_enqueue_style( self::STYLE_HANDLE );
		wp_add_inline_style(
			self::STYLE_HANDLE,
			implode(
				'',
				array(
					'#wakalang .inside{padding:0 12px 12px;}',
					'#wakalang .wakalang-editor-section{padding:14px 0 16px;border-top:1px solid #dcdcde;}',
					'#wakalang .wakalang-editor-section:first-child{border-top:0;padding-top:6px;}',
					'#wakalang .wakalang-editor-section-title{margin:0 0 12px;font-size:14px;line-height:1.35;font-weight:700;color:#1d2327;}',
					'#wakalang .wakalang-editor-section-title::before{content:"";display:inline-block;width:4px;height:1.05em;margin-right:8px;vertical-align:-2px;background:#3858e9;border-radius:2px;}',
					'#wakalang .wakalang-editor-section p:first-child{margin-top:0;}',
					'#wakalang .wakalang-editor-section p:last-child{margin-bottom:0;}',
					'#wakalang .wakalang-editor-section label strong{font-size:13px;line-height:1.4;}',
					'#wakalang .wakalang-editor-section .description{font-size:13px;line-height:1.55;}',
					'#wakalang .wakalang-link-existing-post{margin-top:12px;padding-top:10px;border-top:1px dashed #c3c4c7;}',
					'#wakalang .wakalang-link-existing-post summary{font-size:13px;font-weight:600;cursor:pointer;}',
					'#wakalang .wakalang-translation-flag{font-size:16px;line-height:1.4;text-decoration:none;}',
					'#wakalang .wakalang-translation-needs-update{padding:8px 10px;}',
					'#wakalang .wakalang-translation-needs-update__badge{display:inline-block;padding:1px 6px;border-radius:3px;background:#fcf0c8;color:#4f3500;font-size:11px;font-weight:600;line-height:1.5;text-transform:uppercase;}',
					'#wakalang .wakalang-source-change-diff{margin:8px 0 0;padding:8px 10px;border:1px solid #dcdcde;border-radius:2px;}',
					'#wakalang .wakalang-source-change-diff summary{cursor:pointer;font-weight:600;font-size:12px;}',
					'#wakalang .wakalang-source-change-diff p{margin:8px 0 0;font-size:12px;line-height:1.5;}',
					'#wakalang .wakalang-source-change-diff__added ins,#wakalang .wakalang-source-change-diff__changed ins{background:#d1f7c4;text-decoration:none;}',
					'#wakalang .wakalang-source-change-diff__removed del,#wakalang .wakalang-source-change-diff__changed del{background:#fbe3e1;}',
				)
			)
		);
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
