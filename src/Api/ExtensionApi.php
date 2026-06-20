<?php
/**
 * Stable extension surface for add-ons (e.g. WakaLang Pro).
 *
 * @package WakaLang
 */

namespace WakaLang\Api;

defined( 'ABSPATH' ) || exit;

/**
 * The single, version-advertised entry point add-ons bind to.
 *
 * Add-ons must depend only on this surface (the `wakalang_loaded` action and
 * the addon registry filter) — never on WakaLang internals.
 */
class ExtensionApi {

	/**
	 * Wire the extension hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'plugins_loaded', array( $this, 'fire_loaded' ), 10 );
	}

	/**
	 * Announce that WakaLang (free) is loaded and ready for add-ons.
	 *
	 * @return void
	 */
	public function fire_loaded() {
		/**
		 * Fires once WakaLang has loaded. Add-ons (e.g. WakaLang Pro) initialise here.
		 *
		 * @since 0.1.0
		 *
		 * @param string $version WakaLang version.
		 */
		do_action( 'wakalang_loaded', WAKALANG_VERSION );
	}

	/**
	 * The registered add-ons.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function registered_addons() {
		/**
		 * Filter the registry of active WakaLang add-ons.
		 *
		 * @since 0.1.0
		 *
		 * @param array<string,array<string,mixed>> $addons Keyed by add-on slug.
		 */
		return (array) apply_filters( 'wakalang_registered_addons', array() );
	}

	/**
	 * Whether a given add-on is registered.
	 *
	 * @param string $addon_id Add-on slug.
	 * @return bool
	 */
	public function is_addon_registered( $addon_id ) {
		$addons = $this->registered_addons();

		return isset( $addons[ $addon_id ] );
	}
}
