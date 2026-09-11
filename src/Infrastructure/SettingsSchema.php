<?php
/**
 * Single source of truth for the WakaLang settings shape.
 *
 * @package WakaLang
 */

namespace WakaLang\Infrastructure;

defined( 'ABSPATH' ) || exit;

/**
 * Declares every setting once (type, choices, default) and derives the three
 * representations that previously duplicated it: the defaults, the sanitiser, and
 * the Abilities JSON Schema. Adding/changing a setting is now a one-line edit here.
 */
class SettingsSchema {

	const TYPE_BOOL   = 'boolean';
	const TYPE_STRING = 'string';
	const TYPE_ENUM   = 'enum';
	const TYPE_LIST   = 'list';
	const TYPE_URL    = 'url';

	/**
	 * Memoised descriptor map (Issue #432).
	 *
	 * The schema is a compile-time constant — a literal with no input, no filter
	 * and no stored state — so building it once per request is sound. It matters
	 * because {@see Options::get_settings()} reaches it on every settings read,
	 * which the link filters perform once per rendered URL.
	 *
	 * That soundness is exactly what memoising assumes: if the descriptor map ever
	 * gains an extension point (an `apply_filters()` on the schema, or a lookup of
	 * registered post types), this memo has to go with it — a filter added below
	 * would otherwise be evaluated once and frozen for the rest of the request.
	 *
	 * @var array<string,array<string,mixed>>|null
	 */
	private static $definitions = null;

	/**
	 * Memoised defaults derived from {@see definitions()}.
	 *
	 * @var array<string,mixed>|null
	 */
	private static $defaults = null;

	/**
	 * The setting descriptors, in canonical order.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function definitions() {
		if ( null === self::$definitions ) {
			self::$definitions = self::build_definitions();
		}

		return self::$definitions;
	}

	/**
	 * Build the descriptor map. The single home of the literal schema.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function build_definitions() {
		return array(
			'default_language'                    => array(
				'type'    => self::TYPE_STRING,
				'default' => 'ja',
			),
			'url_mode'                            => array(
				'type'    => self::TYPE_ENUM,
				'choices' => array( 'prefix_all', 'hide_default_prefix' ),
				'default' => 'prefix_all',
			),
			'fallback_mode'                       => array(
				'type'    => self::TYPE_ENUM,
				'choices' => array( 'hide', 'default_language', 'language_home' ),
				'default' => 'hide',
			),
			'enable_x_default'                    => array(
				'type'    => self::TYPE_BOOL,
				'default' => true,
			),
			'x_default_url'                       => array(
				'type'    => self::TYPE_URL,
				'default' => '',
			),
			'detect_browser_language_on_root'     => array(
				'type'    => self::TYPE_BOOL,
				'default' => true,
			),
			'enable_locale_switch'                => array(
				'type'    => self::TYPE_BOOL,
				'default' => true,
			),
			'store_preferred_language_cookie'     => array(
				'type'    => self::TYPE_BOOL,
				'default' => true,
			),
			'language_suggestion_banner_enabled'  => array(
				'type'    => self::TYPE_BOOL,
				'default' => false,
			),
			'delete_data_on_uninstall'            => array(
				'type'    => self::TYPE_BOOL,
				'default' => false,
			),
			'show_switcher'                       => array(
				'type'    => self::TYPE_BOOL,
				'default' => true,
			),
			'translatable_post_types'             => array(
				'type'    => self::TYPE_LIST,
				'default' => array(),
			),
			'switcher_location'                   => array(
				'type'    => self::TYPE_ENUM,
				'choices' => array( 'manual', 'header', 'footer', 'post_start', 'post_end' ),
				'default' => 'manual',
			),
			'switcher_display_mode'               => array(
				'type'    => self::TYPE_ENUM,
				'choices' => array( 'name', 'flag', 'flag_and_name' ),
				'default' => 'name',
			),
			'switcher_style'                      => array(
				'type'    => self::TYPE_ENUM,
				'choices' => array( 'list', 'dropdown' ),
				'default' => 'list',
			),
			'admin_bar_language_menu_enabled'     => array(
				'type'    => self::TYPE_BOOL,
				'default' => true,
			),
			'query_filter_enabled'                => array(
				'type'    => self::TYPE_BOOL,
				'default' => true,
			),
			'query_filter_untagged'               => array(
				'type'    => self::TYPE_ENUM,
				'choices' => array( 'show_in_default', 'show_everywhere', 'hide' ),
				'default' => 'show_in_default',
			),
			'secondary_query_filter_enabled'      => array(
				'type'    => self::TYPE_BOOL,
				'default' => false,
			),
			'menu_assignment_enabled'             => array(
				'type'    => self::TYPE_BOOL,
				'default' => true,
			),
			'not_found_language_fallback_enabled' => array(
				'type'    => self::TYPE_BOOL,
				'default' => false,
			),
			'sitemap_force_core_with_seo_plugin'  => array(
				'type'    => self::TYPE_BOOL,
				'default' => false,
			),
			'emit_og_locale'                      => array(
				'type'    => self::TYPE_BOOL,
				'default' => true,
			),
		);
	}

	/**
	 * The default value for every setting.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults() {
		if ( null === self::$defaults ) {
			$defaults = array();
			foreach ( self::definitions() as $key => $def ) {
				$defaults[ $key ] = $def['default'];
			}

			self::$defaults = $defaults;
		}

		return self::$defaults;
	}

	/**
	 * Reset the class's memoised schema (test seam, Issue #721).
	 *
	 * `definitions()`/`defaults()` cache for a request's lifetime because the
	 * schema is pure — but a test runner reuses one process across many
	 * simulated requests, so `WakaLang\Testing\StateReset` drops the memos in
	 * every test's `set_up()` instead of letting one test's built schema be
	 * frozen into the next.
	 *
	 * @return void
	 */
	public static function reset_for_tests() {
		self::$definitions = null;
		self::$defaults    = null;
	}

