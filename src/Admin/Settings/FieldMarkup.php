<?php
/**
 * Reusable, single-purpose settings field markup for the Settings screen.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin\Settings;

use WakaLang\Infrastructure\Options;
use WakaLang\Infrastructure\TranslatablePostTypes;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the individual `<select>` / checkbox / text field bodies shared
 * across the Settings screen's sidebar sections (PRODUCT_SPEC §9.5). Split out
 * of {@see \WakaLang\Admin\SettingsPage}: none of these fields need any
 * section-specific state beyond the current settings, so one class renders
 * them all rather than duplicating `render_select_field()` per section.
 * {@see \WakaLang\Admin\SettingsPage}'s own methods of the same name stay as
 * thin facades over this class so existing external callers and tests keep
 * working unchanged.
 */
class FieldMarkup {

	/**
	 * Options gateway.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Translatable post-type selector and resolver.
	 *
	 * @var TranslatablePostTypes
	 */
	private $translatable_post_types;

	/**
	 * Constructor.
	 *
	 * @param Options               $options                 Options gateway.
	 * @param TranslatablePostTypes $translatable_post_types Translatable post-type resolver.
	 */
	public function __construct( Options $options, TranslatablePostTypes $translatable_post_types ) {
		$this->options                 = $options;
		$this->translatable_post_types = $translatable_post_types;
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
	public function render_select_field( $key, array $choices, $default_value, $description = '' ) {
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
	 * Render the fallback-mode select.
	 *
	 * @return void
	 */
	public function render_missing_translation_mode_field() {
		$this->render_select_field(
			'missing_translation_mode',
			array(
				'not_found'       => __( 'Keep the existing 404 behavior', 'wakalang' ),
				'show_source'     => __( 'Show the public source with a translation notice (noindex)', 'wakalang' ),
				'redirect_source' => __( 'Redirect permanently (301) to the same default-language page', 'wakalang' ),
			),
			'not_found'
		);
		echo '<p class="description">' . esc_html__( 'Only exact source paths under another language prefix qualify. Link fallback settings are separate. Purge page caches after changing this setting or publishing a translation.', 'wakalang' ) . '</p>';
		echo '<p class="description">' . esc_html__( 'Browsers and CDNs may keep a 301 for a long time, so visitors can still be sent to the default language after you publish a translation. Prefer the source display for pages you plan to translate.', 'wakalang' ) . '</p>';
	}

	/**
	 * Render the WPML compatibility layer select (W16).
	 *
	 * @return void
	 */
	public function render_wpml_compat_field() {
		$this->render_select_field(
			'wpml_compat',
			array(
				'auto' => __( 'Automatic (on for sites migrated from WPML)', 'wakalang' ),
				'on'   => __( 'On', 'wakalang' ),
				'off'  => __( 'Off', 'wakalang' ),
			),
			'auto',
			__( 'While WPML is inactive, answer the WPML API calls that site code (Code Snippets, theme functions) still makes: the wpml_current_language, wpml_default_language, wpml_object_id and wpml_element_language_code filters, icl_object_id(), ICL_LANGUAGE_CODE and [wpml_language_selector_widget], show blocks and widgets WPML limited to one language only in that language, and show translated menus in navigation menu widgets. Turn it off if another plugin mistakes these for an active WPML. Tools → Doctor lists the calls found.', 'wakalang' )
		);
	}

	/**
	 * Render the translation-alias redirect status select (Issue W17).
	 *
	 * @return void
	 */
	public function render_translation_alias_redirect_field() {
		$this->render_select_field(
			'translation_alias_redirect',
			array(
				'temporary' => __( 'Temporary redirect (302)', 'wakalang' ),
				'permanent' => __( 'Permanent redirect (301)', 'wakalang' ),
			),
			'temporary',
			__( 'Used when a default-language path under another language prefix has a published translation with a different slug. Choose 301 when those paths are old URLs, for example after migrating from WPML, so search engines move their ranking to the translation. Keep 302 if you may unpublish the translation again: browsers and CDNs can keep a 301 for a long time.', 'wakalang' )
		);
	}

	/**
	 * Render the link fallback select.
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
			__( 'Choose a placement, save changes, then check the public pages below.', 'wakalang' )
		);
		( new SwitcherPlacementGuide( $this->options ) )->render();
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
			__( 'Choose whether the switcher shows language names, flags, or both. This also applies to the [wpml_language_selector_widget] shortcode kept from WPML. Shortcode, block, and template arguments can still override this per instance.', 'wakalang' )
		);
	}

	/**
	 * Render the language-switcher flag style select.
	 *
	 * @return void
	 */
	public function render_switcher_flag_style_field() {
		$this->render_select_field(
			'switcher_flag_style',
			array(
				'emoji' => __( 'Emoji', 'wakalang' ),
				'image' => __( 'Images (bundled SVG)', 'wakalang' ),
			),
			'emoji',
			__( 'How flags are drawn when the switcher shows flags. Emoji depend on the visitor\'s system: Windows shows two letters (such as "JP") instead of a flag. Images look the same everywhere and are served from this plugin, with no external request. A flag without an image keeps the emoji.', 'wakalang' )
		);
	}

	/**
	 * Render the English flag select.
	 *
	 * @return void
	 */
	public function render_switcher_flag_english_field() {
		$this->render_select_field(
			'switcher_flag_english',
			array(
				'locale' => __( 'From the locale (en_US: United States)', 'wakalang' ),
				'us'     => __( 'United States', 'wakalang' ),
				'gb'     => __( 'United Kingdom', 'wakalang' ),
			),
			'locale',
			__( 'The flag shown for the language with the code "en". Languages with a regional code, such as en-gb, keep their own flag.', 'wakalang' )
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
				'inline'   => __( 'Text links', 'wakalang' ),
				'dropdown' => __( 'Dropdown', 'wakalang' ),
			),
			'list',
			__( 'Choose whether the switcher renders as a list of buttons, plain text links without a box, or a native details dropdown. Shortcode, block, and template arguments can still override this per instance.', 'wakalang' )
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
}
