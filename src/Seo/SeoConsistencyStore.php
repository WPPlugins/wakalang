<?php
/**
 * Cache of the last observed multilingual SEO consistency findings.
 *
 * @package WakaLang
 */

namespace WakaLang\Seo;

defined( 'ABSPATH' ) || exit;

/**
 * The read/write seam between the front-end {@see SeoConsistencyProbe} (which
 * observes each language's real SEO output) and the admin-side
 * {@see \WakaLang\Diagnostics\Checks\SeoConsistencyCheck} (which reports it),
 * for issue #289.
 *
 * State lives in a single **autoloaded** option keyed by language code, so the
 * front-end freshness check (run on every request via {@see self::page_is_fresh()})
 * reads it from the bulk `alloptions` load rather than issuing a per-request DB
 * query — the dominant recurring cost of the feature on sites without a
 * persistent object cache (PRODUCT_SPEC §14.4). The payload is small and bounded
 * (one entry per enabled language). The probe re-observes a language at most once
 * per {@see self::REFRESH_TTL}.
 */
class SeoConsistencyStore {

	const OPTION      = 'wakalang_seo_consistency';
	const REFRESH_TTL = 21600; // 6 hours — re-observe interval per language.

	/**
	 * The last observation, or null when nothing has been observed yet.
	 *
	 * @return array<string,mixed>|null
	 */
	public function cached() {
		$result = get_option( self::OPTION, null );

		return is_array( $result ) ? $result : null;
	}

	/**
	 * Whether a language was observed recently enough to skip re-observing.
	 *
	 * @param string $language Language code.
	 * @return bool
	 */
	public function page_is_fresh( $language ) {
		$result = $this->cached();
		if ( null === $result || empty( $result['pages'][ $language ]['observed_at'] ) ) {
			return false;
		}

		return ( time() - (int) $result['pages'][ $language ]['observed_at'] ) < self::REFRESH_TTL;
	}

	/**
	 * Record (replacing) one language's observation, merging with the others.
	 *
	 * @param string                          $language Language code.
	 * @param array<int,array<string,string>> $issues   Analyzer issues.
	 * @return void
	 */
	public function record( $language, array $issues ) {
		$result = $this->cached();
		if ( null === $result || empty( $result['pages'] ) || ! is_array( $result['pages'] ) ) {
			$result = array( 'pages' => array() );
		}

		$result['pages'][ $language ] = array(
			'observed_at' => time(),
			'issues'      => array_values( $issues ),
		);

		update_option( self::OPTION, $result, true );
	}
}
