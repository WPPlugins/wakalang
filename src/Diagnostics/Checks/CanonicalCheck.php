<?php
/**
 * Check: canonical URL source vs the current-language prefix.
 *
 * @package WakaLang
 */

namespace WakaLang\Diagnostics\Checks;

use WakaLang\Diagnostics\AbstractCheck;
use WakaLang\Diagnostics\Finding;
use WakaLang\Diagnostics\SeoEnvironment;

defined( 'ABSPATH' ) || exit;

/**
 * "canonicalと現在言語prefixの競合" (issue #286).
 *
 * WakaLang deliberately does not emit canonical tags (PRODUCT_SPEC §8.2); it
 * leaves them to WordPress core or an SEO plugin. When an SEO plugin is active
 * it becomes the canonical source, and a canonical that drops the language
 * prefix would collapse `/en/…` and `/ja/…` into one indexed URL. This check is
 * an environment detection only — bounded, no scanning — that flags the
 * situation to verify. It never rewrites the SEO plugin's settings (non-goal).
 */
class CanonicalCheck extends AbstractCheck {

	/**
	 * SEO plugin detection.
	 *
	 * @var SeoEnvironment
	 */
	private $seo;

	/**
	 * Constructor.
	 *
	 * @param SeoEnvironment $seo SEO plugin detection.
	 */
	public function __construct( SeoEnvironment $seo ) {
		$this->seo = $seo;
	}

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function id() {
		return 'canonical';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label() {
		return __( 'Canonical URLs', 'wakalang' );
	}

	/**
	 * Run the check.
	 *
	 * @return Finding[]
	 */
	public function run() {
		$plugin = $this->seo->active_plugin();

		if ( null === $plugin ) {
			return array(
				$this->good(
					'core_canonical',
					__( 'No third-party canonical source detected', 'wakalang' ),
					__( 'WordPress core self-canonical URLs already carry the current language prefix.', 'wakalang' )
				),
			);
		}

		return array(
			$this->recommended(
				'seo_plugin_canonical',
				__( 'An SEO plugin controls canonical URLs', 'wakalang' ),
				sprintf(
					/* translators: %s: SEO plugin name. */
					__( '%s controls canonical URLs. WakaLang does not emit them. Confirm each language keeps its prefix in the canonical (for example /en/…) so translations are not deduplicated to one URL.', 'wakalang' ),
					$plugin
				),
				array(
					'type'  => 'plugin',
					'value' => $plugin,
				)
			),
		);
	}
}
