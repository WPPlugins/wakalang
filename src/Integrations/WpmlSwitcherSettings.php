<?php
/**
 * WPML's language switcher look, carried over to WakaLang (W22).
 *
 * @package WakaLang
 */

namespace WakaLang\Integrations;

defined( 'ABSPATH' ) || exit;

/**
 * Maps WPML's language switcher slot settings onto WakaLang switcher
 * arguments, and keeps a copy that outlives WPML's own options.
 *
 * WPML stores each switcher slot in the `wpml_language_switcher` option; the
 * slot behind `[wpml_language_selector_widget]` and the
 * `wpml_add_language_selector` action is `statics.shortcode_actions`:
 *
 * - `display_link_for_current_lang` = 0 → `hide_current`;
 * - `display_flags`, `display_names_in_native_lang`,
 *   `display_names_in_current_lang` → `flags` and `show`;
 * - `template` `wpml-legacy-horizontal-list` / `wpml-legacy-vertical-list` →
 *   `style=inline` (text links, no box), `wpml-legacy-dropdown(-click)` →
 *   `style=dropdown`. A custom template is left to the site setting.
 *
 * The WPML migration stores the mapped arguments in {@see OPTION}, so the
 * switcher looks the same once WPML's options are deleted, and writes the
 * flag choice to the setting `switcher_display_mode`, which stays editable. Until then (a site
 * migrated by an earlier version) the compatibility layer maps WPML's option
 * on the fly. Local only, no external communication.
 */
class WpmlSwitcherSettings {

	/**
	 * WakaLang's copy of the mapped arguments.
	 */
	const OPTION = 'wakalang_wpml_switcher';

	/**
	 * WPML's language switcher option.
	 */
	const WPML_OPTION = 'wpml_language_switcher';

	/**
	 * The WPML slot used by the shortcode and the selector actions.
	 */
	const SLOT = 'shortcode_actions';

	/**
	 * Map a `wpml_language_switcher` value onto switcher arguments.
	 *
	 * @param mixed $wpml WPML's option value.
	 * @return array<string,mixed>|null `flags`, `show`, `hide_current` and,
	 *                                  when the template maps, `style` and
	 *                                  `class`; null without the slot.
	 */
	public static function from_wpml( $wpml ) {
		if ( ! is_array( $wpml ) || ! isset( $wpml['statics'] ) || ! is_array( $wpml['statics'] ) || ! isset( $wpml['statics'][ self::SLOT ] ) ) {
			return null;
		}

		$slot = self::slot_values( $wpml['statics'][ self::SLOT ] );
		if ( null === $slot ) {
			return null;
		}

		$flag    = ! empty( $slot['display_flags'] );
		$native  = ! empty( $slot['display_names_in_native_lang'] );
		$current = ! empty( $slot['display_names_in_current_lang'] );

		if ( $flag ) {
			$flags = ( $native || $current ) ? 'flag_and_name' : 'flag';
		} else {
			$flags = 'name';
		}

		$args = array(
			'flags'        => $flags,
			// WakaLang has no "name in the current language"; the English name
			// is the closest when WPML showed only that.
			'show'         => ( $current && ! $native ) ? 'name' : 'native',
			'hide_current' => isset( $slot['display_link_for_current_lang'] ) && empty( $slot['display_link_for_current_lang'] ),
		);

		$template = isset( $slot['template'] ) ? (string) $slot['template'] : '';
		if ( 'wpml-legacy-horizontal-list' === $template ) {
			$args['style'] = 'inline';
		} elseif ( 'wpml-legacy-vertical-list' === $template ) {
			$args['style'] = 'inline';
			$args['class'] = 'wakalang-switcher--vertical';
		} elseif ( 'wpml-legacy-dropdown' === $template || 'wpml-legacy-dropdown-click' === $template ) {
			$args['style'] = 'dropdown';
		}

		return $args;
	}

