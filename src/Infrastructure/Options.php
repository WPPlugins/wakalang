<?php
/**
 * Persisted plugin options (settings and language registry).
 *
 * @package WakaLang
 */

namespace WakaLang\Infrastructure;

defined( 'ABSPATH' ) || exit;

/**
 * Thin, sanitising wrapper around the WordPress Options API for WakaLang.
 */
class Options {

	const SETTINGS   = 'wakalang_settings';
	const LANGUAGES  = 'wakalang_languages';
	const DB_VERSION = 'wakalang_db_version';

	/**
	 * Object-cache coordinates for the language registry.
	 *
	 * The cache identity lives here, next to the option it mirrors, so the write
	 * chokepoint ({@see update_languages()}) can purge it without depending on the
	 * higher-level repository. {@see \WakaLang\Language\LanguageRepository} reads
	 * through these (aliased on the repository for its consumers).
	 */
	const LANGUAGES_CACHE_GROUP = 'wakalang_languages';
	const LANGUAGES_CACHE_KEY   = 'registry';

	/**
	 * Default plugin settings.
	 *
	 * @return array<string,mixed>
	 */
	public static function default_settings() {
		return array(
			'default_language'                => 'ja',
			'url_mode'                        => 'prefix_all',
			'fallback_mode'                   => 'hide',
			'enable_x_default'                => true,
			'x_default_url'                   => '',
			'detect_browser_language_on_root' => true,
			'enable_locale_switch'            => true,
			'store_preferred_language_cookie' => true,
			'delete_data_on_uninstall'        => false,
			'show_switcher'                   => true,
			'switcher_location'               => 'manual',
			'switcher_display_mode'           => 'name',
			'query_filter_enabled'            => true,
			'query_filter_untagged'           => 'show_in_default',
		);
	}

	/**
	 * Read the merged settings (saved values over defaults).
	 *
	 * @return array<string,mixed>
	 */
	public function get_settings() {
		$saved = get_option( self::SETTINGS, array() );

		return wp_parse_args( is_array( $saved ) ? $saved : array(), self::default_settings() );
	}

	/**
	 * The configured missing-translation fallback mode.
	 *
	 * The single source for the `fallback_mode` policy, read by both the switcher
	 * fallback (`FallbackResolver`) and the internal-link fallback
	 * (`TranslationUrlFilter`). `get_settings()` merges the defaults, so the key is
	 * always present (defaulting to `hide`).
	 *
	 * @return string One of `hide`, `default_language`, `language_home`.
	 */
	public function fallback_mode() {
		$settings = $this->get_settings();

		return (string) $settings['fallback_mode'];
	}

	/**
	 * Whether the front-end language switcher should be displayed at all.
	 *
	 * A global on/off that short-circuits every switcher output path (shortcode,
	 * block, template functions) without touching where it is placed (Issue #83).
	 *
	 * @return bool
	 */
	public function show_switcher() {
		$settings = $this->get_settings();

		return ! empty( $settings['show_switcher'] );
	}

	/**
	 * Where WakaLang should automatically output the language switcher.
	 *
	 * `manual` preserves the original shortcode/block/template-function flow;
	 * `header` and `footer` let admins place the same switcher in theme chrome.
	 *
	 * @return string One of `manual`, `header`, `footer`.
	 */
	public function switcher_location() {
		$settings = $this->get_settings();

		return (string) $settings['switcher_location'];
	}

	/**
	 * How the language switcher should display each language label.
	 *
	 * @return string One of `name`, `flag`, `flag_and_name`.
	 */
	public function switcher_display_mode() {
		$settings = $this->get_settings();

		return (string) $settings['switcher_display_mode'];
	}

	/**
	 * The configured URL mode.
	 *
	 * @return string One of `prefix_all`, `hide_default_prefix`.
	 */
	public function url_mode() {
		$settings = $this->get_settings();

		return (string) $settings['url_mode'];
	}

