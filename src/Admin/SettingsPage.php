<?php
/**
 * "Settings" admin screen.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

use WakaLang\Admin\Settings\ContentSchemaRenderer;
use WakaLang\Admin\Settings\FieldMarkup;
use WakaLang\Admin\Settings\HiddenFieldPreserver;
use WakaLang\Admin\Settings\MenuAssignmentRenderer;
use WakaLang\Admin\Settings\SettingsSidebar;
use WakaLang\Admin\Settings\SimpleSectionsRegistrar;
use WakaLang\Infrastructure\BlockRefDetector;
use WakaLang\Infrastructure\BlockRefs;
use WakaLang\Infrastructure\MenuLocations;
use WakaLang\Infrastructure\NavigationRefDetector;
use WakaLang\Infrastructure\NavigationRefs;
use WakaLang\Infrastructure\Options;
use WakaLang\Infrastructure\TranslatablePostTypes;
use WakaLang\Language\LanguageRepository;
use WakaLang\Schema\ContentSchemaProvider;
use WakaLang\Schema\ContentSchemaRegistry;
use WakaLang\Schema\FieldRule;
use WakaLang\Schema\UiSchemaOption;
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
	const SCHEMA_PAGE      = 'wakalang-settings-schema';
	const SCHEMA_SECTION   = 'wakalang_schema_section';
	const TAB_SCHEMA       = 'schema';

	/**
	 * The free-text "add" row key pairs shipped by
	 * {@see ContentSchemaRenderer::render_add_meta_rows()} /
	 * {@see ContentSchemaRenderer::render_add_block_rows()}: identifiers keyed
	 * by their paired action-array key.
	 *
	 * @var array<string,string>
	 */
	const SUBMISSION_ADD_PAIRS = array(
		self::ADD_META_KEY  => 'add_meta_action',
		self::ADD_BLOCK_KEY => 'add_block_action',
	);

	/**
	 * Free-text add-row form keys.
	 *
	 * @var string
	 */
	const ADD_META_KEY  = 'add_meta';
	const ADD_BLOCK_KEY = 'add_block';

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
	 * Per-language synced-pattern / template-part assignment store.
	 *
	 * @var BlockRefs
	 */
	private $block_refs;

	/**
	 * Shared single-purpose field-body renderer (General/Switcher/SEO/Content).
	 *
	 * @var FieldMarkup
	 */
	private $fields;

	/**
	 * Registers the General/Switcher/SEO/Content sections' Settings API fields.
	 *
	 * @var SimpleSectionsRegistrar
	 */
	private $simple_sections;

	/**
	 * Renders (and registers) the Navigation menus section.
	 *
	 * @var MenuAssignmentRenderer
	 */
	private $menu_assignment;

	/**
	 * Add-on sidebar-entry normalisation (the {@see SECTIONS_FILTER} extension seam).
	 *
	 * @var SettingsSidebar
	 */
	private $sidebar;

	/**
	 * Cross-tab hidden-field preservation.
	 *
	 * @var HiddenFieldPreserver
	 */
	private $hidden_fields;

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
	 * The Content-schema policy matrix (issue #717).
	 *
	 * @var ContentSchemaRenderer
	 */
	private $schema_renderer;

	/**
	 * Constructor.
	 *
	 * @param Options                    $options             Options gateway.
	 * @param LanguageRepository|null    $repository          Language registry (defaults to one over $options).
	 * @param MenuLocations|null         $menu_locations      Menu-location assignment store.
	 * @param NavigationRefs|null        $navigation_refs     Navigation-ref assignment store.
	 * @param NavigationRefDetector|null $navigation_detector Navigation-ref detector (referenced-ref discovery).
	 * @param BlockRefs|null             $block_refs          Block-ref assignment store.
	 * @param BlockRefDetector|null      $block_detector      Block-ref detector.
	 * @param TranslatablePostTypes|null $translatable_post_types Translatable post-type resolver.
	 * @param ContentSchemaProvider|null $content_schema      Resolved content-schema provider (defaults to the live registry).
	 */
	public function __construct( Options $options, ?LanguageRepository $repository = null, ?MenuLocations $menu_locations = null, ?NavigationRefs $navigation_refs = null, ?NavigationRefDetector $navigation_detector = null, ?BlockRefs $block_refs = null, ?BlockRefDetector $block_detector = null, ?TranslatablePostTypes $translatable_post_types = null, ?ContentSchemaProvider $content_schema = null ) {
		$this->options         = $options;
		$this->repository      = $repository ? $repository : new LanguageRepository( $options );
		$this->menu_locations  = $menu_locations ? $menu_locations : new MenuLocations();
		$this->navigation_refs = $navigation_refs ? $navigation_refs : new NavigationRefs();
		$this->block_refs      = $block_refs ? $block_refs : new BlockRefs();

		$navigation_detector     = $navigation_detector ? $navigation_detector : new NavigationRefDetector();
		$block_detector          = $block_detector ? $block_detector : new BlockRefDetector();
		$translatable_post_types = $translatable_post_types ? $translatable_post_types : new TranslatablePostTypes( $options );
		$content_schema          = $content_schema ? $content_schema : new ContentSchemaRegistry();

		$this->fields          = new FieldMarkup( $options, $translatable_post_types );
		$this->simple_sections = new SimpleSectionsRegistrar( $this->fields );
		$this->menu_assignment = new MenuAssignmentRenderer( $options, $this->repository, $this->menu_locations, $this->navigation_refs, $navigation_detector, $this->fields, self::MENUS_SECTION, $this->block_refs, $block_detector );
		$this->sidebar         = new SettingsSidebar();
		$this->hidden_fields   = new HiddenFieldPreserver( $options );
		$this->schema_renderer = new ContentSchemaRenderer( $translatable_post_types, $content_schema );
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

		register_setting(
			self::OPTION_GROUP,
			BlockRefs::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_block_refs' ),
				'default'           => array(),
			)
		);

		$markdown_renderer = $this->markdown_renderer_active();

		$this->simple_sections->register_general( self::PAGE_SLUG, self::SECTION, $markdown_renderer );
		$this->simple_sections->register_switcher( self::SWITCHER_PAGE, self::SWITCHER_SECTION );
		$this->simple_sections->register_seo( self::SEO_PAGE, self::SEO_SECTION );
		$this->simple_sections->register_content( self::CONTENT_PAGE, self::CONTENT_SECTION );
		$this->register_schema_section();

		$this->menu_assignment->register( self::MENUS_PAGE, self::MENUS_SECTION );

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
				array( $this->fields, 'render_url_mode_field' ),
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
				$this->hidden_fields->render( $sections[ $active ]['keys'] );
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
	 * Register the Content schema section and its option (issue #717).
	 *
	 * Like the Navigation menus store the option lives outside
	 * `wakalang_settings` but is saved by the same options.php form: when the
	 * Content schema section is absent from the submitted tab the option is
	 * not in POST and update_option() is never reached, so the stored value
	 * survives (see sanitize_content_schema() for the defensive counterpart).
	 *
	 * @return void
	 */
	private function register_schema_section() {
		register_setting(
			self::OPTION_GROUP,
			UiSchemaOption::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_content_schema' ),
				'default'           => array(),
			)
		);

		add_settings_section(
			self::SCHEMA_SECTION,
			__( 'Content schema', 'wakalang' ),
			array( $this->schema_renderer, 'render_intro' ),
			self::SCHEMA_PAGE
		);

		add_settings_field(
			'content_schema_definitions',
			__( 'Field policies', 'wakalang' ),
			array( $this->schema_renderer, 'render_definitions_field' ),
			self::SCHEMA_PAGE,
			self::SCHEMA_SECTION
		);
	}

	/**
	 * Sanitise the submitted Content schema declarations.
	 *
	 * Pairs the free-text "add" rows with their action selects, then delegates
	 * the whole map to {@see UiSchemaOption::sanitize()} (allow-list only;
	 * secret/auth keys locked to ignore). When the section is absent from the
	 * submitted tab (value is not the array) the stored value is preserved,
	 * mirroring {@see sanitize_menu_locations()}.
	 *
	 * @param mixed $value Raw submitted value, or null when not submitted.
	 * @return array<string,mixed>
	 */
	public function sanitize_content_schema( $value ) {
		if ( ! is_array( $value ) ) {
			$existing = get_option( UiSchemaOption::OPTION, array() );

			return is_array( $existing ) ? $existing : array();
		}

		foreach ( self::SUBMISSION_ADD_PAIRS as $keys_key => $actions_key ) {
			$keys    = isset( $value[ $keys_key ] ) && is_array( $value[ $keys_key ] ) ? $value[ $keys_key ] : array();
			$actions = isset( $value[ $actions_key ] ) && is_array( $value[ $actions_key ] ) ? $value[ $actions_key ] : array();

			unset( $value[ $keys_key ], $value[ $actions_key ] );

			foreach ( $keys as $index => $raw_identifier ) {
				$identifier = trim( (string) $raw_identifier );
				$action     = isset( $actions[ $index ] ) ? (string) $actions[ $index ] : FieldRule::ACTION_IGNORE;

				if ( '' === $identifier ) {
					continue;
				}

				if ( self::ADD_META_KEY === (string) $keys_key ) {
					if ( ! preg_match( '/^[a-zA-Z0-9_.\-]{1,190}$/', $identifier ) ) {
						continue;
					}

					$value[ FieldRule::KIND_META ][ $identifier ] = $action;
					continue;
				}

				$pair = self::split_block_identifier( $identifier );
				if ( null === $pair ) {
					continue;
				}

				list( $block, $attribute )                              = $pair;
				$value[ FieldRule::KIND_BLOCK ][ $block ][ $attribute ] = $action;
			}
		}

		return UiSchemaOption::sanitize( $value );
	}

	/**
	 * Split a "block::attribute" free-text identifier into its two halves.
	 *
	 * @param string $identifier Raw identifier.
	 * @return array{0:string,1:string}|null
	 */
	private static function split_block_identifier( $identifier ) {
		$pos = strpos( $identifier, '::' );
		if ( false === $pos ) {
			return null;
		}

		$block     = trim( substr( $identifier, 0, $pos ) );
		$attribute = trim( substr( $identifier, $pos + 2 ) );

		if ( '' === $block || '' === $attribute ) {
			return null;
		}

		return array( $block, $attribute );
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
	 * Render the fallback-mode select.
	 *
	 * @return void
	 */
	public function render_fallback_field() {
		$this->fields->render_fallback_field();
	}

	/**
	 * Render the URL-mode select.
	 *
	 * @return void
	 */
	public function render_url_mode_field() {
		$this->fields->render_url_mode_field();
	}

	/**
	 * Render the language-switcher placement select.
	 *
	 * @return void
	 */
	public function render_switcher_location_field() {
		$this->fields->render_switcher_location_field();
	}

	/**
	 * Render the unassigned-posts policy select.
	 *
	 * @return void
	 */
	public function render_query_filter_untagged_field() {
		$this->fields->render_query_filter_untagged_field();
	}

	/**
	 * Render the language-switcher display-mode select.
	 *
	 * @return void
	 */
	public function render_switcher_display_mode_field() {
		$this->fields->render_switcher_display_mode_field();
	}

	/**
	 * Render the language-switcher structural style select.
	 *
	 * @return void
	 */
	public function render_switcher_style_field() {
		$this->fields->render_switcher_style_field();
	}

	/**
	 * Render the additional public post-type checklist.
	 *
	 * @return void
	 */
	public function render_translatable_post_types_field() {
		$this->fields->render_translatable_post_types_field();
	}

	/**
	 * Render a boolean checkbox field.
	 *
	 * @param array<string,string> $args Field args (expects 'key').
	 * @return void
	 */
	public function render_checkbox_field( $args ) {
		$this->fields->render_checkbox_field( $args );
	}

	/**
	 * Render the hreflang x-default URL field.
	 *
	 * @return void
	 */
	public function render_x_default_url_field() {
		$this->fields->render_x_default_url_field();
	}

	/**
	 * Short description above the Navigation menus section.
	 *
	 * @return void
	 */
	public function render_menus_section_intro() {
		$this->menu_assignment->render_menus_section_intro();
	}

	/**
	 * Render the per-location, per-language menu assignment table.
	 *
	 * @return void
	 */
	public function render_menu_assignments_field() {
		$this->menu_assignment->render_menu_assignments_field();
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
	 * @return void
	 */
	public function render_navigation_refs_field() {
		$this->menu_assignment->render_navigation_refs_field();
	}

	/**
	 * Render synced-pattern and template-part matrices (delegated).
	 *
	 * @return void
	 */
	public function render_block_pattern_refs_field() {
		$this->menu_assignment->render_block_pattern_refs_field();
	}

	/**
	 * Render template-part matrix (delegated).
	 *
	 * @return void
	 */
	public function render_block_template_part_refs_field() {
		$this->menu_assignment->render_block_template_part_refs_field();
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
	 * Sanitise synced-pattern and template-part assignment matrices.
	 *
	 * @param mixed $value Raw submitted value, or null when the menus tab was not posted.
	 * @return array<string,mixed>
	 */
	public function sanitize_block_refs( $value ) {
		if ( ! is_array( $value ) ) {
			$existing = get_option( BlockRefs::OPTION, array() );

			return is_array( $existing ) ? $existing : array();
		}

		$allowed_codes = array();
		foreach ( $this->repository->enabled() as $language ) {
			if ( ! $language->is_default() ) {
				$allowed_codes[] = $language->code();
			}
		}

		$pattern_ids = get_posts(
			array(
				'post_type'   => 'wp_block',
				'post_status' => 'publish',
				'numberposts' => -1,
				'fields'      => 'ids',
			)
		);

		$part_slugs = array();
		if ( function_exists( 'get_block_templates' ) ) {
			foreach ( get_block_templates( array(), 'wp_template_part' ) as $part ) {
				$slug = (string) $part->slug;
				if ( '' !== $slug ) {
					$part_slugs[] = $slug;
				}
			}
		}

		$raw_patterns = isset( $value['patterns'] ) && is_array( $value['patterns'] ) ? $value['patterns'] : array();
		$raw_parts    = isset( $value['template_parts'] ) && is_array( $value['template_parts'] ) ? $value['template_parts'] : array();

		$patterns = $this->block_refs->sanitize_patterns( $raw_patterns, $pattern_ids, $allowed_codes );
		$parts    = $this->block_refs->sanitize_template_parts( $raw_parts, $part_slugs, $allowed_codes );

		return array(
			'patterns'       => $patterns,
			'template_parts' => $parts,
		);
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
			'language_suggestion_banner_enabled',
			'delete_data_on_uninstall',
			'wpml_compat',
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
				'keys'              => array( 'show_switcher', 'switcher_display_mode', 'switcher_flag_style', 'switcher_flag_english', 'switcher_style', 'switcher_location', 'admin_bar_language_menu_enabled' ),
			),
			self::TAB_SEO      => array(
				'label'             => __( 'SEO & hreflang', 'wakalang' ),
				'icon'              => 'search',
				'settings_api_page' => self::SEO_PAGE,
				'keys'              => array( 'enable_x_default', 'x_default_url', 'sitemap_force_core_with_seo_plugin', 'emit_og_locale' ),
			),
			self::TAB_CONTENT  => array(
				'label'             => __( 'Content & queries', 'wakalang' ),
				'icon'              => 'filter',
				'settings_api_page' => self::CONTENT_PAGE,
				'keys'              => array( 'translatable_post_types', 'query_filter_enabled', 'query_filter_untagged', 'secondary_query_filter_enabled', 'term_query_filter_enabled', 'not_found_language_fallback_enabled', 'missing_translation_mode', 'translation_alias_redirect' ),
			),
			self::TAB_SCHEMA   => array(
				'label'             => __( 'Content schema', 'wakalang' ),
				'icon'              => 'editor-table',
				'settings_api_page' => self::SCHEMA_PAGE,
				// No wakalang_settings keys: the Content schema option is a
				// separate registered setting, so the cross-tab preservation
				// must render every settings key hidden here.
				'keys'              => array(),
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

		$this->entries = $this->sidebar->normalize( self::SECTIONS_FILTER, $free );

		return $this->entries;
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
}
