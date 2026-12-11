<?php
/**
 * Settings API registration for the General, Switcher, SEO & hreflang, and
 * Content & queries sidebar sections.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the `add_settings_section()` / `add_settings_field()` calls for
 * the four sidebar sections whose fields are all plain selects, checkboxes,
 * or the post-type checklist — i.e. every field {@see FieldMarkup} renders.
 * Split out of {@see \WakaLang\Admin\SettingsPage::register_settings()}: the
 * Settings API page/section slugs and field keys are unchanged, so this is a
 * pure relocation of the wiring for these four sections.
 */
class SimpleSectionsRegistrar {

	/**
	 * Shared field-body renderer.
	 *
	 * @var FieldMarkup
	 */
	private $fields;

	/**
	 * Constructor.
	 *
	 * @param FieldMarkup $fields Shared field-body renderer.
	 */
	public function __construct( FieldMarkup $fields ) {
		$this->fields = $fields;
	}

	/**
	 * Register the General section's fields.
	 *
	 * @param string $page               Settings API page slug.
	 * @param string $section            Settings API section id.
	 * @param bool   $markdown_renderer  Whether Markdown Renderer for GitHub is active
	 *                                   (url_mode moves to its own section when true).
	 * @return void
	 */
	public function register_general( $page, $section, $markdown_renderer ) {
		add_settings_section( $section, __( 'General', 'wakalang' ), '__return_false', $page );

		if ( ! $markdown_renderer ) {
			add_settings_field(
				'url_mode',
				__( 'URL mode', 'wakalang' ),
				array( $this->fields, 'render_url_mode_field' ),
				$page,
				$section
			);
		}

		add_settings_field(
			'fallback_mode',
			__( 'Fallback when no translation exists', 'wakalang' ),
			array( $this->fields, 'render_fallback_field' ),
			$page,
			$section
		);

		add_settings_field(
			'detect_browser_language_on_root',
			__( 'Detect browser language on the site root', 'wakalang' ),
			array( $this->fields, 'render_checkbox_field' ),
			$page,
			$section,
			array( 'key' => 'detect_browser_language_on_root' )
		);

		add_settings_field(
			'enable_locale_switch',
			__( 'Switch site language to match the URL', 'wakalang' ),
			array( $this->fields, 'render_checkbox_field' ),
			$page,
			$section,
			array(
				'key'         => 'enable_locale_switch',
				'description' => __( 'Load theme and plugin translations, dates and numbers in the language of the current URL prefix (e.g. /en/ uses English).', 'wakalang' ),
			)
		);

		add_settings_field(
			'store_preferred_language_cookie',
			__( 'Remember the visitor\'s chosen language (cookie)', 'wakalang' ),
			array( $this->fields, 'render_checkbox_field' ),
			$page,
			$section,
			array( 'key' => 'store_preferred_language_cookie' )
		);

		add_settings_field(
			'language_suggestion_banner_enabled',
			__( 'Suggest another language at the top of the page', 'wakalang' ),
			array( $this->fields, 'render_checkbox_field' ),
			$page,
			$section,
			array(
				'key'         => 'language_suggestion_banner_enabled',
				'description' => __( 'When the visitor\'s browser language differs from the page and a translation exists, show a small bar offering that translation. The visitor\'s browser (JavaScript) decides whether to show it — no automatic redirect, and page caching keeps working. The message text can be translated per language on the Tools → String translations screen.', 'wakalang' ),
			)
		);

		add_settings_field(
			'delete_data_on_uninstall',
			__( 'Delete all WakaLang data on uninstall', 'wakalang' ),
			array( $this->fields, 'render_checkbox_field' ),
			$page,
			$section,
			array( 'key' => 'delete_data_on_uninstall' )
		);

		add_settings_field(
			'wpml_compat',
			__( 'WPML compatibility', 'wakalang' ),
			array( $this->fields, 'render_wpml_compat_field' ),
			$page,
			$section
		);
	}

	/**
	 * Register the Language switcher section's fields.
	 *
	 * @param string $page    Settings API page slug.
	 * @param string $section Settings API section id.
	 * @return void
	 */
	public function register_switcher( $page, $section ) {
		add_settings_section( $section, __( 'Language switcher', 'wakalang' ), '__return_false', $page );

		add_settings_field(
			'show_switcher',
			__( 'Show language switcher', 'wakalang' ),
			array( $this->fields, 'render_checkbox_field' ),
			$page,
			$section,
			array(
				'key'         => 'show_switcher',
				'description' => __( 'Globally show or hide the language switcher (shortcode, block and template function) without removing where it is placed.', 'wakalang' ),
			)
		);

		add_settings_field(
			'switcher_display_mode',
			__( 'Language switcher display', 'wakalang' ),
			array( $this->fields, 'render_switcher_display_mode_field' ),
			$page,
			$section
		);

		add_settings_field(
			'switcher_flag_style',
			__( 'Flag style', 'wakalang' ),
			array( $this->fields, 'render_switcher_flag_style_field' ),
			$page,
			$section
		);

		add_settings_field(
			'switcher_flag_english',
			__( 'Flag for English', 'wakalang' ),
			array( $this->fields, 'render_switcher_flag_english_field' ),
			$page,
			$section
		);

		add_settings_field(
			'switcher_style',
			__( 'Language switcher style', 'wakalang' ),
			array( $this->fields, 'render_switcher_style_field' ),
			$page,
			$section
		);

		add_settings_field(
			'switcher_location',
			__( 'Language switcher position', 'wakalang' ),
			array( $this->fields, 'render_switcher_location_field' ),
			$page,
			$section
		);

		add_settings_field(
			'admin_bar_language_menu_enabled',
			__( 'Show admin bar language menu', 'wakalang' ),
			array( $this->fields, 'render_checkbox_field' ),
			$page,
			$section,
			array(
				'key'         => 'admin_bar_language_menu_enabled',
				'description' => __( 'Show the current language in the WordPress admin bar, with a submenu linking to other language versions on the front end. Independent of the "Show language switcher" setting.', 'wakalang' ),
			)
		);
	}

