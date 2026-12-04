<?php
/**
 * Detects full-page cache and CDN signals without any outbound request.
 *
 * @package WakaLang
 */

namespace WakaLang\Diagnostics;

defined( 'ABSPATH' ) || exit;

/**
 * Collects page-cache / CDN signals for {@see Checks\RootRedirectCacheCheck}.
 *
 * Only local facts are read: constants, the active plugin list, loaded
 * classes/functions, and headers already present on the current request
 * (including response cache markers exposed as `$_SERVER` keys). Nothing is
 * fetched.
 */
class PageCacheDetector {

	/**
	 * Cache plugins by main file, mapped to a label.
	 *
	 * @var array<string,string>
	 */
	const PLUGINS = array(
		'wp-rocket/wp-rocket.php'             => 'WP Rocket',
		'litespeed-cache/litespeed-cache.php' => 'LiteSpeed Cache',
		'w3-total-cache/w3-total-cache.php'   => 'W3 Total Cache',
		'wp-super-cache/wp-cache.php'         => 'WP Super Cache',
		'wp-fastest-cache/wpFastestCache.php' => 'WP Fastest Cache',
		'sg-cachepress/sg-cachepress.php'     => 'SiteGround Optimizer',
		'cloudflare/cloudflare.php'           => 'Cloudflare',
	);

	/**
	 * Host-level cache constants mapped to a label.
	 *
	 * @var array<string,string>
	 */
	const HOST_CONSTANTS = array(
		'WPE_APIKEY'           => 'WP Engine',
		'WPE_PLATFORM_NAME'    => 'WP Engine',
		'KINSTA_CACHE_ZONE'    => 'Kinsta',
		'PANTHEON_ENVIRONMENT' => 'Pantheon',
		'IS_PRESSABLE'         => 'Pressable',
	);

	/**
	 * Loaded plugin constants, including MU/network-loaded installations.
	 *
	 * @var array<string,string>
	 */
	const PLUGIN_CONSTANTS = array(
		'WP_ROCKET_VERSION'             => 'WP Rocket',
		'LSCWP_V'                       => 'LiteSpeed Cache',
		'W3TC_VERSION'                  => 'W3 Total Cache',
		'WPSC_VERSION_ID'               => 'WP Super Cache',
		'WPFC_WP_CONTENT_DIR'           => 'WP Fastest Cache',
		'CLOUDFLARE_PLUGIN_DIR'         => 'Cloudflare',
		'SiteGround_Optimizer\\VERSION' => 'SiteGround Optimizer',
	);

	/**
	 * CDN request headers (`$_SERVER` keys) mapped to a label.
	 *
	 * @var array<string,string>
	 */
	const CDN_HEADERS = array(
		'HTTP_CF_RAY'              => 'Cloudflare',
		'HTTP_X_FASTLY_REQUEST_ID' => 'Fastly',
		'HTTP_FASTLY_CLIENT_IP'    => 'Fastly',
	);

	/**
	 * Response cache headers (`$_SERVER` keys) mapped to a fixed label.
	 *
	 * Values are never read; presence on the current request only.
	 *
	 * @var array<string,string>
	 */
	const RESPONSE_CACHE_HEADERS = array(
		'HTTP_CF_CACHE_STATUS'   => 'Cloudflare (cf-cache-status)',
		'HTTP_X_CACHE'           => 'Cache (x-cache)',
		'HTTP_X_LITESPEED_CACHE' => 'LiteSpeed Cache (x-litespeed-cache)',
		'HTTP_AGE'               => 'Cache (age)',
	);

	/**
	 * Detect signals from explicit inputs (pure; unit-testable).
	 *
	 * @param string[]            $constants      Names of presence markers; WP_CACHE only when truthy.
	 * @param string[]            $active_plugins Active plugin main files.
	 * @param array<string,mixed> $server         Request server variables.
	 * @return string[] Unique, human-readable signal labels.
	 */
	public static function detect( array $constants, array $active_plugins, array $server ) {
		$signals = array();

		if ( in_array( 'WP_CACHE', $constants, true ) ) {
			$signals[] = 'WP_CACHE';
		}

		foreach ( self::PLUGINS as $file => $label ) {
			if ( in_array( $file, $active_plugins, true ) ) {
				$signals[] = $label;
			}
		}

		foreach ( array_merge( self::HOST_CONSTANTS, self::PLUGIN_CONSTANTS ) as $name => $label ) {
			if ( in_array( $name, $constants, true ) ) {
				$signals[] = $label;
			}
		}

		if ( self::server_key_present( $server, 'KINSTA_CACHE_ZONE' ) ) {
			$signals[] = 'Kinsta';
		}

		foreach ( self::CDN_HEADERS as $key => $label ) {
			if ( self::server_key_present( $server, $key ) ) {
				$signals[] = $label . ' (CDN)';
			}
		}

		foreach ( self::RESPONSE_CACHE_HEADERS as $key => $label ) {
			if ( self::server_key_present( $server, $key ) ) {
				$signals[] = $label;
			}
		}

		return array_values( array_unique( $signals ) );
	}

	/**
	 * Whether a server variable is set to a non-empty value.
	 *
	 * @param array<string,mixed> $server Server variables.
	 * @param string              $key    Key to inspect.
	 * @return bool
	 */
	private static function server_key_present( array $server, $key ) {
		if ( ! isset( $server[ $key ] ) ) {
			return false;
		}

		$value = $server[ $key ];
		if ( is_string( $value ) ) {
			return '' !== $value;
		}

		return ! empty( $value );
	}

	/**
	 * Detect signals for the running site.
	 *
	 * @return string[]
	 */
	public static function detect_current() {
		$constants = array();
		if ( defined( 'WP_CACHE' ) && WP_CACHE ) {
			$constants[] = 'WP_CACHE';
		}
		foreach ( array_merge( array_keys( self::HOST_CONSTANTS ), array_keys( self::PLUGIN_CONSTANTS ) ) as $name ) {
			if ( defined( $name ) ) {
				$constants[] = $name;
			}
		}

		$plugins = (array) get_option( 'active_plugins', array() );

		$signals = self::detect( $constants, array_map( 'strval', $plugins ), $_SERVER ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- presence checks only, values are never output.
		if ( class_exists( 'WpeCommon', false ) && function_exists( 'wpe_param' ) ) {
			$signals[] = 'WP Engine';
		}
		if ( class_exists( 'WpFastestCache', false ) ) {
			$signals[] = 'WP Fastest Cache';
		}

		return array_values( array_unique( $signals ) );
	}
}
