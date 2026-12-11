<?php
/**
 * Persisted plugin options (settings and language registry).
 *
 * @package WakaLang
 */

namespace WakaLang\Infrastructure;

use WakaLang\Language\LanguageValidator;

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
	 * Object-cache group holding the settings validity marker (Issue #432).
	 *
	 * Settings are read once per rendered URL by the link filters, so an archive
	 * page reaches {@see get_settings()} well over a hundred times per request,
	 * each time re-reading the option and re-merging it over the schema defaults.
	 * Each gateway instance memoises the merged array instead ({@see $settings_memo})
	 * and re-validates it against this group's `last_changed` marker, which is far
	 * cheaper to read. Core's own `last_changed` helpers own the marker value: it is
	 * a `microtime()` string, so it moves forward across processes as well as within
	 * one, and a miss (a flushed cache) always mints a value never used before —
	 * a flush can therefore never be mistaken for "unchanged".
	 * {@see \WakaLang\Translation\PostsCacheInvalidator} uses the same mechanism on
	 * core's `posts` group.
	 *
	 * Unlike the language registry above, the group is declared **non-persistent**:
	 * `wakalang_settings` is autoloaded, so the marker exists to save CPU within one
	 * request, and a persistent backend would turn each read into a network call.
	 *
	 * The group is not global either, so on multisite the marker is keyed per blog:
	 * `switch_to_blog()` lands on a different (or absent) marker and the memo is
	 * re-read from that blog's own option, which a plain static could not do.
	 */
	const SETTINGS_CACHE_GROUP = 'wakalang_settings';

	/**
	 * Whether {@see SETTINGS_CACHE_GROUP} has been declared non-persistent yet.
	 *
	 * @var bool
	 */
	private static $settings_group_registered = false;

	/**
	 * Merged settings memoised for this instance, or null when not yet read.
	 *
	 * @var array<string,mixed>|null
	 */
	private $settings_memo = null;

	/**
	 * The marker {@see $settings_memo} was taken at ('' = never).
	 *
	 * @var string
	 */
	private $settings_memo_generation = '';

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
	 * Memoised per instance for as long as the settings marker holds (Issue #432);
	 * every write path bumps it, so a read that follows a save still returns the
	 * new values.
	 *
	 * @return array<string,mixed>
	 */
	public function get_settings() {
		$generation = self::settings_generation();

		if ( null !== $this->settings_memo && $generation === $this->settings_memo_generation ) {
			return $this->settings_memo;
		}

		$saved = get_option( self::SETTINGS, array() );

		$this->settings_memo            = wp_parse_args( is_array( $saved ) ? $saved : array(), self::default_settings() );
		$this->settings_memo_generation = $generation;

		return $this->settings_memo;
	}

	/**
	 * Discard the settings memoised by every instance.
	 *
	 * The single invalidation chokepoint: {@see update_settings()} and
	 * {@see maybe_seed_settings()} call it directly, and
	 * {@see register_cache_invalidation()} wires it to the WordPress option hooks
	 * so a write that never touches this class — the Settings API save on
	 * `options.php`, or a third-party `update_option()` — invalidates it too.
	 *
	 * @return void
	 */
	public static function flush_settings_cache() {
		self::register_settings_cache_group();

		wp_cache_set_last_changed( self::SETTINGS_CACHE_GROUP );
	}

	/**
	 * The marker every memo is validated against, seeded on a cache miss.
	 *
	 * @return string
	 */
	private static function settings_generation() {
		self::register_settings_cache_group();

		return (string) wp_cache_get_last_changed( self::SETTINGS_CACHE_GROUP );
	}

	/**
	 * Wire {@see flush_settings_cache()} to WordPress's own option hooks.
	 *
	 * Called once from {@see \WakaLang\Plugin::boot()}. The admin Settings API
	 * writes `wakalang_settings` through core rather than through
	 * {@see update_settings()}, so without this a save would leave the shared
	 * gateway serving pre-save values for the rest of the request.
	 *
	 * Registered at the lowest possible priority because another listener on the
	 * same hook already reads settings while it runs:
	 * {@see \WakaLang\Admin\SettingsPage::maybe_flush_rewrite_rules()} regenerates
	 * the rewrite rules, which resolve `url_mode` through this gateway. Invalidating
	 * first is what stops a url_mode change from baking the old mode into them.
	 *
	 * @return void
	 */
	public static function register_cache_invalidation() {
		foreach ( array( 'add_option_', 'update_option_', 'delete_option_' ) as $hook_prefix ) {
			add_action( $hook_prefix . self::SETTINGS, array( self::class, 'flush_settings_cache' ), PHP_INT_MIN );
		}
	}

	/**
	 * Declare the settings cache group non-persistent, once per process.
	 *
	 * Done lazily from {@see get_settings()} rather than only at boot so the
	 * activation path — which reaches this gateway before {@see \WakaLang\Plugin}
	 * has booted — can never populate a persistent backend with it.
	 *
	 * @return void
	 */
	private static function register_settings_cache_group() {
		if ( self::$settings_group_registered ) {
			return;
		}

		self::$settings_group_registered = true;

		wp_cache_add_non_persistent_groups( self::SETTINGS_CACHE_GROUP );
	}

	/**
	 * Reset the class's static state (test seam, Issue #721).
	 *
	 * `$settings_group_registered` marks that the non-persistent cache group
	 * declaration already happened in this process. That is true for a web
	 * server's lifetime, but a test runner reuses one process across many
	 * simulated requests — Track B rolls the DB back per test while this flag
	 * stays true, so `WakaLang\Testing\StateReset` re-arms it in every test's
	 * `set_up()`. `wp_cache_add_non_persistent_groups()` is idempotent.
	 *
	 * @return void
	 */
	public static function reset_for_tests() {
		self::$settings_group_registered = false;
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
	 * @return string One of `list`, `inline`, `dropdown`.
	 */
	public function switcher_style() {
		$settings = $this->get_settings();

		return (string) $settings['switcher_style'];
	}

	/**
	 * How the language switcher draws flags: Unicode emoji or the bundled
	 * SVG images (`assets/flags/`).
	 *
	 * @return string One of `emoji`, `image`.
	 */
	public function switcher_flag_style() {
		$settings = $this->get_settings();

		return (string) $settings['switcher_flag_style'];
	}

	/**
	 * Which flag the language `en` shows in the switcher.
	 *
	 * @return string One of `locale` (from the locale's region), `us`, `gb`.
	 */
	public function switcher_flag_english() {
		$settings = $this->get_settings();

		return (string) $settings['switcher_flag_english'];
	}

	/**
	 * Whether the admin bar shows the current-language indicator (and, on the
	 * front end, a submenu of other-language links).
	 *
	 * Independent of {@see show_switcher()} — the admin bar is a different UI
	 * surface from the shortcode/block/template switcher (Issue #635).
	 *
	 * @return bool
	 */
	public function admin_bar_language_menu_enabled() {
		$settings = $this->get_settings();

		return ! empty( $settings['admin_bar_language_menu_enabled'] );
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
	 * Whether front-end term lists should be scoped to the current language.
	 *
	 * Opt-in (default off, Issue #1116). When enabled,
	 * {@see \WakaLang\Frontend\TermQueryLanguageFilter} limits category lists,
	 * tag clouds and other front-end `get_terms()` lists to the current URL
	 * language's terms and counts each term's posts in that language only.
	 * Subordinate to {@see query_filter_enabled()}. A theme can opt a specific
	 * list out via the `wakalang_filter_term_queries` filter.
	 *
	 * @return bool
	 */
	public function term_query_filter_enabled() {
		$settings = $this->get_settings();

		return ! empty( $settings['term_query_filter_enabled'] );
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
	 * Whether the visitor-side language suggestion banner is enabled.
	 *
	 * When enabled, {@see \WakaLang\Frontend\LanguageSuggestionBanner} hands a
	 * small front-end script the page's translation availability and lets the
	 * *visitor's* browser decide whether to surface a "this page is also
	 * available in English" bar (Issue #710). The server never reads cookies or
	 * browser headers for this, so prefixed URLs stay fully page-cacheable
	 * (PRODUCT_SPEC §2.1).
	 *
	 * @return bool
	 */
	public function language_suggestion_banner_enabled() {
		$settings = $this->get_settings();

		return ! empty( $settings['language_suggestion_banner_enabled'] );
	}

	/**
	 * Whether the core per-language sitemap should stay enabled even when a
	 * third-party SEO plugin (Yoast/Rank Math) has disabled WordPress core's own
	 * sitemap in favour of its own.
	 *
	 * Off by default: an SEO plugin's own sitemap decision is respected unless the
	 * admin explicitly opts into running the language-split core sitemap alongside
	 * it (Issue #679 — the SEO plugin's own combined sitemap has no notion of
	 * WakaLang's languages, so an enabled language's content never gets its own
	 * `/en/…` sitemap entries without this).
	 *
	 * @return bool
	 */
	public function sitemap_force_core_with_seo_plugin() {
		$settings = $this->get_settings();

		return ! empty( $settings['sitemap_force_core_with_seo_plugin'] );
	}

	/**
	 * Whether WakaLang should emit `og:locale` / `og:locale:alternate` meta
	 * tags in `wp_head` for the current page's language.
	 *
	 * Only takes effect when no third-party SEO plugin is detected
	 * ({@see \WakaLang\Diagnostics\SeoEnvironment::active_plugin()}) — a
	 * detected plugin already owns Open Graph output, and WakaLang never
	 * competes with it (Issue #711).
	 *
	 * @return bool
	 */
	public function emit_og_locale() {
		$settings = $this->get_settings();

		return ! empty( $settings['emit_og_locale'] );
	}

	/**
	 * The WPML API compatibility layer setting (W16): auto, on or off.
	 *
	 * See {@see \WakaLang\Integrations\WpmlCompatLayer::is_enabled_by_setting()}.
	 *
	 * @return string
	 */
	public function wpml_compat_mode() {
		$settings = $this->get_settings();
		$mode     = isset( $settings['wpml_compat'] ) ? (string) $settings['wpml_compat'] : 'auto';

		return in_array( $mode, array( 'auto', 'on', 'off' ), true ) ? $mode : 'auto';
	}

	/**
	 * HTTP status for sending a language-prefixed source path to its published
	 * translation (Issue W17).
	 *
	 * `temporary` (302, the schema default) keeps the Issue #712 contract: the
	 * alias appeared because a translation was published after the path served
	 * the source, and unpublishing it must bring that view back. `permanent`
	 * (301) treats the alias as a stable old URL, which is what a site migrated
	 * from WPML needs to pass search ranking to the translated slug.
	 *
	 * @return int 301 or 302.
	 */
	public function translation_alias_redirect_status() {
		$settings = $this->get_settings();

		return isset( $settings['translation_alias_redirect'] ) && 'permanent' === $settings['translation_alias_redirect'] ? 301 : 302;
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

		// Invalidate directly rather than relying on the `update_option_` hook: the
		// hook is only registered once the plugin has booted, and update_option()
		// stays silent when the sanitised value is identical to the stored one.
		self::flush_settings_cache();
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
			update_option( self::SETTINGS, self::seed_settings(), true );
			self::flush_settings_cache();
		}
	}

	/**
	 * The settings written on a fresh install (Issue W9).
	 *
	 * Same as {@see default_settings()} except that url_mode is
	 * `hide_default_prefix`: activating WakaLang on a site that already has
	 * content keeps every existing URL (and `/`) where it is, instead of moving
	 * the default language under `/<code>/`. Only the seeded value changes; the
	 * schema fallback stays `prefix_all`, so a site whose stored settings predate
	 * this (or lack the key) keeps the mode it has been serving.
	 *
	 * @return array<string,mixed>
	 */
	public static function seed_settings() {
		$settings             = self::default_settings();
		$settings['url_mode'] = 'hide_default_prefix';

		return $settings;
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
				'code'           => sanitize_key( $row['code'] ),
				'locale'         => isset( $row['locale'] ) ? sanitize_text_field( $row['locale'] ) : '',
				'name'           => isset( $row['name'] ) ? sanitize_text_field( $row['name'] ) : '',
				'native_name'    => isset( $row['native_name'] ) ? sanitize_text_field( $row['native_name'] ) : '',
				'url_prefix'     => isset( $row['url_prefix'] ) ? sanitize_title( $row['url_prefix'] ) : '',
				'enabled'        => ! empty( $row['enabled'] ),
				'is_default'     => ! empty( $row['is_default'] ),
				// Issue #707: reuses LanguageValidator's own allow-list/case
				// normalisation (RewriteRules already depends on the Language
				// domain from Infrastructure, so this isn't a new direction) —
				// a duplicated inline check previously diverged in case
				// sensitivity from every other write path.
				'text_direction' => LanguageValidator::sanitize_text_direction( isset( $row['text_direction'] ) ? $row['text_direction'] : '' ),
			);
		}

		return $clean;
	}
}
