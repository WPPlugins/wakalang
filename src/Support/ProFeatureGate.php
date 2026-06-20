<?php
/**
 * Trait for branching on Pro state without referencing Pro code.
 *
 * @package WakaLang
 */

namespace WakaLang\Support;

use WakaLang\Licensing\ProFeatures;

defined( 'ABSPATH' ) || exit;

/**
 * Lets free code branch on Pro/licensed state through the public hook surface
 * only. In the free edition every gate is closed and no locked UI is rendered.
 */
trait ProFeatureGate {

	/**
	 * Whether WakaLang Pro is active.
	 *
	 * @return bool
	 */
	protected function is_pro() {
		return (bool) apply_filters( 'wakalang_is_pro_active', false );
	}

	/**
	 * Whether a premium feature is enabled (registered and licensed).
	 *
	 * @param string $feature_id Feature id.
	 * @return bool
	 */
	protected function is_feature_enabled( $feature_id ) {
		return ProFeatures::instance()->is_enabled( $feature_id );
	}

	/**
	 * Run the Pro callback when Pro is active, otherwise the free fallback.
	 *
	 * @param callable      $pro_callback  Runs when Pro is active.
	 * @param callable|null $free_callback Runs otherwise.
	 * @return mixed
	 */
	protected function execute_if_pro( callable $pro_callback, $free_callback = null ) {
		if ( $this->is_pro() ) {
			return call_user_func( $pro_callback );
		}

		return is_callable( $free_callback ) ? call_user_func( $free_callback ) : null;
	}

	/**
	 * Render an upgrade prompt.
	 *
	 * WakaLang (free) renders NO locked or upsell UI, so this is a no-op. The
	 * signature is kept for API stability; only Pro-aware contexts may override.
	 *
	 * @param string $feature Feature name.
	 * @param string $message Prompt message.
	 * @return string Always an empty string in the free edition.
	 */
	protected function render_upgrade_prompt( $feature = '', $message = '' ) {
		unset( $feature, $message );

		return '';
	}
}
