<?php
/**
 * Adds one `Sitemap:` line per enabled language to robots.txt.
 *
 * @package WakaLang
 */

namespace WakaLang\Frontend;

use WakaLang\Infrastructure\Options;
use WakaLang\Integrations\RankMathSitemapLocator;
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
 *
 * Rank Math (W14): Rank Math disables the core sitemap and writes only its own
 * unprefixed `sitemap_index.xml` into robots.txt, while
 * {@see RankMathSitemapLanguageFilter} serves one index per language
 * (`/en/sitemap_index.xml`, Issue #891). When Rank Math's sitemap module is
 * active and that per-language split is on (`query_filter_enabled`), this
 * filter also appends one Rank Math index line per enabled language, with the
 * same de-duplication. The core and Rank Math lines are decided independently,
 * so running both sitemaps side by side lists both.
 *
 * The filter runs at priority {@see self::PRIORITY} (after 10): Rank Math's
 * robots.txt editor replaces the whole output at priority 10, which would
 * otherwise discard the per-language lines.
 */
class RobotsTxtSitemapFilter {

	/**
	 * `robots_txt` priority: after Rank Math's priority-10 robots.txt editor.
	 */
	const PRIORITY = 20;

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
	 * Plugin options (the per-language sitemap split switch).
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Rank Math sitemap index locator.
	 *
	 * @var RankMathSitemapLocator
	 */
	private $rank_math;

	/**
	 * Constructor.
	 *
	 * @param LanguageRepository          $repository Language registry.
	 * @param UrlBuilder                  $builder    URL builder.
	 * @param Options|null                $options    Plugin options (defaults to a fresh reader).
	 * @param RankMathSitemapLocator|null $rank_math  Rank Math locator (defaults to the live one).
	 */
	public function __construct( LanguageRepository $repository, UrlBuilder $builder, ?Options $options = null, ?RankMathSitemapLocator $rank_math = null ) {
		$this->repository = $repository;
		$this->builder    = $builder;
		$this->options    = null !== $options ? $options : new Options();
		$this->rank_math  = null !== $rank_math ? $rank_math : new RankMathSitemapLocator();
	}

	/**
	 * Hook into robots.txt generation.
	 *
	 * @return void
	 */
	public function register() {
		add_filter( 'robots_txt', array( $this, 'filter' ), self::PRIORITY, 2 );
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

		$paths = $this->sitemap_paths();
		if ( empty( $paths ) ) {
			return $output;
		}

		$existing = $this->existing_sitemap_urls( $output );
		$lines    = array();

		foreach ( $paths as $path ) {
			foreach ( $this->repository->enabled() as $language ) {
				$home = $this->builder->home( $language->code() );
				if ( '' === $home ) {
					continue;
				}

				$sitemap_url = $home . $path;
				if ( in_array( $sitemap_url, $existing, true ) ) {
					continue;
				}

				$existing[] = $sitemap_url;
				$lines[]    = 'Sitemap: ' . esc_url( $sitemap_url );
			}
		}

		if ( empty( $lines ) ) {
			return $output;
		}

		return rtrim( $output, "\n" ) . "\n" . implode( "\n", $lines ) . "\n";
	}

	/**
	 * Sitemap index paths (relative to a language home) to advertise.
	 *
	 * @return string[]
	 */
	private function sitemap_paths() {
		$paths = array();

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- reading WordPress core's own hook, mirrors SitemapCheck.
		if ( apply_filters( 'wp_sitemaps_enabled', true ) ) {
			$paths[] = 'wp-sitemap.xml';
		}

		// Rank Math's per-language index exists only while the language split
		// (RankMathSitemapLanguageFilter) is on; otherwise every language's
		// index would list every language's content.
		if ( $this->options->query_filter_enabled() ) {
			$rank_math = $this->rank_math->index_path();
			if ( '' !== $rank_math ) {
				$paths[] = $rank_math;
			}
		}

		return $paths;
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
