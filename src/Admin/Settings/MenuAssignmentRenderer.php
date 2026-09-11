<?php
/**
 * "Navigation menus" sidebar section for the Settings screen.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin\Settings;

use WakaLang\Infrastructure\BlockRefDetector;
use WakaLang\Infrastructure\BlockRefs;
use WakaLang\Infrastructure\MenuLocations;
use WakaLang\Infrastructure\NavigationRefDetector;
use WakaLang\Infrastructure\NavigationRefs;
use WakaLang\Language\LanguageRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Registers and renders the per-language classic-menu and block-navigation
 * assignment tables (PRODUCT_SPEC §9.5 "Navigation menus" tab). Split out of
 * {@see \WakaLang\Admin\SettingsPage}: this is the single largest, most
 * self-contained cluster on the Settings screen. Sanitisation of the two
 * matrix options stays on {@see \WakaLang\Admin\SettingsPage} itself (it
 * gates what the Settings API persists, not what this class renders).
 */
class MenuAssignmentRenderer {

	/**
	 * Options gateway.
	 *
	 * @var \WakaLang\Infrastructure\Options
	 */
	private $options;

	/**
	 * Language registry.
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
	 * Per-language synced-pattern and template-part assignment store.
	 *
	 * @var BlockRefs
	 */
	private $block_refs;

	/**
	 * Detects synced patterns and template parts referenced by the theme.
	 *
	 * @var BlockRefDetector
	 */
	private $block_detector;

	/**
	 * Shared checkbox-field renderer.
	 *
	 * @var FieldMarkup
	 */
	private $fields;

	/**
	 * Section anchor id, so {@see \WakaLang\Admin\MenuAssignmentNotice} can keep
	 * linking to `#<id>` without this class knowing the owning page's constants.
	 *
	 * @var string
	 */
	private $section_anchor;

	/**
	 * Constructor.
	 *
	 * @param \WakaLang\Infrastructure\Options $options             Options gateway.
	 * @param LanguageRepository               $repository          Language registry.
	 * @param MenuLocations                    $menu_locations      Menu-location assignment store.
	 * @param NavigationRefs                   $navigation_refs     Navigation-ref assignment store.
	 * @param NavigationRefDetector            $navigation_detector Navigation-ref detector.
	 * @param FieldMarkup                      $fields              Shared checkbox-field renderer.
	 * @param string                           $section_anchor      Section anchor id (matches the Settings API section id).
	 * @param BlockRefs|null                   $block_refs          Block-ref assignment store.
	 * @param BlockRefDetector|null            $block_detector      Block-ref detector.
	 */
	public function __construct( \WakaLang\Infrastructure\Options $options, LanguageRepository $repository, MenuLocations $menu_locations, NavigationRefs $navigation_refs, NavigationRefDetector $navigation_detector, FieldMarkup $fields, $section_anchor, ?BlockRefs $block_refs = null, ?BlockRefDetector $block_detector = null ) {
		$this->options             = $options;
		$this->repository          = $repository;
		$this->menu_locations      = $menu_locations;
		$this->navigation_refs     = $navigation_refs;
		$this->navigation_detector = $navigation_detector;
		$this->block_refs          = $block_refs ? $block_refs : new BlockRefs();
		$this->block_detector      = $block_detector ? $block_detector : new BlockRefDetector();
		$this->fields              = $fields;
		$this->section_anchor      = (string) $section_anchor;
	}

