<?php
/**
 * Answers the WPML API calls a site's own code makes once WPML is gone.
 *
 * @package WakaLang
 */

namespace WakaLang\Integrations;

use WakaLang\Frontend\LanguageSwitcher;
use WakaLang\Infrastructure\Options;
use WakaLang\Language\LanguageContext;
use WakaLang\Language\LanguageRepository;
use WakaLang\Migration\MigrationPrepMode;
use WakaLang\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * WPML API compatibility layer (W16).
 *
 * Site code written for WPML (Code Snippets, theme functions) keeps calling
 * WPML's API after a migration: `[wpml_language_selector_widget]` then prints
 * as text and `apply_filters( 'wpml_current_language', null )` returns null, so
 * every language looks like the default. While WPML is inactive this layer
 * answers the most used calls from WakaLang's own state:
 *
 * - filters `wpml_current_language`, `wpml_default_language`,
 *   `wpml_object_id`, `wpml_element_language_code`;
 * - function `icl_object_id()`;
 * - constant `ICL_LANGUAGE_CODE` (from the URL prefix, the source of truth);
 * - shortcode `[wpml_language_selector_widget]` and action
 *   `wpml_add_language_selector` (render the WakaLang switcher with WPML's
 *   switcher look, W22, {@see WpmlSwitcherSettings});
 * - the per-block display language `wpml_language` (W19,
 *   {@see WpmlBlockLanguageFilter}).
 * - the per-widget display language and translated navigation menus in the
 *   navigation menu widget and `core/navigation` blocks (W20,
 *   {@see WpmlWidgetCompat}).
 *
 * The setting `wpml_compat` is `auto` (default: on when WPML's settings are
 * still in the database, i.e. on a site migrated from WPML), `on` or `off`. The
 * layer never runs while WPML is active (it owns these APIs, and WakaLang is in
 * migration preparation mode, W7) nor next to Polylang, which ships its own
 * WPML compatibility. A function or constant that something else already
 * defined is left alone. The list of supported symbols is
 * {@see \WakaLang\Migration\WpmlApiCatalog::COMPAT_SYMBOLS}.
 */
class WpmlCompatLayer {

	/**
	 * WPML's settings option, left behind after WPML is deactivated.
	 */
	const WPML_SETTINGS_OPTION = 'icl_sitepress_settings';

	/**
	 * Autoloaded cache of {@see has_wpml_footprint()} for the boot path.
	 *
	 * Both options that footprint reads are stored without autoload, so a
	 * lookup costs a database query on every request, also on a site that
	 * never ran WPML (a missing option is queried too). The cached answer
	 * ('yes' or 'no') comes from the autoloaded options instead (Issue #1083).
	 */
	const FOOTPRINT_CACHE_OPTION = 'wakalang_wpml_footprint';

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $languages;

	/**
	 * Current language context.
	 *
	 * @var LanguageContext
	 */
	private $context;

	/**
	 * Translation links.
	 *
	 * @var TranslationRepository
	 */
	private $translations;

	/**
	 * Language switcher, or a callable that builds it on first use.
	 *
	 * @var LanguageSwitcher|callable
	 */
	private $switcher;

	/**
	 * The instance whose `icl_object_id()` answers, set by register().
	 *
	 * @var WpmlCompatLayer|null
	 */
	private static $active;

	/**
	 * Constructor.
	 *
	 * @param LanguageRepository        $languages    Language registry.
	 * @param LanguageContext           $context      Current language context.
	 * @param TranslationRepository     $translations Translation links.
	 * @param LanguageSwitcher|callable $switcher     Language switcher, or a callable returning it (built lazily).
	 */
	public function __construct( LanguageRepository $languages, LanguageContext $context, TranslationRepository $translations, $switcher ) {
		$this->languages    = $languages;
		$this->context      = $context;
		$this->translations = $translations;
		$this->switcher     = $switcher;
	}

	/**
	 * Whether the setting turns the layer on (WPML's own state aside).
	 *
	 * Used by the cutover preview and the doctor too: they ask whether usages
	 * will keep working once WPML is deactivated, while WPML may still be on.
	 *
	 * @param Options $options      Settings.
	 * @param bool    $cached_probe Answer `auto` from the autoloaded cache
	 *                              ({@see has_cached_wpml_footprint()}) rather
	 *                              than WPML's options. Only the boot path
	 *                              sets it; the preview and the doctor read
	 *                              the options themselves.
	 * @return bool
	 */
	public static function is_enabled_by_setting( Options $options, $cached_probe = false ) {
		$mode = $options->wpml_compat_mode();

		if ( 'on' === $mode ) {
			return true;
		}

		if ( 'off' === $mode ) {
			return false;
		}

		return $cached_probe ? self::has_cached_wpml_footprint() : self::has_wpml_footprint();
	}