	/**
	 * Whether the default language should use the bare site root.
	 *
	 * @return bool
	 */
	public function hides_default_prefix() {
		return 'hide_default_prefix' === $this->url_mode();
	}

	/**
	 * Whether WordPress core's locale should follow the current language.
	 *
	 * When enabled, {@see \WakaLang\Frontend\LocaleSwitcher} aligns theme/plugin
	 * `.mo` translations and date/number formatting with the URL-prefix language.
	 *
	 * @return bool
	 */
	public function enable_locale_switch() {
		$settings = $this->get_settings();

		return ! empty( $settings['enable_locale_switch'] );
	}

	/**
	 * Whether front-end post listings should be scoped to the current language.
	 *
	 * When enabled, {@see \WakaLang\Frontend\QueryLanguageFilter} limits the blog
	 * index, archives and search to posts that belong in the current URL-prefix
	 * language (PRODUCT_SPEC §2.1 / §7).
	 *
	 * @return bool
	 */
	public function query_filter_enabled() {
		$settings = $this->get_settings();

		return ! empty( $settings['query_filter_enabled'] );
	}

	/**
	 * How posts with no language assignment surface in language listings.
	 *
	 * Maps directly onto the {@see \WakaLang\Translation\LanguageQueryClauses}
	 * `POLICY_*` constants (`show_in_default` / `show_everywhere` / `hide`).
	 *
	 * @return string One of `show_in_default`, `show_everywhere`, `hide`.
	 */
	public function query_filter_untagged_policy() {
		$settings = $this->get_settings();

		return (string) $settings['query_filter_untagged'];
	}

	/**
	 * Persist settings after sanitising.
	 *
	 * @param array<string,mixed> $settings Raw settings.
	 * @return void
	 */
	public function update_settings( array $settings ) {
		// Autoloaded: read on (almost) every front-end request (url_mode,
		// fallback_mode, hreflang) — one alloptions fetch beats a per-request query.
		update_option( self::SETTINGS, $this->sanitize_settings( $settings ), true );
	}

	/**
	 * Write default settings if none have been stored yet.
	 *
	 * @return void
	 */
	public function maybe_seed_settings() {
		if ( false === get_option( self::SETTINGS, false ) ) {
			update_option( self::SETTINGS, self::default_settings(), true );
		}
	}

	/**
	 * The stored database schema version, or '' when never installed.
	 *
	 * @return string
	 */
	public function get_db_version() {
		return (string) get_option( self::DB_VERSION, '' );
	}

	/**
	 * Persist the database schema version.
	 *
	 * @param string $version Schema version.
	 * @return void
	 */
	public function update_db_version( $version ) {
		// Not autoloaded: read only at activation/admin time, so it stays out of
		// the per-request alloptions payload (PRODUCT_SPEC §14.4).
		update_option( self::DB_VERSION, (string) $version, false );
	}

	/**
	 * Read the raw (untrusted) language registry rows.
	 *
	 * @return array<int,mixed>
	 */
	public function get_languages() {
		$saved = get_option( self::LANGUAGES, array() );

		return is_array( $saved ) ? $saved : array();
	}

	/**
	 * Persist the language registry after sanitising.
	 *
	 * @param array<int,array<string,mixed>> $languages Raw language rows.
	 * @return void
	 */
	public function update_languages( array $languages ) {
		// Autoloaded: the registry is read on every request for current-language
		// detection, so it belongs in the autoload set.
		update_option( self::LANGUAGES, $this->sanitize_languages( $languages ), true );

		// This is the single write chokepoint for the registry (Activator,
		// SettingsTransfer and LanguageRepository::replace_all all route through
		// here), so purging the registry object cache here keeps every writer
		// honest — a persistent cache never serves a stale language list.
		wp_cache_delete( self::LANGUAGES_CACHE_KEY, self::LANGUAGES_CACHE_GROUP );
	}

