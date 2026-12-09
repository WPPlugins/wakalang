<?php
/**
 * Locates Rank Math's sitemap index path, when its sitemap module is active.
 *
 * @package WakaLang
 */

namespace WakaLang\Integrations;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only seam over Rank Math's sitemap module (W14).
 *
 * Rank Math serves its own sitemap index (`/sitemap_index.xml`), which
 * {@see \WakaLang\Frontend\RankMathSitemapLanguageFilter} splits per language
 * (`/en/sitemap_index.xml`, Issue #891). Rank Math itself writes only the
 * unprefixed index into robots.txt, so {@see \WakaLang\Frontend\RobotsTxtSitemapFilter}
 * asks this class for the index path relative to a language home.
 *
 * Every Rank Math call is guarded with `is_callable()`: a missing or renamed
 * method (a future Rank Math release) reads as "module not active" instead of
 * a fatal error, so robots.txt falls back to today's output.
 */
class RankMathSitemapLocator {

	/**
	 * The sitemap index path relative to the site home, e.g. `sitemap_index.xml`.
	 *
	 * Mirrors Rank Math's own `Router::get_base_url()`: the base (`index.php/`
	 * under index permalinks, filterable via `rank_math/sitemap/base_url`) plus
	 * the index slug (filterable via `rank_math/sitemap/index/slug`).
	 *
	 * @return string Empty when Rank Math or its sitemap module is not active.
	 */
	public function index_path() {
		if ( ! $this->sitemap_module_active() ) {
			return '';
		}

		$slug_callback = array( 'RankMath\\Sitemap\\Sitemap', 'get_sitemap_index_slug' );
		$base_callback = array( 'RankMath\\Sitemap\\Router', 'get_sitemap_base' );

		if ( ! is_callable( $slug_callback ) ) {
			return '';
		}

		$slug = (string) call_user_func( $slug_callback );
		if ( '' === $slug ) {
			return '';
		}

		$base = is_callable( $base_callback ) ? (string) call_user_func( $base_callback ) : '';

		return ltrim( $base, '/' ) . $slug . '.xml';
	}

	/**
	 * Whether Rank Math is loaded and its sitemap module is switched on.
	 *
	 * @return bool
	 */
	private function sitemap_module_active() {
		$callback = array( 'RankMath\\Helper', 'is_module_active' );
		if ( ! is_callable( $callback ) ) {
			return false;
		}

		return (bool) call_user_func( $callback, 'sitemap' );
	}
}
