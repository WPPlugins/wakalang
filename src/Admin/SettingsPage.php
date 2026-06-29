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
	 * Detects which navigation the site's core/navigation blocks reference.
	 *
	 * @var NavigationRefDetector
	 */
	private $navigation_detector;

	/**
	 * Memoised tab definitions for the current request.
	 *
	 * @var array<string, array{label: string, page: string}>|null
	 */
	private $tabs;

	/**
	 * Constructor.
	 *
	 * @param Options                    $options             Options gateway.
	 * @param LanguageRepository|null    $repository          Language registry (defaults to one over $options).
	 * @param MenuLocations|null         $menu_locations      Menu-location assignment store.
	 * @param NavigationRefs|null        $navigation_refs     Navigation-ref assignment store.
	 * @param NavigationRefDetector|null $navigation_detector Navigation-ref detector (referenced-ref discovery).
	 */
	public function __construct( Options $options, LanguageRepository $repository = null, MenuLocations $menu_locations = null, NavigationRefs $navigation_refs = null, NavigationRefDetector $navigation_detector = null ) {
		$this->options             = $options;
		$this->repository          = $repository ? $repository : new LanguageRepository( $options );
		$this->menu_locations      = $menu_locations ? $menu_locations : new MenuLocations();
		$this->navigation_refs     = $navigation_refs ? $navigation_refs : new NavigationRefs();
		$this->navigation_detector = $navigation_detector ? $navigation_detector : new NavigationRefDetector();
	}

	/**
	 * Hook into the admin.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'update_option_' . Options::SETTINGS, array( $this, 'maybe_flush_rewrite_rules' ), 10, 3 );
	}

	/**
	 * Add the Settings submenu under the WakaLang menu.
	 *
	 * @return void
	 */
	public function register_menu() {
		$hook = add_submenu_page(
			LanguagesPage::MENU_SLUG,
			__( 'WakaLang Settings', 'wakalang' ),
			__( 'Settings', 'wakalang' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render' )
		);

		( new HelpTabs() )->register( $hook );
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
			__( 'Language & URL behaviour', 'wakalang' ),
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
			'enable_x_default',
			__( 'Emit hreflang x-default', 'wakalang' ),
			array( $this, 'render_checkbox_field' ),
			self::PAGE_SLUG,
			self::SECTION,
			array( 'key' => 'enable_x_default' )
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
			'query_filter_enabled',
			__( 'Filter post listings by language', 'wakalang' ),
			array( $this, 'render_checkbox_field' ),
			self::PAGE_SLUG,
			self::SECTION,
			array(
				'key'         => 'query_filter_enabled',
				'description' => __( 'Limit the blog index, archives and search results to posts that belong in the current URL language (e.g. /en/ shows only English posts).', 'wakalang' ),
			)
		);

		add_settings_field(
			'query_filter_untagged',
			__( 'Posts with no language assigned', 'wakalang' ),
			array( $this, 'render_query_filter_untagged_field' ),
			self::PAGE_SLUG,
			self::SECTION
		);

		add_settings_field(
			'secondary_query_filter_enabled',
			__( 'Also filter widgets, blocks and other secondary queries', 'wakalang' ),
			array( $this, 'render_checkbox_field' ),
			self::PAGE_SLUG,
			self::SECTION,
			array(
				'key'         => 'secondary_query_filter_enabled',
				'description' => __( 'Extend the language scope to secondary post queries such as Recent Posts widgets and Latest Posts blocks, not just the main listing. Requires the option above to be enabled. A theme can keep a specific query showing every language with the wakalang_filter_secondary_queries filter.', 'wakalang' ),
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
			'show_switcher',
			__( 'Show language switcher', 'wakalang' ),
			array( $this, 'render_checkbox_field' ),
			self::PAGE_SLUG,
			self::SECTION,
			array(
				'key'         => 'show_switcher',
				'description' => __( 'Globally show or hide the language switcher (shortcode, block and template function) without removing where it is placed.', 'wakalang' ),
			)
		);

		add_settings_field(
			'switcher_display_mode',
			__( 'Language switcher display', 'wakalang' ),
			array( $this, 'render_switcher_display_mode_field' ),
			self::PAGE_SLUG,
			self::SECTION
		);

		add_settings_field(
			'switcher_location',
			__( 'Language switcher position', 'wakalang' ),
			array( $this, 'render_switcher_location_field' ),
			self::PAGE_SLUG,
			self::SECTION
		);

		add_settings_field(
			'delete_data_on_uninstall',
			__( 'Delete all WakaLang data on uninstall', 'wakalang' ),
			array( $this, 'render_checkbox_field' ),
			self::PAGE_SLUG,
			self::SECTION,
			array( 'key' => 'delete_data_on_uninstall' )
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
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'WakaLang — Settings', 'wakalang' ); ?></h1>
			<p>
				<a href="<?php echo esc_url( menu_page_url( GuidePage::PAGE_SLUG, false ) ); ?>">
					<?php esc_html_e( 'Open the WakaLang Guide for setup steps, FAQ, troubleshooting, and support information.', 'wakalang' ); ?>
				</a>
			</p>
			<?php
			$active_tab = $this->active_tab();
			$this->render_tabs( $active_tab );
			?>
			<form method="post" action="options.php">
				<?php
				settings_fields( self::OPTION_GROUP );
				$this->render_hidden_settings_fields( $this->visible_setting_keys( $active_tab ) );
				do_settings_sections( $this->settings_page_for_tab( $active_tab ) );
				submit_button();
				?>
			</form>
		</div>
		<?php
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
	 * Current settings tab.
	 *
	 * @return string
	 */
	private function active_tab() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab selection for display; the value is whitelisted against the available tabs below.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : self::TAB_GENERAL;

		return isset( $this->tabs()[ $tab ] ) ? $tab : self::TAB_GENERAL;
	}

	/**
	 * Tab definitions for the current request, keyed by slug.
	 *
	 * Single source of truth for each tab's label and Settings API page slug, so
	 * adding a tab means adding one entry here. The Navigation menus tab is always
	 * present; the Markdown Renderer tab only appears when that plugin is active.
	 * The result is memoised because both active_tab() and render_tabs() consume
	 * it within a single render.
	 *
	 * @return array<string, array{label: string, page: string}>
	 */
	private function tabs() {
		if ( null === $this->tabs ) {
			$tabs = array(
				self::TAB_GENERAL => array(
					'label' => __( 'General', 'wakalang' ),
					'page'  => self::PAGE_SLUG,
				),
				self::TAB_MENUS   => array(
					'label' => __( 'Navigation menus', 'wakalang' ),
					'page'  => self::MENUS_PAGE,
				),
			);

			if ( $this->markdown_renderer_active() ) {
				$tabs[ self::TAB_GFMR ] = array(
					'label' => __( 'Markdown Renderer', 'wakalang' ),
					'page'  => self::GFMR_PAGE,
				);
			}

			$this->tabs = $tabs;
		}

		return $this->tabs;
	}

	/**
	 * Render the settings tab bar.
	 *
	 * @param string $active_tab Active tab slug.
	 * @return void
	 */
	private function render_tabs( $active_tab ) {
		$base = menu_page_url( self::PAGE_SLUG, false );
		?>
		<h2 class="nav-tab-wrapper">
			<?php foreach ( $this->tabs() as $tab => $definition ) : ?>
				<?php
				$url     = self::TAB_GENERAL === $tab ? $base : add_query_arg( array( 'tab' => $tab ), $base );
				$classes = 'nav-tab' . ( $active_tab === $tab ? ' nav-tab-active' : '' );
				?>
				<a class="<?php echo esc_attr( $classes ); ?>" href="<?php echo esc_url( $url ); ?>" <?php echo $active_tab === $tab ? 'aria-current="page"' : ''; ?>>
					<?php echo esc_html( $definition['label'] ); ?>
				</a>
			<?php endforeach; ?>
		</h2>
		<?php
	}

	/**
	 * The Settings API page slug for a tab.
	 *
	 * @param string $tab Tab slug.
	 * @return string
	 */
	private function settings_page_for_tab( $tab ) {
		$tabs = $this->tabs();

		return isset( $tabs[ $tab ] ) ? $tabs[ $tab ]['page'] : self::PAGE_SLUG;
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
	 * Settings keys visible on the active tab.
	 *
	 * @param string $tab Tab slug.
	 * @return string[]
	 */
	private function visible_setting_keys( $tab ) {
		if ( self::TAB_GFMR === $tab ) {
			return array( 'url_mode' );
		}

		if ( self::TAB_MENUS === $tab ) {
			return array( 'menu_assignment_enabled' );
		}

		$keys = array(
			'fallback_mode',
			'enable_x_default',
			'detect_browser_language_on_root',
			'enable_locale_switch',
			'query_filter_enabled',
			'query_filter_untagged',
			'secondary_query_filter_enabled',
			'store_preferred_language_cookie',
			'show_switcher',
			'switcher_display_mode',
			'switcher_location',
			'delete_data_on_uninstall',
		);

		if ( ! $this->markdown_renderer_active() ) {
			array_unshift( $keys, 'url_mode' );
		}

		return $keys;
	}

	/**
	 * Preserve settings stored in the same option but hidden on another tab.
	 *
	 * @param string[] $visible_keys Keys rendered as normal fields.
	 * @return void
	 */
	private function render_hidden_settings_fields( array $visible_keys ) {
		$settings = $this->options->get_settings();

		foreach ( Options::default_settings() as $key => $default ) {
			if ( in_array( $key, $visible_keys, true ) || is_array( $default ) ) {
				continue;
			}

			$value = isset( $settings[ $key ] ) ? $settings[ $key ] : $default;
			if ( is_bool( $default ) ) {
				$value = ! empty( $value ) ? '1' : '0';
			}
			?>
			<input type="hidden" name="<?php echo esc_attr( Options::SETTINGS . '[' . $key . ']' ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" />
			<?php
		}
	}
}