	/**
	 * Sanitise a settings array.
	 *
	 * @param array<string,mixed> $settings Raw settings.
	 * @return array<string,mixed>
	 */
	public function sanitize_settings( array $settings ) {
		$defaults = self::default_settings();
		$clean    = $defaults;

		$clean['default_language'] = isset( $settings['default_language'] )
			? sanitize_key( $settings['default_language'] )
			: $defaults['default_language'];

		$url_mode               = isset( $settings['url_mode'] ) ? sanitize_key( $settings['url_mode'] ) : $defaults['url_mode'];
		$clean['url_mode']      = in_array( $url_mode, array( 'prefix_all', 'hide_default_prefix' ), true ) ? $url_mode : 'prefix_all';
		$fallback               = isset( $settings['fallback_mode'] ) ? sanitize_key( $settings['fallback_mode'] ) : $defaults['fallback_mode'];
		$clean['fallback_mode'] = in_array( $fallback, array( 'hide', 'default_language', 'language_home' ), true ) ? $fallback : 'hide';

		$clean['enable_x_default']                = ! empty( $settings['enable_x_default'] );
		$clean['x_default_url']                   = isset( $settings['x_default_url'] ) ? esc_url_raw( $settings['x_default_url'] ) : '';
		$clean['detect_browser_language_on_root'] = ! empty( $settings['detect_browser_language_on_root'] );
		$clean['enable_locale_switch']            = ! empty( $settings['enable_locale_switch'] );
		$clean['store_preferred_language_cookie'] = ! empty( $settings['store_preferred_language_cookie'] );
		$clean['delete_data_on_uninstall']        = ! empty( $settings['delete_data_on_uninstall'] );
		$clean['show_switcher']                   = ! empty( $settings['show_switcher'] );
		$location                                 = isset( $settings['switcher_location'] ) ? sanitize_key( $settings['switcher_location'] ) : $defaults['switcher_location'];
		$clean['switcher_location']               = in_array( $location, array( 'manual', 'header', 'footer', 'post_start', 'post_end' ), true ) ? $location : 'manual';
		$display_mode                             = isset( $settings['switcher_display_mode'] ) ? sanitize_key( $settings['switcher_display_mode'] ) : $defaults['switcher_display_mode'];
		$clean['switcher_display_mode']           = in_array( $display_mode, array( 'name', 'flag', 'flag_and_name' ), true ) ? $display_mode : 'name';

		$clean['query_filter_enabled']  = ! empty( $settings['query_filter_enabled'] );
		$untagged                       = isset( $settings['query_filter_untagged'] ) ? sanitize_key( $settings['query_filter_untagged'] ) : $defaults['query_filter_untagged'];
		$clean['query_filter_untagged'] = in_array( $untagged, array( 'show_in_default', 'show_everywhere', 'hide' ), true ) ? $untagged : 'show_in_default';

		return $clean;
	}

	/**
	 * Sanitise the (untrusted) language registry rows.
	 *
	 * @param array<int,mixed> $languages Raw language rows.
	 * @return array<int,array<string,mixed>>
	 */
	public function sanitize_languages( array $languages ) {
		$clean = array();

		foreach ( $languages as $row ) {
			if ( ! is_array( $row ) || empty( $row['code'] ) ) {
				continue;
			}

			$clean[] = array(
				'code'        => sanitize_key( $row['code'] ),
				'locale'      => isset( $row['locale'] ) ? sanitize_text_field( $row['locale'] ) : '',
				'name'        => isset( $row['name'] ) ? sanitize_text_field( $row['name'] ) : '',
				'native_name' => isset( $row['native_name'] ) ? sanitize_text_field( $row['native_name'] ) : '',
				'url_prefix'  => isset( $row['url_prefix'] ) ? sanitize_title( $row['url_prefix'] ) : '',
				'enabled'     => ! empty( $row['enabled'] ),
				'is_default'  => ! empty( $row['is_default'] ),
			);
		}

		return $clean;
	}
}
