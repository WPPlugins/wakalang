<?php
/**
 * Cache of the last observed multilingual SEO consistency findings.
 *
 * @package WakaLang
 */

namespace WakaLang\Seo;

defined( 'ABSPATH' ) || exit;

/**
 * The read/write seam between {@see SeoConsistencyObserver} (which records each
 * language's real SEO output) and the admin-side
 * {@see \WakaLang\Diagnostics\Checks\SeoConsistencyCheck} (which reports it),
 * for issue #289.
 *
 * State lives in a single **non-autoloaded** option keyed by language code. It
 * was autoloaded while the front end checked freshness on every request; since
 * issue #436 moved both the freshness check and the write into the admin
 * (see {@see \WakaLang\Admin\SeoConsistencyScanController}), every reader is a
 * diagnostic screen, so paying for it in the bulk `alloptions` load of every
 * front-end request — and invalidating that cache site-wide on each write —
 * bought nothing (PRODUCT_SPEC §14.4). A language is re-observed at most once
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

		// Explicit `false`: WordPress writes the autoload flag alongside a changed
		// value, so an install that still carries the old autoloaded row is
		// migrated by the first observation recorded after the upgrade.
		update_option( self::OPTION, $result, false );
	}
}
