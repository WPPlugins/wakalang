<?php
/**
 * Check: root language negotiation vs full-page caching.
 *
 * @package WakaLang
 */

namespace WakaLang\Diagnostics\Checks;

use WakaLang\Diagnostics\AbstractCheck;
use WakaLang\Diagnostics\Finding;
use WakaLang\Infrastructure\Options;

defined( 'ABSPATH' ) || exit;

/**
 * "root redirectとcache-control / vary" (issue #286).
 *
 * When root language negotiation is on, `/` redirects by Accept-Language / cookie
 * and {@see \WakaLang\Frontend\RedirectController} sends `Vary: Accept-Language,
 * Cookie` with no-store. A full-page cache or CDN that ignores those headers can
 * pin the site root to one language for everyone. Bounded: reads the setting and
 * a couple of cache signals.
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
					__( 'The site root serves the default language without per-visitor negotiation, so it is safe to cache.', 'wakalang' )
				),
			);
		}

		if ( ! $this->full_page_cache_signal() ) {
			return array(
				$this->good(
					'negotiation_uncached',
					__( 'Root language negotiation is on', 'wakalang' ),
					__( 'The site root negotiates language and sends Vary/no-store headers. No full-page cache was detected.', 'wakalang' )
				),
			);
		}

		return array(
			$this->recommended(
				'negotiation_cached',
				__( 'Root negotiation may be cached', 'wakalang' ),
				__( 'The site root negotiates language per visitor, but a full-page cache appears active. Exclude the site root from full-page caching, or honour its Vary: Accept-Language, Cookie header, so visitors are not pinned to one language.', 'wakalang' ),
				array(
					'type'  => 'setting',
					'value' => 'detect_browser_language_on_root',
				),
				array(
					'label' => __( 'Open WakaLang Settings', 'wakalang' ),
					'url'   => admin_url( 'admin.php?page=wakalang-settings' ),
				)
			),
		);
	}

	/**
	 * Whether a full-page cache is likely active.
	 *
	 * Uses the `WP_CACHE` advanced-cache flag as the portable signal; object
	 * caches are not full-page caches, so they are not treated as a signal here.
	 *
	 * @return bool
	 */
	private function full_page_cache_signal() {
		return defined( 'WP_CACHE' ) && WP_CACHE;
	}
}