	/**
	 * Sanitise a (partial or full) settings array, dropping unknown keys.
	 *
	 * Reproduces the historical per-type rules: booleans via emptiness, enums fall
	 * back to their default on an invalid value, strings via `sanitize_key`, URLs
	 * via `esc_url_raw`; a missing key takes its default.
	 *
	 * @param array<string,mixed> $settings Raw settings.
	 * @return array<string,mixed>
	 */
	public static function sanitize( array $settings ) {
		$clean = array();
		foreach ( self::definitions() as $key => $def ) {
			$clean[ $key ] = self::sanitize_value( $def, $settings, $key );
		}

		return $clean;
	}

	/**
	 * The Abilities/REST JSON Schema `properties` map for the settings object.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function json_schema_properties() {
		$properties = array();
		foreach ( self::definitions() as $key => $def ) {
			if ( self::TYPE_BOOL === $def['type'] ) {
				$properties[ $key ] = array( 'type' => 'boolean' );
			} elseif ( self::TYPE_ENUM === $def['type'] ) {
				$properties[ $key ] = array(
					'type' => 'string',
					'enum' => $def['choices'],
				);
			} elseif ( self::TYPE_LIST === $def['type'] ) {
				$properties[ $key ] = array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				);
			} else {
				$properties[ $key ] = array( 'type' => 'string' );
			}
		}

		return $properties;
	}

	/**
	 * Sanitise a single setting per its descriptor.
	 *
	 * @param array<string,mixed> $def      Setting descriptor.
	 * @param array<string,mixed> $settings Raw settings.
	 * @param string              $key      Setting key.
	 * @return mixed
	 */
	private static function sanitize_value( array $def, array $settings, $key ) {
		$has = isset( $settings[ $key ] );

		switch ( $def['type'] ) {
			case self::TYPE_BOOL:
				return ! empty( $settings[ $key ] );

			case self::TYPE_URL:
				return $has ? esc_url_raw( (string) $settings[ $key ] ) : $def['default'];

			case self::TYPE_LIST:
				if ( ! $has || ! is_array( $settings[ $key ] ) ) {
					return $def['default'];
				}

				$clean = array();
				foreach ( $settings[ $key ] as $value ) {
					$value = sanitize_key( (string) $value );
					if ( '' !== $value ) {
						$clean[] = $value;
					}
				}

				return array_values( array_unique( $clean ) );

			case self::TYPE_ENUM:
				$value = $has ? sanitize_key( (string) $settings[ $key ] ) : $def['default'];

				return in_array( $value, $def['choices'], true ) ? $value : $def['default'];

			case self::TYPE_STRING:
			default:
				return $has ? sanitize_key( (string) $settings[ $key ] ) : $def['default'];
		}
	}
}
