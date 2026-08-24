<?php
/**
 * "Settings" admin screen.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

use WakaLang\Infrastructure\MenuLocations;
use WakaLang\Infrastructure\NavigationRefDetector;
use WakaLang\Infrastructure\NavigationRefs;
use WakaLang\Infrastructure\Options;
use WakaLang\Infrastructure\TranslatablePostTypes;
use WakaLang\Language\LanguageRepository;
use WakaLang\Support\ProFeatureGate;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the WakaLang settings screen via the WordPress Settings API.
 *
 * The settings screen is the natural host for Pro-aware behaviour (e.g. add-on
 * settings tabs), so it carries the feature gate. In the free edition every gate
 * is closed and no locked UI is rendered.
 */
class SettingsPage {

	use ProFeatureGate;

	const PAGE_SLUG     = 'wakalang-settings';
	const OPTION_GROUP  = 'wakalang_settings_group';
	const SECTION       = 'wakalang_settings_section';
	const GFMR_PAGE     = 'wakalang-settings-markdown-renderer';
	const GFMR_SECTION  = 'wakalang_markdown_renderer_section';
	const MENUS_PAGE    = 'wakalang-settings-menus';
	const TAB_GENERAL   = 'general';
	const TAB_MENUS     = 'navigation-menus';
	const TAB_GFMR      = 'markdown-renderer';
	const MENUS_SECTION = 'wakalang_menus_section';

	const SWITCHER_PAGE    = 'wakalang-settings-switcher';
	const SWITCHER_SECTION = 'wakalang_switcher_section';
	const SEO_PAGE         = 'wakalang-settings-seo';
	const SEO_SECTION      = 'wakalang_seo_section';
	const CONTENT_PAGE     = 'wakalang-settings-content';
	const CONTENT_SECTION  = 'wakalang_content_section';
	const TAB_SWITCHER     = 'switcher';
	const TAB_SEO          = 'seo';
	const TAB_CONTENT      = 'content';

	/**
	 * Filter name add-ons use to append their own sidebar sections.
	 *
	 * Historically declared as "settings tabs"; the settings screen is now a
	 * left sidebar, so an entry is a sidebar section. See docs/HOOKS.md.
	 */
	const SECTIONS_FILTER = 'wakalang_settings_tabs_list';

	/**
	 * Options gateway.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Language registry (for the per-language menu assignment table).
	 *
	 * @var LanguageRepository
	 */
	private $repository;

	/**
	 * Per-language menu-location assignment store.
	 *
	 * @var MenuLocations
	 */
	private $menu_locations;

	/**
	 * Per-language navigation-ref assignment store (block themes).
	 *
	 * @var NavigationRefs
	 */
	private $navigation_refs;

	/**
	 * Translatable post-type selector and resolver.
	 *
	 * @var TranslatablePostTypes
	 */
	private $translatable_post_types;

	/**
	 * Detects which navigation the site's core/navigation blocks reference.
	 *
	 * @var NavigationRefDetector
	 */
	private $navigation_detector;

	/**
	 * Memoised Free section registry for the current request.
	 *
	 * @var array<string, array{label: string, icon: string, settings_api_page: string, keys: string[]}>|null
	 */
	private $sections;

	/**
	 * Memoised, normalised sidebar entries (Free sections + add-on entries).
	 *
	 * @var array<string, array<string, mixed>>|null
	 */
	private $entries;

	/**
	 * Settings submenu hook suffix, captured so asset enqueues can be scoped
	 * to this screen only.
	 *
	 * @var string|false|null
	 */
	private $hook_suffix;

	/**
	 * Constructor.
	 *
	 * @param Options                    $options             Options gateway.
	 * @param LanguageRepository|null    $repository          Language registry (defaults to one over $options).
	 * @param MenuLocations|null         $menu_locations      Menu-location assignment store.
	 * @param NavigationRefs|null        $navigation_refs     Navigation-ref assignment store.
	 * @param NavigationRefDetector|null $navigation_detector Navigation-ref detector (referenced-ref discovery).
	 * @param TranslatablePostTypes|null $translatable_post_types Translatable post-type resolver.
	 */
	public function __construct( Options $options, ?LanguageRepository $repository = null, ?MenuLocations $menu_locations = null, ?NavigationRefs $navigation_refs = null, ?NavigationRefDetector $navigation_detector = null, ?TranslatablePostTypes $translatable_post_types = null ) {
		$this->options                 = $options;
		$this->repository              = $repository ? $repository : new LanguageRepository( $options );
		$this->menu_locations          = $menu_locations ? $menu_locations : new MenuLocations();
		$this->navigation_refs         = $navigation_refs ? $navigation_refs : new NavigationRefs();
		$this->navigation_detector     = $navigation_detector ? $navigation_detector : new NavigationRefDetector();
		$this->translatable_post_types = $translatable_post_types ? $translatable_post_types : new TranslatablePostTypes( $options );
	}

	/**
	 * Hook into the admin.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'update_option_' . Options::SETTINGS, array( $this, 'maybe_flush_rewrite_rules' ), 10, 3 );
	}

	/**
	 * Add the Settings submenu under the WakaLang menu.
	 *
	 * @return void
	 */
	public function register_menu() {
		$this->hook_suffix = add_submenu_page(
			LanguagesPage::MENU_SLUG,
			__( 'WakaLang Settings', 'wakalang' ),
			__( 'Settings', 'wakalang' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render' )
		);

		( new HelpTabs() )->register( $this->hook_suffix );
	}

	/**
	 * Register the setting, section and fields.
	 *
	 * @return void
	 */
	public function register_settings() {
		register_setting(
			self::OPTION_GROUP,
			Options::SETTINGS,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this->options, 'sanitize_settings' ),
				'default'           => Options::default_settings(),
			)
		);

