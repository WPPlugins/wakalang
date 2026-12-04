<?php
/**
 * Version-gated block attribute support for the WakaLang bindings sources.
 *
 * @package WakaLang
 */

namespace WakaLang\Blocks;

defined( 'ABSPATH' ) || exit;

/**
 * Asks core which extra block attributes accept bindings on this install.
 *
 * Core's supported-attribute table grows per release (Navigation Link /
 * Submenu `url` in 6.9, List Item `content` in 7.1). An attribute that core
 * does not process is never offered, so a saved binding cannot silently do
 * nothing after a downgrade.
 */
class BindingSupport {

	/**
	 * Whether core processes bindings for this block attribute (WP 6.9+ API).
	 *
	 * @param string $block_name Block type name.
	 * @param string $attribute  Attribute name.
	 * @return bool
	 */
	public static function core_supports( $block_name, $attribute ) {
		if ( ! function_exists( 'get_block_bindings_supported_attributes' ) ) {
			return false;
		}

		return in_array( $attribute, (array) get_block_bindings_supported_attributes( $block_name ), true );
	}
}
