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

	const SETTINGS            = 'wakalang_settings';
	const LANGUAGES           = 'wakalang_languages';
	const DB_VERSION          = 'wakalang_db_version';
	const TABLE_INSTALL_ERROR = 'wakalang_table_install_error';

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
	 * When Markdown Renderer for GitHub is active, url_mode defaults to
	 * hide_default_prefix so the two plugins' path-based URL conventions align
	 * without requiring manual configuration.
	 *
	 * @return array<string,mixed>
	 */
	public static function default_settings() {
		$defaults = SettingsSchema::defaults();
		if ( defined( 'GFMR_VERSION' ) ) {
			$defaults['url_mode'] = 'hide_default_prefix';
		}
		return $defaults;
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
	 * Which visual structure the language switcher should use.
	 *
	 * @return string One of `list`, `dropdown`.
	 */
	public function switcher_style() {
		$settings = $this->get_settings();

		return (string) $settings['switcher_style'];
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
	 * Whether secondary post queries should also be scoped to the current language.
	 *
	 * Opt-in (default off). When enabled, {@see \WakaLang\Frontend\QueryLanguageFilter}
	 * extends the current-language scope to secondary listing queries — Recent Posts
	 * widgets, Latest Posts blocks and theme/shortcode `WP_Query` runs — not just the
	 * main query. This is subordinate to {@see query_filter_enabled()}: it has no
	 * effect while the main listing filter is off. A theme can still opt a specific
	 * query out via the `wakalang_filter_secondary_queries` filter.
	 *
	 * @return bool
	 */
	public function secondary_query_filter_enabled() {
		$settings = $this->get_settings();

		return ! empty( $settings['secondary_query_filter_enabled'] );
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
	 * Whether a 404 should offer a link to another language's existing
	 * translation of the same content, when one is found.
	 *
	 * When enabled, {@see \WakaLang\Frontend\NotFoundLanguageFallbackNotice}
	 * inserts a modest notice into the 404 page footer; it never redirects
	 * automatically (PRODUCT_SPEC §2.1).
	 *
	 * @return bool
	 */
	public function not_found_language_fallback_enabled() {
		$settings = $this->get_settings();

		return ! empty( $settings['not_found_language_fallback_enabled'] );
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
	 * Apply a partial settings update, preserving every key not supplied.
	 *
	 * {@see update_settings()} (via {@see sanitize_settings()}) rebuilds the whole
	 * settings array from defaults, so handing it a single key would silently reset
	 * every other setting. Programmatic partial updates — REST, WP-CLI, the
	 * `wakalang/update-settings` ability — must go through here: it merges the patch
	 * over the current (already default-merged) settings first, then sanitises and
	 * persists, so unspecified keys keep their stored values.
	 *
	 * @param array<string,mixed> $partial Subset of settings keys to change.
	 * @return void
	 */
	public function patch_settings( array $partial ) {
		$this->update_settings( array_merge( $this->get_settings(), $partial ) );
	}

	/**
	 * Whether settings have ever been saved (vs. still on unstored defaults).
	 *
	 * The single home for this check; the Safe Start setup wizard
	 * ({@see \WakaLang\Onboarding\SiteInspector}) reads it to warn before
	 * overwriting a site that was already configured, and
	 * {@see maybe_seed_settings()} reuses it rather than duplicating the same
	 * `get_option()` test — no second, driftable "first run" signal.
	 *
	 * @return bool
	 */
	public function has_saved_settings() {
		return false !== get_option( self::SETTINGS, false );
	}

	/**
	 * Write default settings if none have been stored yet.
	 *
	 * @return void
	 */
	public function maybe_seed_settings() {
		if ( ! $this->has_saved_settings() ) {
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
	 * The database error recorded by the last failed table install, or '' when
	 * the table is installed (or no failure has been recorded yet).
	 *
	 * @return string
	 */
	public function get_table_install_error() {
		return (string) get_option( self::TABLE_INSTALL_ERROR, '' );
	}

	/**
	 * Record a failed table install's database error (issue #446).
	 *
	 * @param string $message Database error message ($wpdb->last_error).
	 * @return void
	 */
	public function record_table_install_error( $message ) {
		// Not autoloaded: diagnostic-only, read at admin time (PRODUCT_SPEC §14.4).
		update_option( self::TABLE_INSTALL_ERROR, (string) $message, false );
	}

	/**
	 * Clear a previously recorded table install error, after a successful install.
	 *
	 * @return void
	 */
	public function clear_table_install_error() {
		delete_option( self::TABLE_INSTALL_ERROR );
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
		return SettingsSchema::sanitize( $settings );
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
