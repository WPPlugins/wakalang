<?php
/**
 * Check: search-engine visibility vs published translations.
 *
 * @package WakaLang
 */

namespace WakaLang\Diagnostics\Checks;

use WakaLang\Diagnostics\AbstractCheck;
use WakaLang\Diagnostics\Finding;

defined( 'ABSPATH' ) || exit;

/**
 * "noindex / robotsと公開翻訳の矛盾" (issue #286).
 *
 * When "Discourage search engines" (Settings → Reading, `blog_public = 0`) is on,
 * WordPress emits a site-wide `noindex`, so every published translation is kept
 * out of search — which defeats the point of a multilingual site. Bounded: one
 * option read.
 */
class SearchVisibilityCheck extends AbstractCheck {

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function id() {
		return 'search_visibility';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label() {
		return __( 'Search engine visibility', 'wakalang' );
	}

	/**
	 * Run the check.
	 *
	 * @return Finding[]
	 */
	public function run() {
		if ( '0' === (string) get_option( 'blog_public', '1' ) ) {
			return array(
				$this->recommended(
					'discouraged',
					__( 'Search engines are discouraged', 'wakalang' ),
					__( 'Reading settings discourage search engines, so WordPress adds a site-wide noindex. Published translations will not be indexed in any language.', 'wakalang' ),
					array(
						'type'  => 'setting',
						'value' => 'blog_public',
					),
					array(
						'label' => __( 'Open Reading Settings', 'wakalang' ),
						'url'   => admin_url( 'options-reading.php' ),
					)
				),
			);
		}

		return array(
			$this->good(
				'indexable',
				__( 'The site is visible to search engines', 'wakalang' ),
				__( 'No site-wide noindex is set, so published translations can be indexed.', 'wakalang' )
			),
		);
	}
}
