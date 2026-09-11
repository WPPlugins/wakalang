<?php
/**
 * Public template/API functions for theme and add-on developers.
 *
 * Loaded explicitly at runtime (and via Composer `files` autoload for tooling).
 *
 * @package WakaLang
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'wakalang_get_version' ) ) {
	/**
	 * WakaLang version.
	 *
	 * @return string
	 */
	function wakalang_get_version() {
		return WAKALANG_VERSION;
	}
}

if ( ! function_exists( 'wakalang_get_current_language' ) ) {
	/**
	 * The current request's language code.
	 *
	 * @return string
	 */
	function wakalang_get_current_language() {
		$plugin = \WakaLang\Plugin::instance();

		return $plugin ? $plugin->context()->get_current_language() : '';
	}
}

if ( ! function_exists( 'wakalang_get_supported_languages' ) ) {
	/**
	 * Enabled language codes.
	 *
	 * @return string[]
	 */
	function wakalang_get_supported_languages() {
		$plugin = \WakaLang\Plugin::instance();

		return $plugin ? $plugin->repository()->codes() : array();
	}
}

if ( ! function_exists( 'wakalang_is_feature_enabled' ) ) {
	/**
	 * Whether a named feature is enabled (core or add-on supplied).
	 *
	 * @param string $feature Feature key.
	 * @return bool
	 */
	function wakalang_is_feature_enabled( $feature ) {
		/**
		 * Filter the map of available WakaLang features.
		 *
		 * @since 0.1.0
		 *
		 * @param array<string,bool> $features Feature flag map.
		 */
		$features = (array) apply_filters( 'wakalang_available_features', array() );

		return ! empty( $features[ $feature ] );
	}
}

if ( ! function_exists( 'wakalang_is_pro_active' ) ) {
	/**
	 * Whether WakaLang Pro is active.
	 *
	 * @return bool
	 */
	function wakalang_is_pro_active() {
		/**
		 * Filter whether WakaLang Pro is active. Pro sets this to true.
		 *
		 * @since 0.1.0
		 *
		 * @param bool $active Defaults to false.
		 */
		return (bool) apply_filters( 'wakalang_is_pro_active', false );
	}
}

if ( ! function_exists( 'wakalang_get_canonical_url' ) ) {
	/**
	 * The canonical URL WakaLang would resolve for an object in a language.
	 *
	 * WakaLang itself never emits a canonical tag (PRODUCT_SPEC §8.2) — this is
	 * a seam for a theme, or a thin SEO-plugin integration, to read the
	 * language-correct canonical target (accounting for WakaLang's own
	 * translation links and URL prefixes) and feed it into that plugin's own
	 * canonical filter, e.g. Yoast's `wpseo_canonical` or Rank Math's
	 * `rank_math/frontend/canonical` (Issue #711).
	 *
	 * @param int    $object_id     Post/page id. 0 (default) resolves the current queried object.
	 * @param string $language_code Target language code. '' (default) resolves the current language.
	 * @return string Absolute URL, or '' when it cannot be resolved.
	 */
	function wakalang_get_canonical_url( $object_id = 0, $language_code = '' ) {
		$plugin = \WakaLang\Plugin::instance();

		if ( ! $plugin ) {
			return '';
		}

		return $plugin->canonical_url_resolver()->resolve( (int) $object_id, (string) $language_code );
	}
}

if ( ! function_exists( 'wakalang_content_schema' ) ) {
	/**
	 * The resolved declarative content schema as a diagnosable array.
	 *
	 * Returns the validated, conflict-resolved view of every `post_meta` /
	 * `block_attribute` rule (from the `wakalang_content_schema` filter, built-in
	 * defaults and any discovered wpml-config.xml) plus the diagnostic warnings
	 * gathered while resolving them. Reading this builds the schema lazily.
	 *
	 * @return array<string,mixed> `array( 'post_meta' => ..., 'block_attribute' => ..., 'warnings' => ... )`.
	 */
	function wakalang_content_schema() {
		$plugin = \WakaLang\Plugin::instance();
		if ( ! $plugin ) {
			// Only reachable if the function is called before the plugin booted; the
			// honest answer is "defaults only, nothing resolved yet".
			return \WakaLang\Schema\ContentSchema::built_in()->to_array();
		}

		return $plugin->content_schema()->content_schema()->to_array();
	}
}

if ( ! function_exists( 'wakalang_get_language_switcher' ) ) {
	/**
	 * Get the language switcher HTML.
	 *
	 * @param array<string,mixed> $args Switcher args (show, hide_current, class, flags).
	 * @return string
	 */
	function wakalang_get_language_switcher( $args = array() ) {
		$plugin = \WakaLang\Plugin::instance();

		return $plugin ? $plugin->switcher()->render( (array) $args ) : '';
	}
}

if ( ! function_exists( 'wakalang_language_switcher' ) ) {
	/**
	 * Echo (or, with 'echo' => false, return) the language switcher.
	 *
	 * @param array<string,mixed> $args Switcher args. Set 'echo' => false to return.
	 * @return string|null
	 */
	function wakalang_language_switcher( $args = array() ) {
		$args = (array) $args;
		$html = wakalang_get_language_switcher( $args );

		if ( isset( $args['echo'] ) && false === $args['echo'] ) {
			return $html;
		}

		echo wp_kses( $html, \WakaLang\Frontend\LanguageSwitcher::allowed_html() );

		return null;
	}
}
