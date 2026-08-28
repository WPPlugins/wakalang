<?php
/**
 * Check: the core sitemap that WakaLang splits per language.
 *
 * @package WakaLang
 */

namespace WakaLang\Diagnostics\Checks;

use WakaLang\Diagnostics\AbstractCheck;
use WakaLang\Diagnostics\Finding;
use WakaLang\Diagnostics\SeoEnvironment;
use WakaLang\Infrastructure\Options;

defined( 'ABSPATH' ) || exit;

/**
 * "言語別サイトマップの欠落・重複" (issue #286).
 *
 * WakaLang splits WordPress core's `wp-sitemap.xml` per language
 * ({@see \WakaLang\Frontend\SitemapLanguageFilter}). If core sitemaps are
 * disabled there is nothing to split; if an SEO plugin ships its own sitemap it
 * is not language-split and may compete. Bounded: one filter read plus plugin
 * detection.
 */
class SitemapCheck extends AbstractCheck {

	/**
	 * SEO plugin detection.
	 *
	 * @var SeoEnvironment
	 */
	private $seo;

	/**
	 * Plugin options.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Constructor.
	 *
	 * @param SeoEnvironment $seo     SEO plugin detection.
	 * @param Options|null   $options Plugin options.
	 */
	public function __construct( SeoEnvironment $seo, ?Options $options = null ) {
		$this->seo     = $seo;
		$this->options = $options ? $options : new Options();
	}

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function id() {
		return 'sitemap';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label() {
		return __( 'Language sitemaps', 'wakalang' );
	}

	/**
	 * Run the check.
	 *
	 * @return Finding[]
	 */
	public function run() {
		$findings = array();

		// Read WordPress core's own hook to learn whether core sitemaps are on
		// (this mirrors how WP_Sitemaps::init() gates itself); we are not defining
		// a WakaLang hook here.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		if ( ! apply_filters( 'wp_sitemaps_enabled', true ) ) {
			$findings[] = $this->recommended(
				'core_sitemap_disabled',
				__( 'The core sitemap is disabled', 'wakalang' ),
				__( 'WordPress core sitemaps are disabled, so WakaLang has no sitemap to split per language. Re-enable the core sitemap or provide language sitemaps another way.', 'wakalang' ),
				array(
					'type'  => 'setting',
					'value' => 'wp_sitemaps_enabled',
				)
			);
		}

		$plugin = $this->seo->active_plugin();
		if ( null !== $plugin ) {
			$findings[] = $this->recommended(
				'competing_sitemap',
				__( 'An SEO plugin provides its own sitemap', 'wakalang' ),
				$this->options->sitemap_force_core_with_seo_plugin()
					? sprintf(
						/* translators: %s: SEO plugin name. */
						__( '%s provides its own sitemap, which WakaLang does not split by language. The core per-language sitemap is enabled alongside it ("Also emit the core sitemap alongside an SEO plugin", Settings -> SEO & hreflang).', 'wakalang' ),
						$plugin
					)
					: sprintf(
						/* translators: %s: SEO plugin name. */
						__( '%1$s provides its own sitemap, which WakaLang does not split by language. Enable "Also emit the core sitemap alongside an SEO plugin" under Settings -> SEO & hreflang to keep the language-split core sitemap running alongside it, or add per-language sitemaps in %1$s itself.', 'wakalang' ),
						$plugin
					),
				array(
					'type'  => 'plugin',
					'value' => $plugin,
				)
			);
		}

		return $this->problems_or_good(
			$findings,
			'sitemap_split',
			__( 'The core sitemap is split per language', 'wakalang' ),
			__( 'The WordPress core sitemap is enabled and WakaLang splits it into per-language sitemaps.', 'wakalang' )
		);
	}
}