	/**
	 * Register the Navigation menus section's fields.
	 *
	 * @param string $page    Settings API page slug.
	 * @param string $section Settings API section id.
	 * @return void
	 */
	public function register( $page, $section ) {
		add_settings_section( $section, __( 'Navigation menus', 'wakalang' ), array( $this, 'render_menus_section_intro' ), $page );

		add_settings_field(
			'menu_assignment_enabled',
			__( 'Assign a menu per language', 'wakalang' ),
			array( $this->fields, 'render_checkbox_field' ),
			$page,
			$section,
			array(
				'key'         => 'menu_assignment_enabled',
				'description' => __( 'Show the menu you assign for each language at its theme location (e.g. /en/ shows the English menu). Only menus placed through a theme menu location are affected.', 'wakalang' ),
			)
		);

		add_settings_field(
			'wakalang_menu_locations',
			__( 'Menu by location and language', 'wakalang' ),
			array( $this, 'render_menu_assignments_field' ),
			$page,
			$section
		);

		add_settings_field(
			'wakalang_navigation_refs',
			__( 'Block navigation by language', 'wakalang' ),
			array( $this, 'render_navigation_refs_field' ),
			$page,
			$section
		);

		add_settings_field(
			'wakalang_block_refs_patterns',
			__( 'Synced patterns by language', 'wakalang' ),
			array( $this, 'render_block_pattern_refs_field' ),
			$page,
			$section
		);

		add_settings_field(
			'wakalang_block_refs_parts',
			__( 'Template parts by language', 'wakalang' ),
			array( $this, 'render_block_template_part_refs_field' ),
			$page,
			$section
		);
	}

	/**
	 * Short description above the Navigation menus section.
	 *
	 * @return void
	 */
	public function render_menus_section_intro() {
		// Explicit scroll anchor: do_settings_sections() does not give the section
		// an id, so MenuAssignmentNotice links here via #MENUS_SECTION.
		printf( '<span id="%s"></span>', esc_attr( $this->section_anchor ) );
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
	 * Render the per-language synced-pattern (core/block) matrix.
	 *
	 * @return void
	 */
	public function render_block_pattern_refs_field() {
		$patterns = get_posts(
			array(
				'post_type'   => 'wp_block',
				'post_status' => 'publish',
				'numberposts' => -1,
				'orderby'     => 'title',
				'order'       => 'ASC',
			)
		);

		if ( empty( $patterns ) ) {
			?>
			<p class="description" role="status">
				<?php esc_html_e( 'This site has no synced patterns yet. Create one under Appearance → Editor → Patterns, then return here to map it per language.', 'wakalang' ); ?>
			</p>
			<?php
			return;
		}

		$detection   = $this->block_detector->detect();
		$assignments = $this->block_refs->get_pattern_assignments();
		$base_refs   = $this->block_pattern_base_refs( $detection, $assignments );

		$this->render_block_refs_disabled_notice();

		if ( empty( $base_refs ) ) {
			?>
			<p class="description" role="status">
				<?php esc_html_e( 'No template references a synced pattern yet. Insert a Pattern block in the Site Editor; each referenced pattern then appears below to map per language.', 'wakalang' ); ?>
			</p>
			<?php
			return;
		}

		$titles = array();
		foreach ( $patterns as $pattern ) {
			$id = (int) $pattern->ID;
			if ( $id > 0 ) {
				$titles[ $id ] = $this->pattern_title( $pattern );
			}
		}

		$languages = $this->non_default_languages();
		?>
		<table class="widefat striped">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Base pattern', 'wakalang' ); ?></th>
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
							echo esc_html( $titles[ $base_ref ] ?? $this->pattern_name( $base_ref ) );
							echo ' ';
							esc_html_e( '(default)', 'wakalang' );
							?>
						</th>
						<?php foreach ( $languages as $language ) : ?>
							<?php
							$selected = isset( $assignments[ $base_ref ][ $language->code() ] )
								? (int) $assignments[ $base_ref ][ $language->code() ]
								: 0;
							$this->render_pattern_matrix_cell( $base_ref, $language, $patterns, $selected );
							?>
						<?php endforeach; ?>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<p class="description"><?php esc_html_e( 'Each row is a synced pattern your theme references. Choose the pattern to show for each other language, or leave it the same as the default.', 'wakalang' ); ?></p>
		<?php
	}

	/**
	 * Render the per-language template-part slug matrix.
	 *
	 * @return void
	 */
	public function render_block_template_part_refs_field() {
		if ( ! function_exists( 'get_block_templates' ) ) {
			return;
		}

		$parts = get_block_templates( array(), 'wp_template_part' );
		if ( empty( $parts ) ) {
			?>
			<p class="description" role="status">
				<?php esc_html_e( 'This theme has no template parts yet.', 'wakalang' ); ?>
			</p>
			<?php
			return;
		}

		$detection   = $this->block_detector->detect();
		$assignments = $this->block_refs->get_part_assignments();
		$base_slugs  = $this->block_part_base_slugs( $detection, $assignments, $parts );

		$this->render_block_refs_disabled_notice();

		if ( empty( $base_slugs ) ) {
			?>
			<p class="description" role="status">
				<?php esc_html_e( 'No template references a template part block yet. Template parts used in headers or footers appear here to map per language.', 'wakalang' ); ?>
			</p>
			<?php
			return;
		}

		$labels = array();
		foreach ( $parts as $part ) {
			$slug = (string) $part->slug;
			if ( '' !== $slug ) {
				$title           = (string) $part->title;
				$labels[ $slug ] = '' !== $title ? $title : $slug;
			}
		}

		$languages = $this->non_default_languages();
		?>
		<table class="widefat striped">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Base template part', 'wakalang' ); ?></th>
					<?php foreach ( $languages as $language ) : ?>
						<th scope="col"><?php echo esc_html( $language->display_name() ); ?></th>
					<?php endforeach; ?>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $base_slugs as $slug ) : ?>
					<tr>
						<th scope="row">
							<?php
							echo esc_html( $labels[ $slug ] ?? $slug );
							echo ' ';
							esc_html_e( '(default)', 'wakalang' );
							?>
						</th>
						<?php foreach ( $languages as $language ) : ?>
							<?php
							$selected = isset( $assignments[ $slug ][ $language->code() ] )
								? (string) $assignments[ $slug ][ $language->code() ]
								: '';
							$this->render_template_part_matrix_cell( $slug, $language, $parts, $selected );
							?>
						<?php endforeach; ?>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<p class="description"><?php esc_html_e( 'Each row is a template part your theme references. Choose the part slug to render for each other language.', 'wakalang' ); ?></p>
		<?php
	}

