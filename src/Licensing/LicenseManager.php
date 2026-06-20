<?php
/**
 * Free-edition license manager stub.
 *
 * @package WakaLang
 */

namespace WakaLang\Licensing;

defined( 'ABSPATH' ) || exit;

/**
 * In WakaLang (free) there is no license. This stub always reports invalid and
 * makes no external calls, so feature gates degrade safely.
 *
 * Contract (see docs/FREE_PRO_BOUNDARY.md): the free stub never reports a valid
 * license — not even under WP_DEBUG. Any developer bypass belongs in WakaLang
 * Pro behind an explicit opt-in, never here.
 */
class LicenseManager {

	/**
	 * Singleton instance.
	 *
	 * @var self|null
	 */
	private static $instance = null;

	/**
	 * Singleton accessor.
	 *
	 * @return self
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Private constructor.
	 */
	private function __construct() {}

	/**
	 * Whether a valid license is present. Always false in the free edition.
	 *
	 * @return bool
	 */
	public function is_license_valid() {
		return false;
	}

	/**
	 * Activate a license key (unsupported in the free edition).
	 *
	 * @param string $license_key License key.
	 * @return \WP_Error
	 */
	public function activate_license( $license_key ) {
		unset( $license_key );

		return new \WP_Error(
			'wakalang_requires_pro',
			__( 'License activation requires WakaLang Pro.', 'wakalang' )
		);
	}

	/**
	 * Deactivate a license (unsupported in the free edition).
	 *
	 * @return \WP_Error
	 */
	public function deactivate_license() {
		return new \WP_Error(
			'wakalang_requires_pro',
			__( 'License management requires WakaLang Pro.', 'wakalang' )
		);
	}
}