	/**
	 * The settings of one WPML switcher slot as an array (W23).
	 *
	 * WPML stores each slot as an object, not an array:
	 *
	 * - while WPML is active, a `WPML_LS_Slot` subclass such as
	 *   `WPML_LS_Shortcode_Actions_Slot`, whose `get_model()` returns the
	 *   settings;
	 * - once WPML is inactive, WordPress unserializes it as
	 *   `__PHP_Incomplete_Class`, and the settings sit in its non-public
	 *   `properties` member (`"\0*\0properties"` when cast to an array).
	 *
	 * An array (older data, tests) is used as is. No method is called on any
	 * object other than a `WPML_LS_Slot`, and nothing is unserialized here:
	 * the value is what `get_option()` already returned.
	 *
	 * @param mixed $slot The `statics.shortcode_actions` value.
	 * @return array<string,mixed>|null Null when no settings can be read (an
	 *                                  object with empty settings included).
	 */
	public static function slot_values( $slot ) {
		if ( is_array( $slot ) ) {
			return $slot;
		}

		if ( ! is_object( $slot ) ) {
			return null;
		}

		$get_model = array( $slot, 'get_model' );
		if ( is_a( $slot, 'WPML_LS_Slot' ) && is_callable( $get_model ) ) {
			$model = call_user_func( $get_model );
			if ( is_array( $model ) && array() !== $model ) {
				return $model;
			}
		}

		foreach ( (array) $slot as $key => $value ) {
			$key = (string) $key;
			if ( ( 'properties' === $key || "\0properties" === substr( $key, -11 ) ) && is_array( $value ) && array() !== $value ) {
				return $value;
			}
		}

		return null;
	}

	/**
	 * Sanitize stored or mapped arguments.
	 *
	 * @param mixed $args Raw arguments.
	 * @return array<string,mixed>|null
	 */
	public static function sanitize( $args ) {
		if ( ! is_array( $args ) ) {
			return null;
		}

		$clean = array(
			'flags'        => isset( $args['flags'] ) && in_array( $args['flags'], array( 'name', 'flag', 'flag_and_name' ), true ) ? $args['flags'] : 'name',
			'show'         => isset( $args['show'] ) && in_array( $args['show'], array( 'native', 'name', 'code' ), true ) ? $args['show'] : 'native',
			'hide_current' => ! empty( $args['hide_current'] ),
		);

		if ( isset( $args['style'] ) && in_array( $args['style'], array( 'list', 'inline', 'dropdown' ), true ) ) {
			$clean['style'] = $args['style'];
		}

		if ( isset( $args['class'] ) && 'wakalang-switcher--vertical' === $args['class'] ) {
			$clean['class'] = $args['class'];
		}

		return $clean;
	}

	/**
	 * The stored copy, or null.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function stored() {
		return self::sanitize( get_option( self::OPTION, null ) );
	}

	/**
	 * Store mapped arguments.
	 *
	 * @param array<string,mixed> $args Mapped arguments.
	 * @return void
	 */
	public static function save( array $args ) {
		$clean = self::sanitize( $args );
		if ( null !== $clean ) {
			update_option( self::OPTION, $clean, false );
		}
	}

	/**
	 * The arguments the compatibility layer renders with: the stored copy,
	 * else WPML's option mapped on the fly, else none.
	 *
	 * `flags` is left out: whether flags show is the WakaLang setting
	 * "Display mode" (`switcher_display_mode`), which the WPML migration sets
	 * from WPML's slot and the administrator can change afterwards.
	 *
	 * @return array<string,mixed>
	 */
	public static function resolve() {
		$args = self::stored();
		if ( null === $args ) {
			$mapped = self::from_wpml( get_option( self::WPML_OPTION, null ) );
			$args   = null === $mapped ? array() : (array) self::sanitize( $mapped );
		}

		unset( $args['flags'] );

		return $args;
	}

	/**
	 * Shortcode attribute form of the arguments.
	 *
	 * @param array<string,mixed> $args Arguments.
	 * @return array<string,string>
	 */
	public static function to_atts( array $args ) {
		$atts = array();
		foreach ( $args as $key => $value ) {
			$atts[ $key ] = is_bool( $value ) ? ( $value ? '1' : '0' ) : (string) $value;
		}

		return $atts;
	}

	/**
	 * A short `key=value` summary, for migration reports.
	 *
	 * @param array<string,mixed> $args Arguments.
	 * @return string
	 */
	public static function describe( array $args ) {
		$parts = array();
		foreach ( self::to_atts( $args ) as $key => $value ) {
			$parts[] = $key . '=' . $value;
		}

		return implode( ' ', $parts );
	}
}