	/**
	 * Warn when per-language assignment is disabled.
	 *
	 * @return void
	 */
	private function render_block_refs_disabled_notice() {
		$settings = $this->options->get_settings();
		if ( empty( $settings['menu_assignment_enabled'] ) ) {
			?>
			<div class="notice notice-warning inline">
				<p><?php esc_html_e( 'Per-language menu assignment is currently disabled above. Assignments below are saved but not applied until you enable it.', 'wakalang' ); ?></p>
			</div>
			<?php
		}
	}

	/**
	 * Enabled languages except the site default.
	 *
	 * @return array<int,\WakaLang\Language\Language>
	 */
	private function non_default_languages() {
		$languages = array();
		foreach ( $this->repository->enabled() as $language ) {
			if ( ! $language->is_default() ) {
				$languages[] = $language;
			}
		}

		return $languages;
	}

	/**
	 * Base pattern refs for matrix rows.
	 *
	 * @param array{pattern_refs:array<int,int>,template_part_slugs:array<int,string>} $detection   Detector result.
	 * @param array<int,array<string,int>>                                             $assignments Stored map.
	 * @return array<int,int>
	 */
	private function block_pattern_base_refs( array $detection, array $assignments ) {
		$refs = array();
		foreach ( array_merge( $detection['pattern_refs'], array_keys( $assignments ) ) as $ref ) {
			$ref = (int) $ref;
			if ( $ref > 0 ) {
				$refs[ $ref ] = $ref;
			}
		}

		return array_values( $refs );
	}

