<?php
/**
 * Shows classic widgets and navigation menus per language, as WPML did.
 *
 * @package WakaLang
 */

namespace WakaLang\Integrations;

use WakaLang\Language\LanguageContext;
use WakaLang\Translation\NavMenuTranslationResolver;
use WakaLang\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * WPML widget and navigation compatibility (W20), part of the WPML
 * compatibility layer ({@see WpmlCompatLayer}).
 *
 * While WPML runs it shows each widget only in its display language and
 * renders a navigation menu widget with the current language's translated
 * menu. A migrated site keeps both settings, but WakaLang swapped menus only
 * at theme locations, so every language showed the default-language menu and
 * every language-scoped widget. While the compatibility layer is on:
 *
 * - `widget_display_callback`: a widget whose instance `wpml_language` does
 *   not include the current language is not displayed (missing or `all`:
 *   shown), with the same rule as the block attribute
 *   ({@see WpmlLanguageVisibility});
 * - `widget_nav_menu_args`: the navigation menu widget renders the current
 *   language's translation of its menu, read from the `nav_menu` term's
 *   translation group like Menu sync does (W11). No translation: the widget's
 *   own menu. Item links are localized as usual by the menu link filter;
 * - `render_block_data`: a `core/navigation` block whose `ref` is a
 *   `wp_navigation` post with a translation in the current language renders
 *   that translation (nested blocks included). A ref the administrator mapped
 *   in Settings → Navigation menus is swapped first and wins.
 *
 * Front-end renders only: admin, AJAX, cron and REST requests are left alone.
 */
class WpmlWidgetCompat {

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
	 * Nav menu translation resolver.
	 *
	 * @var NavMenuTranslationResolver
	 */
	private $menus;

	/**
	 * Constructor.
	 *
	 * @param LanguageContext       $context      Current language context.
	 * @param TranslationRepository $translations Translation links.
	 */
	public function __construct( LanguageContext $context, TranslationRepository $translations ) {
		$this->context      = $context;
		$this->translations = $translations;
		$this->menus        = new NavMenuTranslationResolver( $translations );
	}

	/**
	 * Hook the widget and block filters.
	 *
	 * @return void
	 */
	public function register() {
		add_filter( 'widget_display_callback', array( $this, 'filter_widget_display' ), 10, 3 );
		add_filter( 'widget_nav_menu_args', array( $this, 'filter_nav_menu_args' ), 10, 4 );
		// After NavigationRefFilter (10): an explicit per-language mapping wins.
		add_filter( 'render_block_data', array( $this, 'filter_block_data' ), 20, 1 );
	}

	/**
	 * `widget_display_callback`: hide a widget scoped to other languages.
	 *
	 * @param mixed $instance Widget instance, or false.
	 * @param mixed $widget   The widget object.
	 * @param mixed $args     Sidebar arguments.
	 * @return mixed The instance, or false to skip the widget.
	 */
	public function filter_widget_display( $instance, $widget = null, $args = array() ) {
		unset( $widget, $args );

		if ( ! is_array( $instance ) || ! array_key_exists( 'wpml_language', $instance ) || ! self::is_front_render() ) {
			return $instance;
		}

		return WpmlLanguageVisibility::is_visible( $instance['wpml_language'], $this->current_language() ) ? $instance : false;
	}

	/**
	 * `widget_nav_menu_args`: render the current language's menu.
	 *
	 * @param mixed $nav_menu_args `wp_nav_menu()` arguments.
	 * @param mixed $nav_menu      The widget's menu term.
	 * @param mixed $args          Sidebar arguments.
	 * @param mixed $instance      Widget instance.
	 * @return mixed
	 */
	public function filter_nav_menu_args( $nav_menu_args, $nav_menu = null, $args = array(), $instance = array() ) {
		unset( $args, $instance );

		if ( ! is_array( $nav_menu_args ) || ! self::is_front_render() ) {
			return $nav_menu_args;
		}

		$menu_id = self::menu_id( isset( $nav_menu_args['menu'] ) ? $nav_menu_args['menu'] : $nav_menu );
		if ( $menu_id <= 0 ) {
			return $nav_menu_args;
		}

		$translated = $this->menus->translated_menu_id( $menu_id, $this->current_language() );
		if ( $translated > 0 ) {
			$menu = wp_get_nav_menu_object( $translated );
			if ( $menu ) {
				$nav_menu_args['menu'] = $menu;
			}
		}

		return $nav_menu_args;
	}

	/**
	 * `render_block_data`: render the current language's navigation post.
	 *
	 * @param mixed $parsed_block Parsed block.
	 * @return mixed
	 */
	public function filter_block_data( $parsed_block ) {
		if ( ! is_array( $parsed_block ) || ! self::is_front_render() ) {
			return $parsed_block;
		}

		return $this->swap_navigation_refs( $parsed_block, $this->current_language() );
	}

	/**
	 * Rewrite translated `core/navigation` refs in a parsed block subtree.
	 *
	 * @param array<string,mixed> $block Parsed block.
	 * @param string              $code  Current language.
	 * @return array<string,mixed>
	 */
	private function swap_navigation_refs( array $block, $code ) {
		$name = isset( $block['blockName'] ) ? $block['blockName'] : '';

		if ( 'core/navigation' === $name && isset( $block['attrs']['ref'] ) ) {
			$translated = $this->translated_navigation_id( (int) $block['attrs']['ref'], $code );
			if ( $translated > 0 ) {
				$block['attrs']['ref'] = $translated;
			}
		}

		if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
			foreach ( $block['innerBlocks'] as $index => $inner ) {
				if ( is_array( $inner ) ) {
					$block['innerBlocks'][ $index ] = $this->swap_navigation_refs( $inner, $code );
				}
			}
		}

		return $block;
	}

	/**
	 * The current language's translation of a `wp_navigation` post, or 0.
	 *
	 * @param int    $ref  Navigation post id.
	 * @param string $code Language code.
	 * @return int
	 */
	private function translated_navigation_id( $ref, $code ) {
		if ( $ref <= 0 || '' === $code ) {
			return 0;
		}

		$link = $this->translations->find_for_object( 'post', $ref );
		if ( null === $link || $link->language_code() === $code ) {
			return 0;
		}

		$member = $this->translations->find_in_group_by_language( $link->group_id(), 'post', $code );
		if ( null === $member ) {
			return 0;
		}

		$translated = (int) $member->object_id();
		if ( $translated <= 0 || $translated === $ref || 'wp_navigation' !== get_post_type( $translated ) ) {
			return 0;
		}

		return $translated;
	}

	/**
	 * The language being rendered.
	 *
	 * @return string
	 */
	private function current_language() {
		return (string) $this->context->get_current_language();
	}

	/**
	 * Term id of a menu given as a term, an id or a slug/name.
	 *
	 * @param mixed $menu Menu.
	 * @return int
	 */
	private static function menu_id( $menu ) {
		if ( is_object( $menu ) ) {
			return isset( $menu->term_id ) ? (int) $menu->term_id : 0;
		}

		if ( is_numeric( $menu ) ) {
			return (int) $menu;
		}

		if ( is_string( $menu ) && '' !== $menu ) {
			$term = wp_get_nav_menu_object( $menu );
			return $term ? (int) $term->term_id : 0;
		}

		return 0;
	}

	/**
	 * Whether this is a front-end render (not admin, AJAX, cron or REST).
	 *
	 * @return bool
	 */
	private static function is_front_render() {
		return ! is_admin() && ! wp_doing_ajax() && ! wp_doing_cron() && ! wp_is_json_request();
	}
}
