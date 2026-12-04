<?php
/**
 * Local site identity bindings and editor previews.
 *
 * @package WakaLang
 */

namespace WakaLang\Blocks;

use WakaLang\Frontend\StringTranslationFilter;
use WakaLang\Language\LanguageRepository;

defined( 'ABSPATH' ) || exit;

/** Shares site identity resolution between public blocks and editor previews. */
class SiteStringBinding {
	const SOURCE     = 'wakalang/site-string';
	const HANDLE     = 'wakalang-site-string';
	const ATTRIBUTES = array(
		'core/heading'   => 'content',
		'core/paragraph' => 'content',
		'core/button'    => 'text',
	);
	/**
	 * Text attributes core added later, each enabled only where core supports it.
	 */
	const VERSIONED_ATTRIBUTES = array(
		'core/list-item' => 'content',
	);
	const FIELDS               = array( 'blogname', 'blogdescription', 'date_format', 'time_format', 'start_of_week' );

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $languages;
	/**
	 * Shared site identity resolver.
	 *
	 * @var StringTranslationFilter
	 */
	private $strings;

	/**
	 * Constructor.
	 *
	 * @param LanguageRepository      $languages Language registry.
	 * @param StringTranslationFilter $strings Existing site identity resolver.
	 */
	public function __construct( LanguageRepository $languages, StringTranslationFilter $strings ) {
		$this->languages = $languages;
		$this->strings   = $strings;
	}

	/**
	 * Register only where the server API exists.
	 *
	 * @return void
	 */
	public function register() {
		if ( ! function_exists( 'register_block_bindings_source' ) ) {
			return;
		}
		add_action( 'init', array( $this, 'register_source' ) );
		add_action( 'rest_api_init', array( $this, 'register_rest_data' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue' ) );
	}

	/**
	 * Register the server source.
	 *
	 * @return void
	 */
	public function register_source() {
		register_block_bindings_source(
			self::SOURCE,
			array(
				'label'              => __( 'Site string', 'wakalang' ),
				'get_value_callback' => array( $this, 'get_value' ),
			)
		);
	}

	/**
	 * Text attribute per block that the site-string and language sources fill.
	 *
	 * @return array<string,string>
	 */
	public static function attributes() {
		$attributes = self::ATTRIBUTES;
		foreach ( self::VERSIONED_ATTRIBUTES as $block_name => $attribute ) {
			if ( BindingSupport::core_supports( $block_name, $attribute ) ) {
				$attributes[ $block_name ] = $attribute;
			}
		}

		return $attributes;
	}

	/**
	 * Read the existing URL-driven option filters. Never interpret HTML as markup.
	 *
	 * @param array<string,mixed> $args Binding arguments.
	 * @param \WP_Block           $block Block instance.
	 * @param string              $attribute Target attribute.
	 * @return string|null
	 */
	public function get_value( $args, $block, $attribute ) {
		if ( ( self::attributes()[ $block->name ] ?? null ) !== $attribute ) {
			return null;
		}
		$field = $args['field'] ?? null;
		return in_array( $field, self::FIELDS, true ) ? esc_html( (string) get_option( $field, '' ) ) : '';
	}

	/**
	 * Read-only local preview endpoint, independent of post context.
	 *
	 * @return void
	 */
	public function register_rest_data() {
		register_rest_route(
			'wakalang/v1',
			'/site-strings',
			array(
				'methods'             => 'GET',
				'permission_callback' => array( $this, 'can_preview' ),
				'callback'            => array( $this, 'rest_strings' ),
			)
		);
	}

	/**
	 * Content editors and template editors can preview public identity strings.
	 *
	 * @return bool
	 */
	public function can_preview() {
		return current_user_can( 'edit_posts' ) || current_user_can( 'edit_theme_options' );
	}

	/**
	 * Escaped HTML strings, matching the public callback's rich-text values.
	 *
	 * @return array<string,array<string,string>>
	 */
	public function rest_strings() {
		$result = array();
		foreach ( $this->languages->enabled() as $language ) {
			$code = $language->code();
			foreach ( self::FIELDS as $field ) {
				$result[ $code ][ $field ] = esc_html( (string) $this->strings->resolve_for_language( $field, get_option( $field, '' ), $code ) );
			}
		}
		return $result;
	}

	/**
	 * Progressive editor UI on WordPress 6.7+.
	 *
	 * @return void
	 */
	public function enqueue() {
		global $wp_version;
		if ( version_compare( $wp_version, '6.7', '<' ) ) {
			return;
		}
		$asset_file = dirname( __DIR__, 2 ) . '/assets/editor/site-string/build/index.asset.php';
		if ( ! is_readable( $asset_file ) ) {
			return;
		}
		$asset = include $asset_file;
		wp_enqueue_script( self::HANDLE, plugins_url( 'assets/editor/site-string/build/index.js', WAKALANG_PLUGIN_FILE ), $asset['dependencies'], $asset['version'], true );
		$choices = array();
		foreach ( $this->languages->enabled() as $language ) {
			$choices[] = array(
				'value' => $language->code(),
				'label' => $language->display_name() . ' (' . $language->code() . ')',
			);
		}
		wp_localize_script(
			self::HANDLE,
			'wakalangSiteString',
			array(
				'languages'       => $choices,
				'defaultLanguage' => $this->languages->default_code(),
				'targets'         => self::attributes(),
			)
		);
		wp_set_script_translations( self::HANDLE, 'wakalang', dirname( __DIR__, 2 ) . '/languages' );
	}
}
