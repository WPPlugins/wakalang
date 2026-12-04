<?php
/**
 * Check: root language negotiation vs full-page caching.
 *
 * @package WakaLang
 */

namespace WakaLang\Diagnostics\Checks;

use WakaLang\Diagnostics\AbstractCheck;
use WakaLang\Diagnostics\Finding;
use WakaLang\Diagnostics\PageCacheDetector;
use WakaLang\Infrastructure\Options;

defined( 'ABSPATH' ) || exit;

/**
 * "root redirectとcache-control / vary" (issue #286).
 *
 * When root language negotiation is on, `/` redirects by Accept-Language / cookie
 * and {@see \WakaLang\Frontend\RedirectController} sends `Vary: Accept-Language,
 * Cookie` with no-store. A full-page cache or CDN that ignores those headers can
 * pin the site root to one language for everyone. Reads only the setting and
 * bounded local cache/hosting signals without testing a response.
 */
class RootRedirectCacheCheck extends AbstractCheck {

	/**
	 * Settings.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Constructor.
	 *
	 * @param Options $options Settings.
	 */
	public function __construct( Options $options ) {
		$this->options = $options;
	}

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function id() {
		return 'root_redirect_cache';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label() {
		return __( 'Root language redirect', 'wakalang' );
	}

	/**
	 * Run the check.
	 *
	 * @return Finding[]
	 */
	public function run() {
		$settings = $this->options->get_settings();

		if ( empty( $settings['detect_browser_language_on_root'] ) ) {
			return array(
				$this->good(
					'negotiation_off',
					__( 'Root language negotiation is off', 'wakalang' ),
					__( 'WakaLang root language negotiation adds no per-visitor redirect. Other plugins or server rules may still affect whether the root is cacheable.', 'wakalang' )
				),
			);
		}

		$signals = $this->cache_signals();

		if ( empty( $signals ) ) {
			return array(
				$this->good(
					'negotiation_uncached',
					__( 'Root language negotiation is on', 'wakalang' ),
					__( 'WakaLang root negotiation uses Vary and private/no-store headers. No known local cache/CDN signals were found; a host cache or CDN may still exist. No root response was tested.', 'wakalang' )
				),
			);
		}

		return array(
			$this->recommended(
				'negotiation_cached',
				__( 'Review root cache/CDN configuration', 'wakalang' ),
				sprintf(
					/* translators: %s: fixed names of local cache/CDN signals, never their values. */
					__( 'Local cache/CDN signals: %s. These suggest a possible cache/CDN environment, not that the root is incorrectly cached. No root response was tested. Page caching may be disabled or the root already excluded. Request and response-cache headers on this request may be spoofed. Check that the site root bypasses shared caching and that its private/no-store and Vary: Accept-Language, Cookie headers are respected. Alternatively, disable root language negotiation if a fixed default-language entry is acceptable.', 'wakalang' ),
					implode( ', ', $signals )
				),
				array(
					'type'  => 'setting',
					'value' => 'detect_browser_language_on_root',
				),
				array(
					'label' => __( 'Open edge negotiation rules', 'wakalang' ),
					'url'   => admin_url( 'admin.php?page=wakalang-tools&tab=edge' ),
				)
			),
		);
	}

	/**
	 * Page-cache / CDN signals for this site.
	 *
	 * Overridable seam for tests; the default reads local facts only.
	 *
	 * @return string[]
	 */
	protected function cache_signals() {
		return PageCacheDetector::detect_current();
	}
}
