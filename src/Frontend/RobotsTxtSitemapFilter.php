<?php
/**
 * Adds one `Sitemap:` line per enabled language to robots.txt.
 *
 * @package WakaLang
 */

namespace WakaLang\Frontend;

use WakaLang\Language\LanguageRepository;
use WakaLang\Routing\UrlBuilder;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress core's own `robots_txt` output names only the bare
 * `wp-sitemap.xml` (the current, unprefixed request's sitemap), so a language
 * whose sitemap lives under `/en/wp-sitemap.xml` ({@see SitemapLanguageFilter})
 * is never pointed at from robots.txt — a search engine has to discover it
 * through the sitemap index alone (Issue #711).
 *
 * This filter appends one `Sitemap:` line per enabled language, resolved from
 * {@see UrlBuilder::home()} so each line carries that language's own URL
 * prefix. It defers to core's own enabled/disabled decision
 * (`wp_sitemaps_enabled`, the same hook {@see \WakaLang\Diagnostics\Checks\SitemapCheck}
 * reads) — when an SEO plugin has disabled the core sitemap and the admin has
 * not opted into running it alongside the SEO plugin's own
 * (`sitemap_force_core_with_seo_plugin`, Issue #679), this filter adds nothing.
 * A language line whose URL already appears in core's own output (the
 * unprefixed default language, most commonly) is never duplicated.
 */
class RobotsTxtSitemapFilter {

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $repository;

	/**
	 * URL builder (per-language home URL).
	 *
	 * @var UrlBuilder
	 */
	private $builder;

	/**
	 * Constructor.
	 *
	 * @param LanguageRepository $repository Language registry.
	 * @param UrlBuilder         $builder    URL builder.
	 */
	public function __construct( LanguageRepository $repository, UrlBuilder $builder ) {
		$this->repository = $repository;
		$this->builder    = $builder;
	}

	/**
	 * Hook into robots.txt generation.
	 *
	 * @return void
	 */
	public function register() {
		add_filter( 'robots_txt', array( $this, 'filter' ), 10, 2 );
	}

	/**
	 * Append a `Sitemap:` line per enabled language.
	 *
	 * @param string $output    Existing robots.txt output.
	 * @param mixed  $is_public Whether the site allows indexing (core's raw `blog_public` option value; parameter named to match `robots_txt`'s own signature in spirit, `public` being a reserved word).
	 * @return string
	 */
	public function filter( $output, $is_public ) {
		$output = (string) $output;

		// A site that has opted out of indexing (WordPress's "Discourage search
		// engines" setting) gets no sitemap lines from core either; respect the
		// same site-owner decision {@see SitemapLanguageFilter::maybe_force_core_sitemap_enabled()}
		// already does not override. empty() treats both '0' and 0 as falsy,
		// which is how do_robots() passes a disabled blog_public option.
		if ( empty( $is_public ) ) {
			return $output;
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- reading WordPress core's own hook, mirrors SitemapCheck.
		if ( ! apply_filters( 'wp_sitemaps_enabled', true ) ) {
			return $output;
		}

		$existing = $this->existing_sitemap_urls( $output );
		$lines    = array();

		foreach ( $this->repository->enabled() as $language ) {
			$home = $this->builder->home( $language->code() );
			if ( '' === $home ) {
				continue;
			}

			$sitemap_url = $home . 'wp-sitemap.xml';
			if ( in_array( $sitemap_url, $existing, true ) ) {
				continue;
			}

			$existing[] = $sitemap_url;
			$lines[]    = 'Sitemap: ' . esc_url( $sitemap_url );
		}

		if ( empty( $lines ) ) {
			return $output;
		}

		return rtrim( $output, "\n" ) . "\n" . implode( "\n", $lines ) . "\n";
	}

	/**
	 * Extract every `Sitemap: <url>` value already present in robots.txt output.
	 *
	 * @param string $output Existing robots.txt output.
	 * @return string[]
	 */
	private function existing_sitemap_urls( $output ) {
		$urls = array();

		foreach ( preg_split( '/\r\n|\r|\n/', (string) $output ) as $line ) {
			if ( preg_match( '/^\s*Sitemap:\s*(\S+)/i', $line, $matches ) ) {
				$urls[] = $matches[1];
			}
		}

		return $urls;
	}
}