	/**
	 * Whether WPML's settings are still stored (a site that ran WPML).
	 *
	 * @return bool
	 */
	public static function has_wpml_footprint() {
		$settings = get_option( self::WPML_SETTINGS_OPTION, false );
		if ( false !== $settings && '' !== $settings ) {
			return true;
		}

		// A WPML migration keeps WPML's switcher look (W22): the site is still
		// one migrated from WPML once WPML's own options are deleted.
		return null !== WpmlSwitcherSettings::stored();
	}

	/**
	 * {@see has_wpml_footprint()}, answered from an autoloaded cache.
	 *
	 * The first call stores the answer; {@see register_footprint_cache()}
	 * drops it whenever either source option is added, changed or deleted,
	 * and activation drops it too (the options may change while WakaLang is
	 * inactive).
	 *
	 * @return bool
	 */
	public static function has_cached_wpml_footprint() {
		$cached = get_option( self::FOOTPRINT_CACHE_OPTION, '' );
		if ( 'yes' === $cached || 'no' === $cached ) {
			return 'yes' === $cached;
		}

		$present = self::has_wpml_footprint();
		update_option( self::FOOTPRINT_CACHE_OPTION, $present ? 'yes' : 'no', true );

		return $present;
	}

	/**
	 * Drop the cached footprint when a source option changes.
	 *
	 * @return void
	 */
	public static function register_footprint_cache() {
		foreach ( array( self::WPML_SETTINGS_OPTION, WpmlSwitcherSettings::OPTION ) as $name ) {
			foreach ( array( 'add_option_', 'update_option_', 'delete_option_' ) as $hook ) {
				add_action( $hook . $name, array( __CLASS__, 'forget_footprint' ), 10, 0 );
			}
		}
	}

	/**
	 * Delete the cached footprint, so the next boot reads the options again.
	 *
	 * @return void
	 */
	public static function forget_footprint() {
		delete_option( self::FOOTPRINT_CACHE_OPTION );
	}

	/**
	 * Whether the layer should answer on this request.
	 *
	 * Runs on every request, so `auto` reads the cached footprint
	 * ({@see has_cached_wpml_footprint()}) and adds no database query.
	 *
	 * @param Options $options Settings.
	 * @return bool
	 */
	public static function should_run( Options $options ) {
		if ( MigrationPrepMode::is_wpml_active() || defined( 'POLYLANG_VERSION' ) ) {
			return false;
		}

		return self::is_enabled_by_setting( $options, true );
	}

