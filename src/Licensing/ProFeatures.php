<?php
/**
 * Registry of premium feature flags.
 *
 * @package WakaLang
 */

namespace WakaLang\Licensing;

defined( 'ABSPATH' ) || exit;

/**
 * Empty in the free edition. WakaLang Pro registers feature ids here; a feature
 * is only enabled when a valid license is present.
 */
class ProFeatures {

	/**
	 * Singleton instance.
	 *
	 * @var self|null
	 */
	private static $instance = null;

	/**
	 * Registered feature ids.
	 *
	 * @var array<string,bool>
	 */
	private $features = array();

	/**
	 * Singleton accessor (lazy — avoids boot overhead on free-only sites).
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
	 * Register a premium feature id.
	 *
	 * @param string $feature_id Feature id.
	 * @return void
	 */
	public function register_feature( $feature_id ) {
		$this->features[ (string) $feature_id ] = true;
	}

	/**
	 * Whether a feature is registered and licensed.
	 *
	 * @param string $feature_id Feature id.
	 * @return bool
	 */
	public function is_enabled( $feature_id ) {
		return isset( $this->features[ $feature_id ] ) && LicenseManager::instance()->is_license_valid();
	}

	/**
	 * The list of currently enabled (licensed) feature ids.
	 *
	 * @return string[]
	 */
	public function get_enabled_features() {
		if ( ! LicenseManager::instance()->is_license_valid() ) {
			return array();
		}

		return array_keys( $this->features );
	}
}
