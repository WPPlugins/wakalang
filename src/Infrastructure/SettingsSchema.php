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
	 * Memoised descriptor maps, keyed by whether `wakalang_settings_schema`
	 * currently has callbacks (`base` vs `filtered`).
	 *
	 * The built-in schema is a compile-time constant, so caching it is sound.
	 * The public filter is append-only and request-stable once callbacks exist,
	 * but a late `add_filter()` after the unfiltered map was memoised must still
	 * run — hence two memos rather than one request-wide freeze.
	 *
	 * @var array<string,array<string,array<string,mixed>>>
	 */
	private static $definitions = array();

	/**
	 * Memoised defaults derived from {@see definitions()}, keyed the same way.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private static $defaults = array();

	/**
	 * The setting descriptors, in canonical order.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function definitions() {
		$key = self::memo_key();
		if ( ! isset( self::$definitions[ $key ] ) ) {
			$built = self::build_definitions();
			if ( 'filtered' === $key ) {
				$built = self::apply_schema_filter( $built );
			}
			self::$definitions[ $key ] = $built;
		}

		return self::$definitions[ $key ];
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
			'missing_translation_mode'            => array(
				'type'    => self::TYPE_ENUM,
				'choices' => array( 'not_found', 'show_source', 'redirect_source' ),
				'default' => 'not_found',
			),
			'translation_alias_redirect'          => array(
				'type'    => self::TYPE_ENUM,
				'choices' => array( 'temporary', 'permanent' ),
				'default' => 'temporary',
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
				'choices' => array( 'list', 'inline', 'dropdown' ),
				'default' => 'list',
			),
			'switcher_flag_style'                 => array(
				'type'    => self::TYPE_ENUM,
				'choices' => array( 'emoji', 'image' ),
				'default' => 'emoji',
			),
			'switcher_flag_english'               => array(
				'type'    => self::TYPE_ENUM,
				'choices' => array( 'locale', 'us', 'gb' ),
				'default' => 'locale',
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
			'term_query_filter_enabled'           => array(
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
			// WPML API compatibility layer (W16). `auto` turns it on when
			// WPML's settings remain in the database (a migrated site).
			'wpml_compat'                         => array(
				'type'    => self::TYPE_ENUM,
				'choices' => array( 'auto', 'on', 'off' ),
				'default' => 'auto',
			),
		);
	}

	/**
	 * Memo key: unfiltered built-ins vs the append-only public filter.
	 *
	 * @return string
	 */
	private static function memo_key() {
		return has_filter( 'wakalang_settings_schema' ) ? 'filtered' : 'base';
	}

	/**
	 * Let add-ons append settings keys. Built-in keys cannot be removed or
	 * have their type changed; colliding keys are ignored.
	 *
	 * @param array<string,array<string,mixed>> $built Built-in descriptors.
	 * @return array<string,array<string,mixed>>
	 */
	private static function apply_schema_filter( array $built ) {
		/**
		 * Filter the settings schema. Append-only: add keys with `type` and
		 * `default` (plus `choices` for enums). Built-in keys cannot be
		 * removed or have their type changed.
		 *
		 * @since 0.6.24
		 *
		 * @param array<string,array<string,mixed>> $definitions Setting descriptors.
		 */
		$filtered = apply_filters( 'wakalang_settings_schema', $built );

		$merged = $built;
		foreach ( $filtered as $name => $def ) {
			if ( isset( $built[ $name ] ) || '' === (string) $name ) {
				continue;
			}

			$accepted = self::accept_extension_definition( $def );
			if ( null !== $accepted ) {
				$merged[ (string) $name ] = $accepted;
			}
		}

		return $merged;
	}

	/**
	 * Validate an add-on setting descriptor.
	 *
	 * @param array<string,mixed> $def Raw descriptor.
	 * @return array<string,mixed>|null
	 */
	private static function accept_extension_definition( array $def ) {
		if ( ! isset( $def['type'] ) || ! array_key_exists( 'default', $def ) ) {
			return null;
		}

		$type    = (string) $def['type'];
		$allowed = array( self::TYPE_BOOL, self::TYPE_STRING, self::TYPE_ENUM, self::TYPE_LIST, self::TYPE_URL );
		if ( ! in_array( $type, $allowed, true ) ) {
			return null;
		}

		$accepted = array(
			'type'    => $type,
			'default' => $def['default'],
		);

		if ( self::TYPE_ENUM === $type ) {
			if ( empty( $def['choices'] ) || ! is_array( $def['choices'] ) ) {
				return null;
			}

			$choices = array();
			foreach ( $def['choices'] as $choice ) {
				$choice = sanitize_key( (string) $choice );
				if ( '' !== $choice ) {
					$choices[] = $choice;
				}
			}
			$choices = array_values( array_unique( $choices ) );
			if ( empty( $choices ) ) {
				return null;
			}

			$accepted['choices'] = $choices;
			$default             = sanitize_key( (string) $def['default'] );
			$accepted['default'] = in_array( $default, $choices, true ) ? $default : $choices[0];
		}

		if ( self::TYPE_LIST === $type && ! is_array( $accepted['default'] ) ) {
			$accepted['default'] = array();
		}

		if ( self::TYPE_BOOL === $type ) {
			$accepted['default'] = (bool) $accepted['default'];
		}

		return $accepted;
	}

	/**
	 * The default value for every setting.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults() {
		$key = self::memo_key();
		if ( ! isset( self::$defaults[ $key ] ) ) {
			$defaults = array();
			foreach ( self::definitions() as $name => $def ) {
				$defaults[ $name ] = $def['default'];
			}

			self::$defaults[ $key ] = $defaults;
		}

		return self::$defaults[ $key ];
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
		self::$definitions = array();
		self::$defaults    = array();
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
