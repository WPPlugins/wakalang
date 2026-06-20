<?php
/**
 * "Settings" admin screen.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

use WakaLang\Infrastructure\Options;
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

	const PAGE_SLUG    = 'wakalang-settings';
	const OPTION_GROUP = 'wakalang_settings_group';
	const SECTION      = 'wakalang_settings_section';
	const GFMR_PAGE    = 'wakalang-settings-markdown-renderer';
	const GFMR_SECTION = 'wakalang_markdown_renderer_section';
	const TAB_GENERAL  = 'general';
	const TAB_GFMR     = 'markdown-renderer';

	/**
	 * Options gateway.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Constructor.
	 *
	 * @param Options $options Options gateway.
	 */
	public function __construct( Options $options ) {
		$this->options = $options;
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
		add_submenu_page(
			LanguagesPage::MENU_SLUG,
			__( 'WakaLang Settings', 'wakalang' ),
			__( 'Settings', 'wakalang' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render' )
		);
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
	 * Flush rewrite rules when the URL mode changes.
	 *
	 * @param mixed  $old_value Previous settings.
	 * @param mixed  $value     New settings.
	 * @param string $option    Option name.
	 * @return void
	 */
	public function maybe_flush_rewrite_rules( $old_value, $value, $option ) {
		unset( $option );

		$old_mode = is_array( $old_value ) && isset( $old_value['url_mode'] ) ? (string) $old_value['url_mode'] : 'prefix_all';
		$new_mode = is_array( $value ) && isset( $value['url_mode'] ) ? (string) $value['url_mode'] : 'prefix_all';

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
		if ( ! $this->markdown_renderer_active() ) {
			return self::TAB_GENERAL;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab selection for display; the value is whitelisted on the next line.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : self::TAB_GENERAL;

		return self::TAB_GFMR === $tab ? self::TAB_GFMR : self::TAB_GENERAL;
	}

	/**
	 * Render settings tabs when optional integration tabs are available.
	 *
	 * @param string $active_tab Active tab slug.
	 * @return void
	 */
	private function render_tabs( $active_tab ) {
		if ( ! $this->markdown_renderer_active() ) {
			return;
		}

		$tabs = array(
			self::TAB_GENERAL => __( 'General', 'wakalang' ),
			self::TAB_GFMR    => __( 'Markdown Renderer', 'wakalang' ),
		);
		$base = menu_page_url( self::PAGE_SLUG, false );
		?>
		<h2 class="nav-tab-wrapper">
			<?php foreach ( $tabs as $tab => $label ) : ?>
				<?php
				$url     = self::TAB_GENERAL === $tab ? $base : add_query_arg( array( 'tab' => $tab ), $base );
				$classes = 'nav-tab' . ( $active_tab === $tab ? ' nav-tab-active' : '' );
				?>
				<a class="<?php echo esc_attr( $classes ); ?>" href="<?php echo esc_url( $url ); ?>" <?php echo $active_tab === $tab ? 'aria-current="page"' : ''; ?>>
					<?php echo esc_html( $label ); ?>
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
		return self::TAB_GFMR === $tab ? self::GFMR_PAGE : self::PAGE_SLUG;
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

		$keys = array(
			'fallback_mode',
			'enable_x_default',
			'detect_browser_language_on_root',
			'enable_locale_switch',
			'query_filter_enabled',
			'query_filter_untagged',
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
