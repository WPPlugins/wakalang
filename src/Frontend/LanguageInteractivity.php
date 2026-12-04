<?php
/**
 * Progressive language interaction runtime.
 *
 * @package WakaLang
 */

namespace WakaLang\Frontend;

defined( 'ABSPATH' ) || exit;

/** Shares one module and policy helper between switchers and suggestions. */
class LanguageInteractivity {
	const STORE         = 'wakalang/frontend';
	const HELPER_HANDLE = 'wakalang-language-preferences';
	const MODULE_HANDLE = 'wakalang-language-interactivity';

	/**
	 * Keep WordPress 6.4 on its classic controllers, including with Gutenberg.
	 *
	 * @return bool
	 */
	public static function available() {
		global $wp_version;
		return version_compare( (string) $wp_version, '6.5', '>=' )
			&& function_exists( 'wp_enqueue_script_module' )
			&& function_exists( 'wp_interactivity_config' );
	}

	/**
	 * Enqueue the same synchronous policy helper for either runtime.
	 *
	 * @return bool Whether the helper URL is usable.
	 */
	public static function enqueue_helper() {
		$url = plugins_url( 'assets/frontend/language-preferences.js', WAKALANG_PLUGIN_FILE );
		if ( '' === $url ) {
			return false;
		}
		wp_register_script(
			self::HELPER_HANDLE,
			$url,
			array(),
			WAKALANG_VERSION,
			true
		);
		wp_enqueue_script( self::HELPER_HANDLE );
		return true;
	}

	/**
	 * Merge page-invariant feature configuration without replacing other users.
	 *
	 * @param string              $feature Feature key.
	 * @param array<string,mixed> $data URL-invariant configuration.
	 * @param bool                $enqueue Whether this feature needs the browser runtime.
	 * @return void
	 */
	public static function configure( $feature, array $data, $enqueue = true ) {
		if ( ! self::available() ) {
			return;
		}
		// Core recursively merges config. Null explicitly clears a disabled feature.
		wp_interactivity_config( self::STORE, array( $feature => $data ? $data : null ) );
		if ( ! $enqueue || ! self::enqueue_helper() ) {
			return;
		}
		wp_enqueue_script_module(
			self::MODULE_HANDLE,
			plugins_url( 'assets/frontend/language-interactivity.js', WAKALANG_PLUGIN_FILE ),
			array( '@wordpress/interactivity' ),
			WAKALANG_VERSION
		);
	}

	/**
	 * Bind native navigation without changing hrefs or default activation.
	 *
	 * @return string
	 */
	public static function navigation_attributes() {
		return self::available() ? ' data-wp-interactive="wakalang/frontend" data-wp-on--click="actions.rememberLanguage"' : '';
	}

	/**
	 * Give each native dropdown a local open state.
	 *
	 * @return string
	 */
	public static function dropdown_attributes() {
		return self::available()
			? ' data-wp-context="{&quot;open&quot;:false}" data-wp-bind--open="context.open" data-wp-on--toggle="actions.syncOpen" data-wp-on-document--click="actions.closeOutside" data-wp-on-window--keydown="actions.closeOnEscape"'
			: '';
	}
}
