<?php
/**
 * Detects a third-party SEO plugin that owns canonical/sitemap output.
 *
 * @package WakaLang
 */

namespace WakaLang\Diagnostics;

defined( 'ABSPATH' ) || exit;

/**
 * A tiny, injectable seam so the canonical and sitemap checks share one SEO
 * plugin detection (no duplicated `defined()` calls) and stay unit-testable
 * without defining real plugin constants. The version-constant + class fallbacks
 * mirror {@see \WakaLang\Seo\SeoMetaRenderer}'s own detection so the diagnostics
 * do not under-report a plugin that class-loads without setting its constant.
 */
class SeoEnvironment {

	/**
	 * Name of the active SEO plugin that emits canonical tags / its own sitemap,
	 * or null when none is detected.
	 *
	 * @return string|null
	 */
	public function active_plugin() {
		if ( defined( 'WPSEO_VERSION' ) || class_exists( 'WPSEO_Frontend', false ) || class_exists( 'YoastSEO', false ) ) {
			return 'Yoast SEO';
		}

		if ( defined( 'RANK_MATH_VERSION' ) || class_exists( 'RankMath', false ) || class_exists( '\RankMath', false ) ) {
			return 'Rank Math';
		}

		return null;
	}
}
