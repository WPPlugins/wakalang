<?php
/**
 * WPML's global `icl_object_id()`, defined by the WPML compatibility layer (W16).
 *
 * Loaded only by {@see \WakaLang\Integrations\WpmlCompatLayer::register()},
 * when WPML is inactive and no other plugin defined the function.
 *
 * @package WakaLang
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'icl_object_id' ) ) {
	/**
	 * The translation of a post or term in a language (WPML's legacy API).
	 *
	 * @param int         $element_id                 Post or term id.
	 * @param string      $element_type               Post type or taxonomy.
	 * @param bool        $return_original_if_missing Return $element_id when there is no translation.
	 * @param string|null $language_code              Target language (null: the current one).
	 * @return int|null
	 */
	function icl_object_id( $element_id, $element_type = 'post', $return_original_if_missing = false, $language_code = null ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WPML's public function, provided on purpose for migrated site code (W16).
		$layer = \WakaLang\Integrations\WpmlCompatLayer::active();

		if ( null === $layer ) {
			return $return_original_if_missing ? (int) $element_id : null;
		}

		return $layer->object_id( $element_id, $element_type, $return_original_if_missing, $language_code );
	}
}