	/**
	 * Hook the WPML API.
	 *
	 * Called while the plugin boots (before `plugins_loaded`), so code that
	 * runs early, such as Code Snippets, already sees the function and the
	 * constant.
	 *
	 * @return void
	 */
	public function register() {
		self::$active = $this;

		add_filter( 'wpml_current_language', array( $this, 'current_language' ), 10, 0 );
		add_filter( 'wpml_default_language', array( $this, 'default_language' ), 10, 0 );
		add_filter( 'wpml_object_id', array( $this, 'object_id' ), 10, 4 );
		add_filter( 'wpml_element_language_code', array( $this, 'element_language_code' ), 10, 2 );
		add_action( 'init', array( $this, 'register_shortcode' ) );
		add_action( 'wpml_add_language_selector', array( $this, 'print_language_selector' ), 10, 0 );
		( new WpmlBlockLanguageFilter( $this->context ) )->register();
		( new WpmlWidgetCompat( $this->context, $this->translations ) )->register();

		if ( ! function_exists( 'icl_object_id' ) ) {
			require_once __DIR__ . '/wpml-compat-functions.php';
		}

		if ( ! defined( 'ICL_LANGUAGE_CODE' ) ) {
			define( 'ICL_LANGUAGE_CODE', $this->current_language() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WPML's public constant, provided on purpose for migrated site code (W16).
		}
	}

	/**
	 * The instance `icl_object_id()` delegates to.
	 *
	 * @return WpmlCompatLayer|null
	 */
	public static function active() {
		return self::$active;
	}

	/**
	 * Register `[wpml_language_selector_widget]`, unless something owns it.
	 *
	 * @return void
	 */
	public function register_shortcode() {
		if ( ! shortcode_exists( 'wpml_language_selector_widget' ) ) {
			add_shortcode( 'wpml_language_selector_widget', array( $this, 'language_selector' ) );
		}
	}

	/**
	 * `wpml_current_language`: the URL's language.
	 *
	 * @return string
	 */
	public function current_language() {
		return (string) $this->context->get_current_language();
	}

	/**
	 * `wpml_default_language`: the default language.
	 *
	 * @return string
	 */
	public function default_language() {
		return (string) $this->languages->default_code();
	}

	/**
	 * `wpml_object_id` / `icl_object_id()`: the translation of an element.
	 *
	 * @param mixed       $element_id                 Post or term id.
	 * @param string      $element_type               Post type or taxonomy ('post', 'page', 'category', …).
	 * @param bool        $return_original_if_missing Return $element_id when there is no translation.
	 * @param string|null $language_code              Target language (null: the current one).
	 * @return int|null|mixed
	 */
	public function object_id( $element_id, $element_type = 'post', $return_original_if_missing = false, $language_code = null ) {
		if ( ! is_numeric( $element_id ) || (int) $element_id <= 0 ) {
			return $element_id;
		}

		$language = ( null === $language_code || '' === $language_code ) ? $this->current_language() : (string) $language_code;
		$type     = self::object_type( (string) $element_type );
		$id       = (int) $element_id;

		$link = $this->translations->find_for_object( $type, $id );
		if ( null !== $link ) {
			$target = $link->language_code() === $language ? $link : $this->translations->find_in_group_by_language( $link->group_id(), $type, $language );
			if ( null !== $target ) {
				return (int) $target->object_id();
			}
		}

		return $return_original_if_missing ? $id : null;
	}

	/**
	 * `wpml_element_language_code`: the language of an element.
	 *
	 * @param mixed               $language_code Default value (null).
	 * @param array<string,mixed> $args          `element_id` and `element_type`.
	 * @return string|null|mixed
	 */
	public function element_language_code( $language_code, $args = array() ) {
		$args = (array) $args;
		$id   = isset( $args['element_id'] ) ? (int) $args['element_id'] : 0;
		if ( $id <= 0 ) {
			return $language_code;
		}

		$element_type = isset( $args['element_type'] ) ? (string) $args['element_type'] : 'post';
		// WPML also accepts its internal form: post_{post_type} / tax_{taxonomy}.
		if ( 0 === strpos( $element_type, 'post_' ) && ! taxonomy_exists( $element_type ) ) {
			$element_type = substr( $element_type, 5 );
		} elseif ( 0 === strpos( $element_type, 'tax_' ) ) {
			$element_type = substr( $element_type, 4 );
		}

		$type = self::object_type( $element_type );
		$link = $this->find_link( $type, $id );

		if ( null === $link && 'term' === $type ) {
			// WPML identifies terms by term_taxonomy_id here.
			$term = get_term_by( 'term_taxonomy_id', $id );
			if ( $term ) {
				$link = $this->find_link( 'term', (int) $term->term_id );
			}
		}

		return null === $link ? $language_code : $link;
	}

	/**
	 * `[wpml_language_selector_widget]`: the WakaLang switcher, with WPML's
	 * switcher look (W22).
	 *
	 * The look is the one the WPML migration stored, else WPML's own option
	 * while it remains, else WakaLang's switcher settings. WakaLang switcher
	 * attributes given to the shortcode (`flags`, `show`, `hide_current`,
	 * `style`, `class`) win over the carried-over look.
	 *
	 * @param array<string,string>|string $atts Shortcode attributes.
	 * @return string
	 */
	public function language_selector( $atts = array() ) {
		if ( ! $this->switcher instanceof LanguageSwitcher ) {
			$this->switcher = call_user_func( $this->switcher );
		}

		if ( ! $this->switcher instanceof LanguageSwitcher ) {
			return '';
		}

		$given = array_intersect_key( is_array( $atts ) ? $atts : array(), array_flip( array( 'flags', 'show', 'hide_current', 'style', 'class' ) ) );

		return $this->switcher->shortcode( array_merge( WpmlSwitcherSettings::to_atts( WpmlSwitcherSettings::resolve() ), $given ) );
	}

	/**
	 * `do_action( 'wpml_add_language_selector' )`: print the switcher (W22).
	 *
	 * @return void
	 */
	public function print_language_selector() {
		echo wp_kses( $this->language_selector(), LanguageSwitcher::allowed_html() );
	}

	/**
	 * The language code of a linked object, or null.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object id.
	 * @return string|null
	 */
	private function find_link( $type, $id ) {
		$link = $this->translations->find_for_object( $type, $id );

		return null === $link ? null : (string) $link->language_code();
	}

	/**
	 * WakaLang object type for a WPML element type.
	 *
	 * @param string $element_type Post type or taxonomy.
	 * @return string 'term' or 'post'.
	 */
	private static function object_type( $element_type ) {
		return ( '' !== $element_type && taxonomy_exists( $element_type ) ) ? 'term' : 'post';
	}
}