	/**
	 * Base template-part slugs for matrix rows.
	 *
	 * @param array{pattern_refs:array<int,int>,template_part_slugs:array<int,string>} $detection   Detector result.
	 * @param array<string,array<string,string>>                                       $assignments Stored map.
	 * @param array<int,object>                                                        $parts       Template parts.
	 * @return array<int,string>
	 */
	private function block_part_base_slugs( array $detection, array $assignments, array $parts ) {
		$known = array();
		foreach ( $parts as $part ) {
			if ( isset( $part->slug ) ) {
				$slug = sanitize_title( (string) $part->slug );
				if ( '' !== $slug ) {
					$known[ $slug ] = true;
				}
			}
		}

		$slugs = array();
		foreach ( array_merge( $detection['template_part_slugs'], array_keys( $assignments ) ) as $slug ) {
			$slug = sanitize_title( (string) $slug );
			if ( '' !== $slug && isset( $known[ $slug ] ) ) {
				$slugs[ $slug ] = $slug;
			}
		}

		return array_values( $slugs );
	}

	/**
	 * Render one synced-pattern matrix cell.
	 *
	 * @param int                         $base_ref Base pattern id.
	 * @param \WakaLang\Language\Language $language Language column.
	 * @param array<int,object>           $patterns Available patterns.
	 * @param int                         $selected Selected pattern id.
	 * @return void
	 */
	private function render_pattern_matrix_cell( $base_ref, $language, array $patterns, $selected ) {
		$name = BlockRefs::OPTION . '[patterns][' . (int) $base_ref . '][' . $language->code() . ']';
		?>
		<td>
			<select name="<?php echo esc_attr( $name ); ?>" aria-label="<?php echo esc_attr( $language->display_name() ); ?>">
				<option value="0" <?php selected( $selected, 0 ); ?>><?php esc_html_e( '— Same as default —', 'wakalang' ); ?></option>
				<?php foreach ( $patterns as $pattern ) : ?>
					<?php $id = isset( $pattern->ID ) ? (int) $pattern->ID : 0; ?>
					<?php
					if ( 0 === $id ) {
						continue;
					}
					?>
					<option value="<?php echo esc_attr( (string) $id ); ?>" <?php selected( $selected, $id ); ?>>
						<?php echo esc_html( $this->pattern_title( $pattern ) ); ?>
					</option>
				<?php endforeach; ?>
			</select>
		</td>
		<?php
	}

	/**
	 * Render one template-part matrix cell.
	 *
	 * @param string                      $base_slug Base template-part slug.
	 * @param \WakaLang\Language\Language $language  Language column.
	 * @param array<int,object>           $parts     Template parts.
	 * @param string                      $selected  Selected slug.
	 * @return void
	 */
	private function render_template_part_matrix_cell( $base_slug, $language, array $parts, $selected ) {
		$name = BlockRefs::OPTION . '[template_parts][' . sanitize_title( $base_slug ) . '][' . $language->code() . ']';
		?>
		<td>
			<select name="<?php echo esc_attr( $name ); ?>" aria-label="<?php echo esc_attr( $language->display_name() ); ?>">
				<option value="" <?php selected( $selected, '' ); ?>><?php esc_html_e( '— Same as default —', 'wakalang' ); ?></option>
				<?php foreach ( $parts as $part ) : ?>
					<?php
					if ( ! isset( $part->slug ) ) {
						continue;
					}
					$slug  = sanitize_title( (string) $part->slug );
					$label = isset( $part->title ) && '' !== $part->title ? (string) $part->title : $slug;
					?>
					<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $selected, $slug ); ?>>
						<?php echo esc_html( $label ); ?>
					</option>
				<?php endforeach; ?>
			</select>
		</td>
		<?php
	}

	/**
	 * Human label for a wp_block post.
	 *
	 * @param object $pattern wp_block post object.
	 * @return string
	 */
	private function pattern_title( $pattern ) {
		$title = isset( $pattern->post_title ) ? (string) $pattern->post_title : '';
		if ( '' !== $title ) {
			return $title;
		}

		return $this->pattern_name( isset( $pattern->ID ) ? (int) $pattern->ID : 0 );
	}

	/**
	 * Fallback label when a pattern has no title.
	 *
	 * @param int $id wp_block post id.
	 * @return string
	 */
	private function pattern_name( $id ) {
		/* translators: %d: wp_block post id. */
		return sprintf( __( 'Pattern #%d', 'wakalang' ), (int) $id );
	}
}