	/**
	 * Register the SEO & hreflang section's fields.
	 *
	 * @param string $page    Settings API page slug.
	 * @param string $section Settings API section id.
	 * @return void
	 */
	public function register_seo( $page, $section ) {
		add_settings_section( $section, __( 'SEO & hreflang', 'wakalang' ), '__return_false', $page );

		add_settings_field(
			'enable_x_default',
			__( 'Emit hreflang x-default', 'wakalang' ),
			array( $this->fields, 'render_checkbox_field' ),
			$page,
			$section,
			array( 'key' => 'enable_x_default' )
		);

		add_settings_field(
			'x_default_url',
			__( 'hreflang x-default URL', 'wakalang' ),
			array( $this->fields, 'render_x_default_url_field' ),
			$page,
			$section
		);

		add_settings_field(
			'sitemap_force_core_with_seo_plugin',
			__( 'Also emit the core sitemap alongside an SEO plugin', 'wakalang' ),
			array( $this->fields, 'render_checkbox_field' ),
			$page,
			$section,
			array(
				'key'         => 'sitemap_force_core_with_seo_plugin',
				'description' => __( 'An SEO plugin (Yoast, Rank Math) usually disables the WordPress core sitemap in favor of its own combined one, which has no notion of WakaLang languages. Enable this to keep the core per-language sitemap (/en/wp-sitemap.xml, etc.) running alongside it. After enabling, flush rewrite rules from the Tools page if the core sitemap URLs 404.', 'wakalang' ),
			)
		);

		add_settings_field(
			'emit_og_locale',
			__( 'Emit og:locale', 'wakalang' ),
			array( $this->fields, 'render_checkbox_field' ),
			$page,
			$section,
			array(
				'key'         => 'emit_og_locale',
				'description' => __( 'Output og:locale and og:locale:alternate meta tags for the current page\'s languages. Only applies when no SEO plugin (Yoast, Rank Math) is active — a detected SEO plugin already owns this output.', 'wakalang' ),
			)
		);
	}

	/**
	 * Register the Content & queries section's fields.
	 *
	 * @param string $page    Settings API page slug.
	 * @param string $section Settings API section id.
	 * @return void
	 */
	public function register_content( $page, $section ) {
		add_settings_section( $section, __( 'Content & queries', 'wakalang' ), '__return_false', $page );

		add_settings_field(
			'translatable_post_types',
			__( 'Translate additional public post types', 'wakalang' ),
			array( $this->fields, 'render_translatable_post_types_field' ),
			$page,
			$section
		);

		add_settings_field(
			'query_filter_enabled',
			__( 'Filter post listings by language', 'wakalang' ),
			array( $this->fields, 'render_checkbox_field' ),
			$page,
			$section,
			array(
				'key'         => 'query_filter_enabled',
				'description' => __( 'Limit the blog index, archives and search results to posts that belong in the current URL language (e.g. /en/ shows only English posts).', 'wakalang' ),
			)
		);

		add_settings_field(
			'query_filter_untagged',
			__( 'Posts with no language assigned', 'wakalang' ),
			array( $this->fields, 'render_query_filter_untagged_field' ),
			$page,
			$section
		);

		add_settings_field(
			'secondary_query_filter_enabled',
			__( 'Also filter widgets, blocks and other secondary queries', 'wakalang' ),
			array( $this->fields, 'render_checkbox_field' ),
			$page,
			$section,
			array(
				'key'         => 'secondary_query_filter_enabled',
				'description' => __( 'Extend the language scope to secondary post queries such as Recent Posts widgets and Latest Posts blocks, not just the main listing. Requires the option above to be enabled. A theme can keep a specific query showing every language with the wakalang_filter_secondary_queries filter.', 'wakalang' ),
			)
		);

		add_settings_field(
			'term_query_filter_enabled',
			__( 'Also filter category lists and tag clouds', 'wakalang' ),
			array( $this->fields, 'render_checkbox_field' ),
			$page,
			$section,
			array(
				'key'         => 'term_query_filter_enabled',
				'description' => __( 'Show only the current URL language\'s categories, tags and other terms in front-end term lists such as category lists and tag clouds, and count only that language\'s posts. Terms with no language assigned follow the setting above. Requires "Filter post listings by language". A theme can keep a specific list showing every language with the wakalang_filter_term_queries filter.', 'wakalang' ),
			)
		);

		add_settings_field(
			'missing_translation_mode',
			__( 'Untranslated page requests', 'wakalang' ),
			array( $this->fields, 'render_missing_translation_mode_field' ),
			$page,
			$section
		);

		add_settings_field(
			'translation_alias_redirect',
			__( 'Redirect to a translation with another slug', 'wakalang' ),
			array( $this->fields, 'render_translation_alias_redirect_field' ),
			$page,
			$section
		);

		add_settings_field(
			'not_found_language_fallback_enabled',
			__( 'Suggest another language on 404', 'wakalang' ),
			array( $this->fields, 'render_checkbox_field' ),
			$page,
			$section,
			array(
				'key'         => 'not_found_language_fallback_enabled',
				'description' => __( 'When a URL returns a 404 and the same content exists in another language, show a modest link to it. Never redirects automatically.', 'wakalang' ),
			)
		);
	}
}