		// Per-language nav-menu assignments live in their own option but are saved
		// by the same options.php form. The sanitiser preserves the stored value when
		// the section is absent from the submitted tab (see sanitize_menu_locations()).
		register_setting(
			self::OPTION_GROUP,
			MenuLocations::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_menu_locations' ),
				'default'           => array(),
			)
		);

		// Block-theme counterpart: per-language wp_navigation assignments, saved by
		// the same options.php form (see sanitize_navigation_refs()).
		register_setting(
			self::OPTION_GROUP,
			NavigationRefs::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_navigation_refs' ),
				'default'           => array(),
			)
		);

		add_settings_section(
			self::SECTION,
			__( 'General', 'wakalang' ),
			'__return_false',
			self::PAGE_SLUG
		);

		$markdown_renderer = $this->markdown_renderer_active();

		if ( ! $markdown_renderer ) {
			add_settings_field(
				'url_mode',
				__( 'URL mode', 'wakalang' ),
				array( $this, 'render_url_mode_field' ),
				self::PAGE_SLUG,
				self::SECTION
			);
		}

		add_settings_field(
			'fallback_mode',
			__( 'Fallback when no translation exists', 'wakalang' ),
			array( $this, 'render_fallback_field' ),
			self::PAGE_SLUG,
			self::SECTION
		);

		add_settings_field(
			'detect_browser_language_on_root',
			__( 'Detect browser language on the site root', 'wakalang' ),
			array( $this, 'render_checkbox_field' ),
			self::PAGE_SLUG,
			self::SECTION,
			array( 'key' => 'detect_browser_language_on_root' )
		);

		add_settings_field(
			'enable_locale_switch',
			__( 'Switch site language to match the URL', 'wakalang' ),
			array( $this, 'render_checkbox_field' ),
			self::PAGE_SLUG,
			self::SECTION,
			array(
				'key'         => 'enable_locale_switch',
				'description' => __( 'Load theme and plugin translations, dates and numbers in the language of the current URL prefix (e.g. /en/ uses English).', 'wakalang' ),
			)
		);

		add_settings_field(
			'store_preferred_language_cookie',
			__( 'Remember the visitor\'s chosen language (cookie)', 'wakalang' ),
			array( $this, 'render_checkbox_field' ),
			self::PAGE_SLUG,
			self::SECTION,
			array( 'key' => 'store_preferred_language_cookie' )
		);

		add_settings_field(
			'delete_data_on_uninstall',
			__( 'Delete all WakaLang data on uninstall', 'wakalang' ),
			array( $this, 'render_checkbox_field' ),
			self::PAGE_SLUG,
			self::SECTION,
			array( 'key' => 'delete_data_on_uninstall' )
		);

		// --- Language switcher section ---------------------------------------
		add_settings_section(
			self::SWITCHER_SECTION,
			__( 'Language switcher', 'wakalang' ),
			'__return_false',
			self::SWITCHER_PAGE
		);

		add_settings_field(
			'show_switcher',
			__( 'Show language switcher', 'wakalang' ),
			array( $this, 'render_checkbox_field' ),
			self::SWITCHER_PAGE,
			self::SWITCHER_SECTION,
			array(
				'key'         => 'show_switcher',
				'description' => __( 'Globally show or hide the language switcher (shortcode, block and template function) without removing where it is placed.', 'wakalang' ),
			)
		);

		add_settings_field(
			'switcher_display_mode',
			__( 'Language switcher display', 'wakalang' ),
			array( $this, 'render_switcher_display_mode_field' ),
			self::SWITCHER_PAGE,
			self::SWITCHER_SECTION
		);

		add_settings_field(
			'switcher_style',
			__( 'Language switcher style', 'wakalang' ),
			array( $this, 'render_switcher_style_field' ),
			self::SWITCHER_PAGE,
			self::SWITCHER_SECTION
		);

		add_settings_field(
			'switcher_location',
			__( 'Language switcher position', 'wakalang' ),
			array( $this, 'render_switcher_location_field' ),
			self::SWITCHER_PAGE,
			self::SWITCHER_SECTION
		);

		add_settings_field(
			'admin_bar_language_menu_enabled',
			__( 'Show admin bar language menu', 'wakalang' ),
			array( $this, 'render_checkbox_field' ),
			self::SWITCHER_PAGE,
			self::SWITCHER_SECTION,
			array(
				'key'         => 'admin_bar_language_menu_enabled',
				'description' => __( 'Show the current language in the WordPress admin bar, with a submenu linking to other language versions on the front end. Independent of the "Show language switcher" setting.', 'wakalang' ),
			)
		);

		// --- SEO & hreflang section ------------------------------------------
		add_settings_section(
			self::SEO_SECTION,
			__( 'SEO & hreflang', 'wakalang' ),
			'__return_false',
			self::SEO_PAGE
		);

		add_settings_field(
			'enable_x_default',
			__( 'Emit hreflang x-default', 'wakalang' ),
			array( $this, 'render_checkbox_field' ),
			self::SEO_PAGE,
			self::SEO_SECTION,
			array( 'key' => 'enable_x_default' )
		);

		add_settings_field(
			'x_default_url',
			__( 'hreflang x-default URL', 'wakalang' ),
			array( $this, 'render_x_default_url_field' ),
			self::SEO_PAGE,
			self::SEO_SECTION
		);

		// --- Content & queries section ---------------------------------------
		add_settings_section(
			self::CONTENT_SECTION,
			__( 'Content & queries', 'wakalang' ),
			'__return_false',
			self::CONTENT_PAGE
		);

		add_settings_field(
			'translatable_post_types',
			__( 'Translate additional public post types', 'wakalang' ),
			array( $this, 'render_translatable_post_types_field' ),
			self::CONTENT_PAGE,
			self::CONTENT_SECTION
		);

		add_settings_field(
			'query_filter_enabled',
			__( 'Filter post listings by language', 'wakalang' ),
			array( $this, 'render_checkbox_field' ),
			self::CONTENT_PAGE,
			self::CONTENT_SECTION,
			array(
				'key'         => 'query_filter_enabled',
				'description' => __( 'Limit the blog index, archives and search results to posts that belong in the current URL language (e.g. /en/ shows only English posts).', 'wakalang' ),
			)
		);

		add_settings_field(
			'query_filter_untagged',
			__( 'Posts with no language assigned', 'wakalang' ),
			array( $this, 'render_query_filter_untagged_field' ),
			self::CONTENT_PAGE,
			self::CONTENT_SECTION
		);

		add_settings_field(
			'secondary_query_filter_enabled',
			__( 'Also filter widgets, blocks and other secondary queries', 'wakalang' ),
			array( $this, 'render_checkbox_field' ),
			self::CONTENT_PAGE,
			self::CONTENT_SECTION,
			array(
				'key'         => 'secondary_query_filter_enabled',
				'description' => __( 'Extend the language scope to secondary post queries such as Recent Posts widgets and Latest Posts blocks, not just the main listing. Requires the option above to be enabled. A theme can keep a specific query showing every language with the wakalang_filter_secondary_queries filter.', 'wakalang' ),
			)
		);

		add_settings_field(
			'not_found_language_fallback_enabled',
			__( 'Suggest another language on 404', 'wakalang' ),
			array( $this, 'render_checkbox_field' ),
			self::CONTENT_PAGE,
			self::CONTENT_SECTION,
			array(
				'key'         => 'not_found_language_fallback_enabled',
				'description' => __( 'When a URL returns a 404 and the same content exists in another language, show a modest link to it. Never redirects automatically.', 'wakalang' ),
			)
		);

		add_settings_section(
			self::MENUS_SECTION,
			__( 'Navigation menus', 'wakalang' ),
			array( $this, 'render_menus_section_intro' ),
			self::MENUS_PAGE
		);

		add_settings_field(
			'menu_assignment_enabled',
			__( 'Assign a menu per language', 'wakalang' ),
			array( $this, 'render_checkbox_field' ),
			self::MENUS_PAGE,
			self::MENUS_SECTION,
			array(
				'key'         => 'menu_assignment_enabled',
				'description' => __( 'Show the menu you assign for each language at its theme location (e.g. /en/ shows the English menu). Only menus placed through a theme menu location are affected.', 'wakalang' ),
			)
		);

		add_settings_field(
			'wakalang_menu_locations',
			__( 'Menu by location and language', 'wakalang' ),
			array( $this, 'render_menu_assignments_field' ),
			self::MENUS_PAGE,
			self::MENUS_SECTION
		);

		add_settings_field(
			'wakalang_navigation_refs',
			__( 'Block navigation by language', 'wakalang' ),
			array( $this, 'render_navigation_refs_field' ),
			self::MENUS_PAGE,
			self::MENUS_SECTION
		);

		if ( $markdown_renderer ) {
			add_settings_section(
				self::GFMR_SECTION,
				__( 'Markdown Renderer for GitHub compatibility', 'wakalang' ),
				array( $this, 'render_markdown_renderer_section' ),
				self::GFMR_PAGE
			);

			add_settings_field(
				'url_mode',
				__( 'URL mode', 'wakalang' ),
				array( $this, 'render_url_mode_field' ),
				self::GFMR_PAGE,
				self::GFMR_SECTION
			);
		}
	}

	/**
	 * Render the settings screen wrapper.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$active   = $this->active_tab();
		$entries  = $this->entries();
		$sections = $this->sections();
		$base     = menu_page_url( self::PAGE_SLUG, false );
		?>
		<div class="wrap wakalang-settings">
			<?php ( new AdminHeader() )->render( self::PAGE_SLUG ); ?>
			<h1><?php esc_html_e( 'Settings', 'wakalang' ); ?></h1>
			<p>
				<a href="<?php echo esc_url( menu_page_url( GuidePage::PAGE_SLUG, false ) ); ?>">
					<?php esc_html_e( 'Open the WakaLang Guide for setup steps, FAQ, troubleshooting, and support information.', 'wakalang' ); ?>
				</a>
			</p>

			<hr class="wp-header-end" />

			<?php
			$nav_items = array();
			foreach ( $entries as $id => $entry ) {
				$nav_items[] = array(
					'id'    => $id,
					'label' => $entry['label'],
					'url'   => '' !== $entry['url']
						? $entry['url']
						: ( self::TAB_GENERAL === $id ? $base : add_query_arg( 'tab', $id, $base ) ),
					'icon'  => $entry['icon'],
					'class' => $entry['class'],
				);
			}
			AdminShell::render_layout(
				$nav_items,
				$active,
				__( 'WakaLang settings sections', 'wakalang' ),
				function () use ( $active, $entries, $sections ) {
					$this->render_active_section( $active, $entries, $sections );
				}
			);
			?>
		</div>
		<?php
	}

	/**
	 * Render the content pane for the active sidebar section.
	 *
	 * The branch predicate is the Free-owned section registry
	 * ({@see sections()}), never an add-on-supplied `owner`, so an add-on can
	 * never route itself through WakaLang's options.php form or nonce.
	 *
	 * @param string                             $active   Active section id.
	 * @param array<string, array<string,mixed>> $entries  Normalised sidebar entries.
	 * @param array<string, array<string,mixed>> $sections Free-owned section registry.
	 * @return void
	 */
	private function render_active_section( $active, array $entries, array $sections ) {
		// Free-owned section: the shared options.php form with only this
		// section's fields. Hidden inputs (see render_hidden_settings_fields())
		// re-send every other section's keys so a partial save never resets them.
		if ( isset( $sections[ $active ] ) ) {
			?>
			<form method="post" action="options.php">
				<?php
				settings_fields( self::OPTION_GROUP );
				$this->render_hidden_settings_fields( $sections[ $active ]['keys'] );
				do_settings_sections( $sections[ $active ]['settings_api_page'] );
				submit_button();
				?>
			</form>
			<?php
			return;
		}

		// Add-on-owned section: delegate to its own renderer. WakaLang opens no
		// form, nonce or settings_fields here — the add-on owns its form, its
		// capability re-check and its nonce (see docs/HOOKS.md).
		if ( isset( $entries[ $active ]['render'] ) && is_callable( $entries[ $active ]['render'] ) ) {
			call_user_func( $entries[ $active ]['render'], $active );
			return;
		}

		// No renderable content (e.g. a link-only entry that somehow became the
		// active tab): show a neutral notice instead of fataling.
		?>
		<div class="notice notice-info inline"><p><?php esc_html_e( 'This section has no settings to display.', 'wakalang' ); ?></p></div>
		<?php
	}

	/**
	 * Enqueue the settings-screen stylesheet and unsaved-changes guard script.
	 *
	 * Scoped to this submenu only via the captured hook suffix.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue_assets( $hook_suffix ) {
		if ( empty( $this->hook_suffix ) || (string) $hook_suffix !== (string) $this->hook_suffix ) {
			return;
		}

		wp_enqueue_style(
			'wakalang-settings',
			plugins_url( 'assets/admin/settings.css', WAKALANG_PLUGIN_FILE ),
			array(),
			AdminAssets::asset_version( 'assets/admin/settings.css' )
		);
		// Settings-specific rules only. The shared shell (and its dashicons
		// dependency) load via the wakalang-admin handle. No 'rtl'/'replace': the
		// CSS uses logical properties and mirrors from this single file.

		wp_enqueue_script(
			'wakalang-settings',
			plugins_url( 'assets/admin/settings.js', WAKALANG_PLUGIN_FILE ),
			array(),
			AdminAssets::asset_version( 'assets/admin/settings.js' ),
			true
		);
	}

	/**
	 * Render a short compatibility note for the Markdown Renderer tab.
	 *
	 * @return void
	 */
	public function render_markdown_renderer_section() {
		?>
		<p><?php esc_html_e( 'Markdown Renderer for GitHub was detected. Keep these settings aligned so WakaLang can own routing, hreflang, and the site-wide language switcher while Markdown Renderer owns per-post content.', 'wakalang' ); ?></p>
		<p><?php esc_html_e( 'WakaLang suppresses Markdown Renderer\'s own language switcher output through its compatibility hook. Switcher placement stays on the General tab and applies whether WakaLang renders in theme chrome or inside post content.', 'wakalang' ); ?></p>
		<?php
	}

	/**
	 * Render a `<select>` settings field bound to one settings key.
	 *
	 * Shared by every dropdown on the screen so they emit identical markup and the
	 * "saved value pre-selected" / optional description behaviour lives in one
	 * place. The boolean equivalent is {@see render_checkbox_field()}.
	 *
	 * @param string               $key           Settings key (the option sub-key and field name).
	 * @param array<string,string> $choices       value => human label map.
	 * @param string               $default_value Value selected when nothing is saved.
	 * @param string               $description   Optional help text shown beneath the select.
	 * @return void
	 */
	private function render_select_field( $key, array $choices, $default_value, $description = '' ) {
		$settings = $this->options->get_settings();
		$current  = isset( $settings[ $key ] ) ? $settings[ $key ] : $default_value;
		?>
		<select name="<?php echo esc_attr( Options::SETTINGS . '[' . $key . ']' ); ?>">
			<?php foreach ( $choices as $value => $label ) : ?>
				<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $current, $value ); ?>>
					<?php echo esc_html( $label ); ?>
				</option>
			<?php endforeach; ?>
		</select>
		<?php if ( '' !== $description ) : ?>
			<p class="description"><?php echo esc_html( $description ); ?></p>
		<?php endif; ?>
		<?php
	}

	/**
	 * Render the fallback-mode select.
	 *
	 * @return void
	 */
	public function render_fallback_field() {
		$this->render_select_field(
			'fallback_mode',
			array(
				'hide'             => __( 'Hide the link', 'wakalang' ),
				'default_language' => __( 'Link to the default language', 'wakalang' ),
				'language_home'    => __( 'Link to the language home', 'wakalang' ),
			),
			'hide'
		);
	}

	/**
	 * Render the URL-mode select.
	 *
	 * @return void
	 */
	public function render_url_mode_field() {
		$this->render_select_field(
			'url_mode',
			array(
				'prefix_all'          => __( 'Prefix all languages', 'wakalang' ),
				'hide_default_prefix' => __( 'Hide the default language prefix', 'wakalang' ),
			),
			'prefix_all'
		);
	}

	/**
	 * Render the language-switcher placement select.
	 *
	 * @return void
	 */
	public function render_switcher_location_field() {
		$this->render_select_field(
			'switcher_location',
			array(
				'manual'     => __( 'Manual placement (shortcode, block, or template)', 'wakalang' ),
				'header'     => __( 'Page header', 'wakalang' ),
				'footer'     => __( 'Page footer', 'wakalang' ),
				'post_start' => __( 'Post content start', 'wakalang' ),
				'post_end'   => __( 'Post content end', 'wakalang' ),
			),
			'manual',
			__( 'Choose where WakaLang should output the switcher automatically. Manual keeps the shortcode, block, and template function only; post start/end place the switcher before or after the post content.', 'wakalang' )
		);
	}

	/**
	 * Render the unassigned-posts policy select.
	 *
	 * @return void
	 */
	public function render_query_filter_untagged_field() {
		$this->render_select_field(
			'query_filter_untagged',
			array(
				'show_in_default' => __( 'Show only in the default language', 'wakalang' ),
				'show_everywhere' => __( 'Show in every language', 'wakalang' ),
				'hide'            => __( 'Hide from every language', 'wakalang' ),
			),
			'show_in_default',
			__( 'Where posts that have not been assigned a language appear when listings are filtered by language.', 'wakalang' )
		);
	}

	/**
	 * Render the language-switcher display-mode select.
	 *
	 * @return void
	 */
	public function render_switcher_display_mode_field() {
		$this->render_select_field(
			'switcher_display_mode',
			array(
				'name'          => __( 'Language name', 'wakalang' ),
				'flag'          => __( 'Flag only', 'wakalang' ),
				'flag_and_name' => __( 'Flag and language name', 'wakalang' ),
			),
			'name',
			__( 'Choose whether the switcher shows language names, flags, or both. Shortcode, block, and template arguments can still override this per instance.', 'wakalang' )
		);
	}

	/**
	 * Render the language-switcher structural style select.
	 *
	 * @return void
	 */
	public function render_switcher_style_field() {
		$this->render_select_field(
			'switcher_style',
			array(
				'list'     => __( 'List', 'wakalang' ),
				'dropdown' => __( 'Dropdown', 'wakalang' ),
			),
			'list',
			__( 'Choose whether the switcher renders as an inline list or a native details dropdown. Shortcode, block, and template arguments can still override this per instance.', 'wakalang' )
		);
	}

	/**
	 * Render the additional public post-type checklist.
	 *
	 * @return void
	 */
	public function render_translatable_post_types_field() {
		$choices  = $this->translatable_post_types->available_choices();
		$settings = $this->options->get_settings();
		$current  = isset( $settings['translatable_post_types'] ) && is_array( $settings['translatable_post_types'] )
			? $settings['translatable_post_types']
			: array();

		?>
		<p class="description"><?php esc_html_e( 'Posts and pages are always translatable. Check any additional public post types that should also use WakaLang meta boxes, list flags, and SEO output.', 'wakalang' ); ?></p>
		<?php if ( empty( $choices ) ) : ?>
			<p class="description" role="status"><?php esc_html_e( 'No additional public post types are currently available on this site.', 'wakalang' ); ?></p>
		<?php else : ?>
			<fieldset>
				<?php foreach ( $choices as $slug => $label ) : ?>
					<label>
						<input
							type="checkbox"
							name="<?php echo esc_attr( Options::SETTINGS . '[translatable_post_types][]' ); ?>"
							value="<?php echo esc_attr( $slug ); ?>"
							<?php checked( in_array( $slug, $current, true ) ); ?>
						/>
						<?php echo esc_html( $label ); ?>
					</label><br />
				<?php endforeach; ?>
			</fieldset>
		<?php endif; ?>
		<?php
	}

	/**
	 * Render a boolean checkbox field.
	 *
	 * @param array<string,string> $args Field args (expects 'key').
	 * @return void
	 */
	public function render_checkbox_field( $args ) {
		$key         = isset( $args['key'] ) ? $args['key'] : '';
		$description = isset( $args['description'] ) ? $args['description'] : '';
		$settings    = $this->options->get_settings();
		$checked     = ! empty( $settings[ $key ] );
		?>
		<label>
			<input
				type="checkbox"
				name="<?php echo esc_attr( Options::SETTINGS . '[' . $key . ']' ); ?>"
				value="1"
				<?php checked( $checked ); ?>
			/>
		</label>
		<?php if ( '' !== $description ) : ?>
			<p class="description"><?php echo esc_html( $description ); ?></p>
		<?php endif; ?>
		<?php
	}

	/**
	 * Render the hreflang x-default URL field.
	 *
	 * Empty is allowed: when blank, the renderer derives x-default from the
	 * current page's default-language URL. Because this key is now surfaced, an
	 * empty submit stores an empty string (not the previous value), which is the
	 * intended "auto-derive" behaviour.
	 *
	 * @return void
	 */
	public function render_x_default_url_field() {
		$settings = $this->options->get_settings();
		$value    = isset( $settings['x_default_url'] ) ? (string) $settings['x_default_url'] : '';
		?>
		<input
			type="url"
			class="regular-text code"
			name="<?php echo esc_attr( Options::SETTINGS . '[x_default_url]' ); ?>"
			value="<?php echo esc_attr( $value ); ?>"
			placeholder="https://example.com/"
		/>
		<p class="description"><?php esc_html_e( 'Absolute URL for the hreflang x-default entry. Leave empty to derive it automatically from each page\'s default-language version.', 'wakalang' ); ?></p>
		<?php
	}

	/**
	 * Short description above the Navigation menus section.
	 *
	 * @return void
	 */
	public function render_menus_section_intro() {
		// Explicit scroll anchor: do_settings_sections() does not give the section
		// an id, so MenuAssignmentNotice links here via #MENUS_SECTION.
		printf( '<span id="%s"></span>', esc_attr( self::MENUS_SECTION ) );
		?>
		<p><?php esc_html_e( 'Create one menu per language under Appearance → Menus, then choose which menu appears at each theme location for each language. The default language always uses the theme\'s own assignment.', 'wakalang' ); ?></p>
		<p><?php esc_html_e( 'Block themes render their menus with Navigation blocks instead of theme locations. If your theme uses them, assign a Navigation block per language in the block table below.', 'wakalang' ); ?></p>
		<?php
	}

	/**
	 * Render the per-location, per-language menu assignment table.
	 *
	 * @return void
	 */
	public function render_menu_assignments_field() {
		$locations = get_registered_nav_menus();

		if ( empty( $locations ) ) {
			?>
			<p class="description" role="status">
				<?php esc_html_e( 'The active theme registers no classic menu locations, so there is nothing to assign here. For block themes, use the Navigation block table below.', 'wakalang' ); ?>
			</p>
			<?php
			return;
		}

		$settings = $this->options->get_settings();
		if ( empty( $settings['menu_assignment_enabled'] ) ) {
			?>
			<div class="notice notice-warning inline">
				<p><?php esc_html_e( 'Per-language menu assignment is currently disabled above. Assignments below are saved but not applied until you enable it.', 'wakalang' ); ?></p>
			</div>
			<?php
		}

		$languages  = $this->repository->enabled();
		$menus      = wp_get_nav_menus();
		$menu_names = wp_list_pluck( $menus, 'name', 'term_id' );
		$theme_map  = get_nav_menu_locations();
		$assigned   = $this->menu_locations->get_all();
		?>
		<table class="widefat striped">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Location', 'wakalang' ); ?></th>
					<?php foreach ( $languages as $language ) : ?>
						<th scope="col"><?php echo esc_html( $language->display_name() ); ?></th>
					<?php endforeach; ?>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $locations as $location => $description ) : ?>
					<tr>
						<th scope="row"><?php echo esc_html( $description ); ?></th>
						<?php
						foreach ( $languages as $language ) {
							if ( $language->is_default() ) {
								$this->render_default_menu_cell( $location, $description, $language, $theme_map, $menu_names );
							} else {
								$this->render_menu_select_cell( $location, $description, $language, $menus, $assigned );
							}
						}
						?>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<p class="description"><?php esc_html_e( 'Only menus shown through a theme menu location are affected. Menus placed by a fixed menu id are left untouched.', 'wakalang' ); ?></p>
		<?php
	}

	/**
	 * Render the read-only "Theme default" cell for the default language.
	 *
	 * @param string                      $location    Location slug.
	 * @param string                      $description Human location label.
	 * @param \WakaLang\Language\Language $language    Default language.
	 * @param array<string,int>           $theme_map   Theme's own location => menu id map.
	 * @param array<int,string>           $menu_names  menu id => menu name lookup.
	 * @return void
	 */
	private function render_default_menu_cell( $location, $description, $language, array $theme_map, array $menu_names ) {
		$menu_id   = isset( $theme_map[ $location ] ) ? (int) $theme_map[ $location ] : 0;
		$menu_name = isset( $menu_names[ $menu_id ] ) ? (string) $menu_names[ $menu_id ] : '';

		$label = '' !== $menu_name
			/* translators: %s: menu name currently assigned by the theme. */
			? sprintf( __( 'Theme default (%s)', 'wakalang' ), $menu_name )
			: __( 'Theme default', 'wakalang' );
		?>
		<td>
			<span aria-label="<?php echo esc_attr( $description . ' – ' . $language->display_name() ); ?>"><?php echo esc_html( $label ); ?></span>
		</td>
		<?php
	}

	/**
	 * Render a menu-picker cell for a non-default language.
	 *
	 * @param string                          $location    Location slug.
	 * @param string                          $description Human location label.
	 * @param \WakaLang\Language\Language     $language    Non-default language.
	 * @param array<int,object>               $menus       Available menus.
	 * @param array<string,array<string,int>> $assigned Stored assignments.
	 * @return void
	 */
	private function render_menu_select_cell( $location, $description, $language, array $menus, array $assigned ) {
		$code    = $language->code();
		$current = isset( $assigned[ $location ][ $code ] ) ? (int) $assigned[ $location ][ $code ] : 0;
		$name    = MenuLocations::OPTION . '[' . $location . '][' . $code . ']';
		?>
		<td>
			<select
				name="<?php echo esc_attr( $name ); ?>"
				aria-label="<?php echo esc_attr( $description . ' – ' . $language->display_name() ); ?>"
			>
				<option value="0" <?php selected( $current, 0 ); ?>><?php esc_html_e( '— Theme default —', 'wakalang' ); ?></option>
				<?php foreach ( $menus as $menu ) : ?>
					<?php if ( isset( $menu->term_id, $menu->name ) ) : ?>
						<option value="<?php echo esc_attr( (string) $menu->term_id ); ?>" <?php selected( $current, (int) $menu->term_id ); ?>>
							<?php echo esc_html( (string) $menu->name ); ?>
						</option>
					<?php endif; ?>
				<?php endforeach; ?>
			</select>
		</td>
		<?php
	}

	/**
	 * Sanitise the submitted per-language menu assignments.
	 *
	 * Registered to the same option group as the main settings, so options.php calls
	 * it on save. When the Navigation menus section is not on the submitted tab the
	 * option is absent from POST (value is null) — the stored map is preserved rather
	 * than wiped. A submitted (possibly empty) array is sanitised against the
	 * registered locations and the enabled, non-default languages.
	 *
	 * @param mixed $value Raw submitted value (array), or null when not submitted.
	 * @return array<string,array<string,int>>
	 */
	public function sanitize_menu_locations( $value ) {
		if ( ! is_array( $value ) ) {
			$existing = get_option( MenuLocations::OPTION, array() );

			return is_array( $existing ) ? $existing : array();
		}

		$allowed_locations = array_keys( get_registered_nav_menus() );

		$allowed_codes = array();
		foreach ( $this->repository->enabled() as $language ) {
			if ( ! $language->is_default() ) {
				$allowed_codes[] = $language->code();
			}
		}

		return $this->menu_locations->sanitize( $value, $allowed_locations, $allowed_codes );
	}

	/**
	 * Render the per-language block-navigation matrix.
	 *
	 * Block-theme counterpart of {@see render_menu_assignments_field()}. A block theme
	 * has no menu locations: it renders menus through `core/navigation` blocks, each
	 * referencing a `wp_navigation` post (`ref`). The table is therefore a matrix —
	 * one row per **base navigation** (a navigation the site's templates reference), one
	 * column per non-default language — so a site with separate header and footer
	 * navigations can map each one independently. Base navigations are discovered
	 * automatically by {@see NavigationRefDetector}, unioned with any source already
	 * stored ({@see NavigationRefs}) so a saved row survives even if detection misses it
	 * (e.g. a navigation nested in a synced pattern). The default language keeps each
	 * block's own ref and is never stored, so it has no column.
	 *
	 * @return void
	 */
	public function render_navigation_refs_field() {
		$navigations = get_posts(
			array(
				'post_type'   => 'wp_navigation',
				'post_status' => 'publish',
				'numberposts' => -1,
				'orderby'     => 'title',
				'order'       => 'ASC',
			)
		);

		if ( empty( $navigations ) ) {
			?>
			<p class="description" role="status">
				<?php esc_html_e( 'This site has no Navigation blocks yet. Add a Navigation block (Editor → Navigation), then return here to choose one per language.', 'wakalang' ); ?>
			</p>
			<?php
			return;
		}

		$settings    = $this->options->get_settings();
		$detection   = $this->navigation_detector->detect();
		$assignments = $this->navigation_refs->get_all();
		$base_refs   = $this->navigation_base_refs( $detection, $assignments );

		if ( empty( $settings['menu_assignment_enabled'] ) ) {
			?>
			<div class="notice notice-warning inline">
				<p><?php esc_html_e( 'Per-language menu assignment is currently disabled above. Assignments below are saved but not applied until you enable it.', 'wakalang' ); ?></p>
			</div>
			<?php
		}

		if ( empty( $base_refs ) ) {
			// No navigation the runtime could swap: a ref-less inline navigation, or no
			// navigation referenced by any template yet. Guide the admin instead of an
			// empty table.
			?>
			<p class="description" role="status">
				<?php esc_html_e( 'No Navigation block on this site references a saved menu yet. In the Site Editor, select a menu on your Navigation block (header, footer, …); each one then appears below to map per language.', 'wakalang' ); ?>
			</p>
			<?php
			return;
		}

		// id => title map so the matrix can label each base row.
		$titles = array();
		foreach ( $navigations as $navigation ) {
			$nav_id = (int) $navigation->ID;
			if ( $nav_id > 0 ) {
				$titles[ $nav_id ] = $this->navigation_title( $navigation );
			}
		}

		$languages = array();
		foreach ( $this->repository->enabled() as $language ) {
			if ( ! $language->is_default() ) {
				$languages[] = $language;
			}
		}
		?>
		<table class="widefat striped">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Base navigation', 'wakalang' ); ?></th>
					<?php foreach ( $languages as $language ) : ?>
						<th scope="col"><?php echo esc_html( $language->display_name() ); ?></th>
					<?php endforeach; ?>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $base_refs as $base_ref ) : ?>
					<tr>
						<th scope="row">
							<?php
							echo esc_html( $titles[ $base_ref ] ?? $this->navigation_name( $base_ref ) );
							echo ' ';
							/* translators: marks the default-language (base) navigation. */
							esc_html_e( '(default)', 'wakalang' );
							?>
						</th>
						<?php foreach ( $languages as $language ) : ?>
							<?php $selected = isset( $assignments[ $base_ref ][ $language->code() ] ) ? (int) $assignments[ $base_ref ][ $language->code() ] : 0; ?>
							<?php $this->render_navigation_matrix_cell( $base_ref, $language, $navigations, $selected ); ?>
						<?php endforeach; ?>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<p class="description"><?php esc_html_e( 'Each row is a navigation your site uses (set the menu on the Navigation block in the Site Editor). The default language keeps that menu; for each other language, choose the menu to show in its place — or leave it the same as the default.', 'wakalang' ); ?></p>
		<?php
	}

	/**
	 * The base (source) navigation refs to show as matrix rows.
	 *
	 * Union of the navigations the site's templates actually reference
	 * ({@see NavigationRefDetector}) with any source already stored
	 * ({@see NavigationRefs}), so a saved assignment is still editable even if detection
	 * no longer finds its navigation (e.g. nested in a synced pattern). Normalised to
	 * positive ints and de-duplicated, preserving detected-then-stored order.
	 *
	 * @param array{refs:array<int,int>,has_refless:bool} $detection   Detector result.
	 * @param array<int,array<string,int>>                $assignments Stored source => lang => target map.
	 * @return array<int,int>
	 */
	private function navigation_base_refs( array $detection, array $assignments ) {
		$refs = array();

		foreach ( array_merge( $detection['refs'], array_keys( $assignments ) ) as $ref ) {
			$ref = (int) $ref;
			if ( $ref > 0 ) {
				$refs[ $ref ] = $ref;
			}
		}

		return array_values( $refs );
	}

	/**
	 * Resolve a navigation id to a display name, falling back to "Navigation #id".
	 *
	 * @param int $id wp_navigation post id.
	 * @return string
	 */
	private function navigation_name( $id ) {
		/* translators: %d: wp_navigation post id. */
		return sprintf( __( 'Navigation #%d', 'wakalang' ), (int) $id );
	}

	/**
	 * Render one matrix cell: the navigation `<select>` for a base ref × language.
	 *
	 * @param int                         $base_ref    The base (source) navigation this row is for.
	 * @param \WakaLang\Language\Language $language    The language this column is for.
	 * @param array<int,object>           $navigations Available wp_navigation posts.
	 * @param int                         $selected    Pre-selected navigation id (0 = placeholder).
	 * @return void
	 */
	private function render_navigation_matrix_cell( $base_ref, $language, array $navigations, $selected ) {
		$name = NavigationRefs::OPTION . '[' . (int) $base_ref . '][' . $language->code() . ']';
		?>
		<td>
			<select
				name="<?php echo esc_attr( $name ); ?>"
				aria-label="<?php echo esc_attr( $language->display_name() ); ?>"
			>
				<option value="0" <?php selected( $selected, 0 ); ?>><?php esc_html_e( '— Same as default —', 'wakalang' ); ?></option>
				<?php foreach ( $navigations as $navigation ) : ?>
					<?php
					$nav_id = isset( $navigation->ID ) ? (int) $navigation->ID : 0;
					if ( 0 === $nav_id ) {
						continue;
					}
					?>
					<option value="<?php echo esc_attr( (string) $nav_id ); ?>" <?php selected( $selected, $nav_id ); ?>>
						<?php echo esc_html( $this->navigation_title( $navigation ) ); ?>
					</option>
				<?php endforeach; ?>
			</select>
		</td>
		<?php
	}

	/**
	 * Human label for a wp_navigation post (falls back to its id when untitled).
	 *
	 * @param object $navigation wp_navigation post object.
	 * @return string
	 */
	private function navigation_title( $navigation ) {
		$title = isset( $navigation->post_title ) ? (string) $navigation->post_title : '';

		if ( '' !== $title ) {
			return $title;
		}

		/* translators: %d: wp_navigation post id. */
		return sprintf( __( 'Navigation #%d', 'wakalang' ), isset( $navigation->ID ) ? (int) $navigation->ID : 0 );
	}

	/**
	 * Sanitise the submitted per-language block-navigation picks.
	 *
	 * The form is the source-keyed matrix the runtime filter reads directly —
	 * `['<base_ref>' => ['<lang>' => <target_ref>]]`, one row per base navigation
	 * (the `wp_navigation` a `core/navigation` block references) and one column per
	 * non-default language. Validation is delegated to {@see NavigationRefs::sanitize()},
	 * which drops unknown sources/targets, zero ("— Same as default —") picks, disallowed
	 * languages and self-maps. Like {@see sanitize_menu_locations()} it preserves the
	 * stored value when the section is absent from the submitted tab (value is null).
	 *
	 * @param mixed $value Raw submitted value (source-keyed matrix), or null when not submitted.
	 * @return array<int,array<string,int>>
	 */
	public function sanitize_navigation_refs( $value ) {
		if ( ! is_array( $value ) ) {
			$existing = get_option( NavigationRefs::OPTION, array() );

			return is_array( $existing ) ? $existing : array();
		}

		$allowed_refs = get_posts(
			array(
				'post_type'   => 'wp_navigation',
				'post_status' => 'publish',
				'numberposts' => -1,
				'fields'      => 'ids',
			)
		);

		$allowed_codes = array();
		foreach ( $this->repository->enabled() as $language ) {
			if ( ! $language->is_default() ) {
				$allowed_codes[] = $language->code();
			}
		}

		return $this->navigation_refs->sanitize( $value, $allowed_refs, $allowed_codes );
	}

	/**
	 * Flush rewrite rules when the URL mode changes.
	 *
	 * @param mixed  $old_value Previous settings.
	 * @param mixed  $value     New settings.
	 * @param string $option    Option name.
	 * @return void
	 */
	public function maybe_flush_rewrite_rules( $old_value, $value, $option ) {
		unset( $option );

		$url_mode_default = defined( 'GFMR_VERSION' ) ? 'hide_default_prefix' : 'prefix_all';
		$old_mode         = is_array( $old_value ) && isset( $old_value['url_mode'] ) ? (string) $old_value['url_mode'] : $url_mode_default;
		$new_mode         = is_array( $value ) && isset( $value['url_mode'] ) ? (string) $value['url_mode'] : $url_mode_default;

		if ( $old_mode !== $new_mode ) {
			flush_rewrite_rules();
		}
	}

	/**
	 * Whether Markdown Renderer for GitHub is active.
	 *
	 * @return bool
	 */
	protected function markdown_renderer_active() {
		return defined( 'GFMR_VERSION' );
	}

	/**
	 * Active sidebar section id for the current request.
	 *
	 * Validated against the normalised entries: a Free section, or an add-on
	 * section that supplies its own render callback, is a valid target. A
	 * link-only add-on entry (no content pane) is not — those fall back to
	 * General.
	 *
	 * @return string
	 */
	private function active_tab() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only section selection for display; whitelisted below.
		$tab      = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : self::TAB_GENERAL;
		$sections = $this->sections();

		// A Free section, or an add-on section with a render callback, is a valid
		// target; a link-only add-on entry is not.
		if ( isset( $sections[ $tab ] ) ) {
			return $tab;
		}

		$entries = $this->entries();
		if ( isset( $entries[ $tab ] ) && is_callable( $entries[ $tab ]['render'] ) ) {
			return $tab;
		}

		return self::TAB_GENERAL;
	}

	/**
	 * Free-owned section registry — the single source of truth.
	 *
	 * Maps each section id to its label, sidebar icon, Settings API page slug and
	 * the wakalang_settings keys shown on it. active_tab(), the sidebar,
	 * render_active_section() and the hidden-field preservation all derive from
	 * this so they cannot drift. Every key listed here MUST have a matching
	 * add_settings_field() on the same page: a key that is "visible" but never
	 * rendered is neither a real nor a hidden input, so a save would reset it to
	 * its default (see SettingsSchema::sanitize()). url_mode lives on General
	 * unless Markdown Renderer is active, in which case its section hosts it.
	 *
	 * @return array<string, array{label: string, icon: string, settings_api_page: string, keys: string[]}>
	 */
	private function sections() {
		if ( null !== $this->sections ) {
			return $this->sections;
		}

		$gfmr = $this->markdown_renderer_active();

		$general_keys = array(
			'fallback_mode',
			'detect_browser_language_on_root',
			'enable_locale_switch',
			'store_preferred_language_cookie',
			'delete_data_on_uninstall',
		);
		if ( ! $gfmr ) {
			array_unshift( $general_keys, 'url_mode' );
		}

		$sections = array(
			self::TAB_GENERAL  => array(
				'label'             => __( 'General', 'wakalang' ),
				'icon'              => 'admin-generic',
				'settings_api_page' => self::PAGE_SLUG,
				'keys'              => $general_keys,
			),
			self::TAB_SWITCHER => array(
				'label'             => __( 'Language switcher', 'wakalang' ),
				'icon'              => 'translation',
				'settings_api_page' => self::SWITCHER_PAGE,
				'keys'              => array( 'show_switcher', 'switcher_display_mode', 'switcher_style', 'switcher_location', 'admin_bar_language_menu_enabled' ),
			),
			self::TAB_SEO      => array(
				'label'             => __( 'SEO & hreflang', 'wakalang' ),
				'icon'              => 'search',
				'settings_api_page' => self::SEO_PAGE,
				'keys'              => array( 'enable_x_default', 'x_default_url' ),
			),
			self::TAB_CONTENT  => array(
				'label'             => __( 'Content & queries', 'wakalang' ),
				'icon'              => 'filter',
				'settings_api_page' => self::CONTENT_PAGE,
				'keys'              => array( 'translatable_post_types', 'query_filter_enabled', 'query_filter_untagged', 'secondary_query_filter_enabled', 'not_found_language_fallback_enabled' ),
			),
			self::TAB_MENUS    => array(
				'label'             => __( 'Navigation menus', 'wakalang' ),
				'icon'              => 'menu',
				'settings_api_page' => self::MENUS_PAGE,
				'keys'              => array( 'menu_assignment_enabled' ),
			),
		);

		if ( $gfmr ) {
			$sections[ self::TAB_GFMR ] = array(
				'label'             => __( 'Markdown Renderer', 'wakalang' ),
				'icon'              => 'editor-code',
				'settings_api_page' => self::GFMR_PAGE,
				'keys'              => array( 'url_mode' ),
			);
		}

		$this->sections = $sections;

		return $this->sections;
	}

	/**
	 * Normalised sidebar entries: Free sections plus add-on entries.
	 *
	 * Add-ons append entries through the {@see SECTIONS_FILTER} filter. WakaLang
	 * re-asserts its own sections (an add-on can neither relabel nor hijack them)
	 * and normalises each add-on entry defensively before it is rendered. See
	 * docs/HOOKS.md for the descriptor contract.
	 *
	 * @return array<string, array<string,mixed>>
	 */
	private function entries() {
		if ( null !== $this->entries ) {
			return $this->entries;
		}

		$free     = array();
		$position = 10;
		foreach ( $this->sections() as $id => $section ) {
			$free[ $id ] = array(
				'id'       => $id,
				'label'    => $section['label'],
				'icon'     => $section['icon'],
				'position' => $position,
				'render'   => null,
				'url'      => '',
				'class'    => '',
			);
			$position   += 10;
		}

		/**
		 * Filter the settings-screen sidebar sections.
		 *
		 * Historically declared for "settings tabs"; the screen is now a left
		 * sidebar, so an entry is a section. Add-ons APPEND their own descriptors
		 * (see docs/HOOKS.md for the shape and rules). WakaLang re-asserts its own
		 * sections afterwards, so an add-on cannot override them.
		 *
		 * @param array<int, array<string,mixed>> $free Free-owned sidebar entries.
		 */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- SECTIONS_FILTER is the wakalang_-prefixed literal 'wakalang_settings_tabs_list'.
		$filtered = apply_filters( self::SECTIONS_FILTER, array_values( $free ) );

		$this->entries = $this->normalize_entries( $filtered, $free );

		return $this->entries;
	}

	/**
	 * Normalise the filtered sidebar entries.
	 *
	 * WakaLang's own sections are re-asserted from $free so an add-on cannot
	 * relabel, reorder over, or attach a renderer to them. Add-on entries (any
	 * id WakaLang does not own) are accepted only after defensive validation: a
	 * sanitised id, a plain-text label kept raw for output-time escaping, an
	 * exclusive render callback OR a same-host url, and sanitised classes.
	 *
	 * @param mixed                              $filtered Filter output (any value a misbehaving filter returned).
	 * @param array<string, array<string,mixed>> $free     Free-owned entries keyed by id.
	 * @return array<string, array<string,mixed>>
	 */
	private function normalize_entries( $filtered, array $free ) {
		$entries = $free;

		if ( ! is_array( $filtered ) ) {
			return $entries;
		}

		foreach ( $filtered as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['id'] ) ) {
				continue;
			}

			$id = sanitize_key( (string) $entry['id'] );
			if ( '' === $id || isset( $free[ $id ] ) ) {
				// Empty, or an attempt to override a Free section — ignore.
				continue;
			}

			$render = ( isset( $entry['render'] ) && is_callable( $entry['render'] ) ) ? $entry['render'] : null;

			$url = '';
			if ( null === $render && isset( $entry['url'] ) ) {
				$candidate = esc_url_raw( (string) $entry['url'] );
				if ( '' !== $candidate && $this->is_same_host_url( $candidate ) ) {
					$url = $candidate;
				}
			}

			// An entry with neither a renderer nor a valid link is not useful.
			if ( null === $render && '' === $url ) {
				continue;
			}

			$class = '';
			if ( isset( $entry['class'] ) ) {
				$parts = preg_split( '/\s+/', (string) $entry['class'], -1, PREG_SPLIT_NO_EMPTY );
				$class = implode( ' ', array_map( 'sanitize_html_class', (array) $parts ) );
			}

			$entries[ $id ] = array(
				'id'       => $id,
				'label'    => isset( $entry['label'] ) ? (string) $entry['label'] : $id,
				'icon'     => isset( $entry['icon'] ) ? sanitize_html_class( (string) $entry['icon'] ) : '',
				'position' => isset( $entry['position'] ) ? (int) $entry['position'] : 999,
				'render'   => $render,
				'url'      => $url,
				'class'    => $class,
			);
		}

		uasort(
			$entries,
			static function ( $a, $b ) {
				return $a['position'] <=> $b['position'];
			}
		);

		return $entries;
	}

	/**
	 * Whether a URL points at the current site host (sidebar link guard).
	 *
	 * @param string $url Candidate URL.
	 * @return bool
	 */
	private function is_same_host_url( $url ) {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( null === $host || '' === $host ) {
			// Relative URL — same host by definition.
			return true;
		}

		$home = wp_parse_url( home_url(), PHP_URL_HOST );

		return is_string( $home ) && strtolower( (string) $host ) === strtolower( $home );
	}

	/**
	 * URL to the Navigation menus tab, anchored at the assignment section.
	 *
	 * Exposed so callers (e.g. MenuAssignmentNotice) can link to the section
	 * without knowing how the tab, section and page slugs compose into a URL.
	 *
	 * @return string
	 */
	public static function menu_assignment_url() {
		return add_query_arg(
			'tab',
			self::TAB_MENUS,
			menu_page_url( self::PAGE_SLUG, false )
		) . '#' . self::MENUS_SECTION;
	}

	/**
	 * Preserve settings stored in the same option but hidden on another section.
	 *
	 * @param string[] $visible_keys Keys rendered as normal fields.
	 * @return void
	 */
	private function render_hidden_settings_fields( array $visible_keys ) {
		$settings = $this->options->get_settings();

		foreach ( Options::default_settings() as $key => $default ) {
			if ( in_array( $key, $visible_keys, true ) ) {
				continue;
			}

			$value = isset( $settings[ $key ] ) ? $settings[ $key ] : $default;
			if ( is_bool( $default ) ) {
				$value = ! empty( $value ) ? '1' : '0';
				?>
				<input type="hidden" name="<?php echo esc_attr( Options::SETTINGS . '[' . $key . ']' ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" />
				<?php
			} elseif ( is_array( $default ) ) {
				$values = is_array( $value ) ? $value : $default;
				foreach ( $values as $entry ) {
					if ( ! is_scalar( $entry ) ) {
						continue;
					}
					?>
					<input type="hidden" name="<?php echo esc_attr( Options::SETTINGS . '[' . $key . '][]' ); ?>" value="<?php echo esc_attr( (string) $entry ); ?>" />
					<?php
				}
			} else {
				?>
				<input type="hidden" name="<?php echo esc_attr( Options::SETTINGS . '[' . $key . ']' ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" />
				<?php
			}
		}
	}
}
