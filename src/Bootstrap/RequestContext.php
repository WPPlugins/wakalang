<?php
/**
 * Request-type detection shared by the boot registrars.
 *
 * @package WakaLang
 */

namespace WakaLang\Bootstrap;

defined( 'ABSPATH' ) || exit;

/**
 * The single place that decides which registrars a request needs.
 *
 * {@see \WakaLang\Frontend\FrontRequestGuard} applies the very same conditions
 * at filter time; Issue #721 lifts them to generation time so front-only
 * services are constructed only on a genuine front-end page render.
 */
final class RequestContext {

	/**
	 * Whether the current request renders the front end for a visitor.
	 *
	 * @return bool
	 */
	public static function is_front_request() {
		return ! self::is_admin_request() && ! self::is_ajax_request() && ! self::is_cron_request() && ! self::is_json_request();
	}

	/**
	 * Whether the current request serves the WordPress admin.
	 *
	 * @return bool
	 */
	public static function is_admin_request() {
		return (bool) is_admin();
	}

	/**
	 * Whether the current request is an admin-ajax / front-end AJAX call.
	 *
	 * @return bool
	 */
	public static function is_ajax_request() {
		return (bool) wp_doing_ajax();
	}

	/**
	 * Whether the current request is a WP-Cron spawn.
	 *
	 * @return bool
	 */
	public static function is_cron_request() {
		return (bool) wp_doing_cron();
	}

	/**
	 * Whether the current request is a JSON/REST API call.
	 *
	 * @return bool
	 */
	public static function is_json_request() {
		return (bool) wp_is_json_request();
	}

	/**
	 * Whether the current request runs inside WP-CLI.
	 *
	 * @return bool
	 */
	public static function is_cli_request() {
		return defined( 'WP_CLI' ) && constant( 'WP_CLI' );
	}

	/**
	 * Whether an agent surface (abilities / MCP / CLI) can consume the request.
	 *
	 * The abilities providers build lazily on the `wp_abilities_api_init` hook,
	 * which only fires when the abilities registry is first requested — but
	 * gate the construction anyway so an eager registry consumer on a plain
	 * front-end render never drags in the diagnostics/migration cluster.
	 *
	 * @return bool
	 */
	public static function is_agent_surface_request() {
		return self::is_admin_request()
			|| self::is_ajax_request()
			|| self::is_json_request()
			|| self::is_cron_request()
			|| self::is_cli_request();
	}
}
