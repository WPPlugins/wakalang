<?php
/**
 * Restricts link rewriting to genuine front-end page requests.
 *
 * @package WakaLang
 */

namespace WakaLang\Frontend;

defined( 'ABSPATH' ) || exit;

/**
 * Shared by LinkFilter, MenuFilter, BlockLinkFilter and HomeUrlFilter. The
 * permalink / nav / render_block / home_url filters fire in many
 * contexts (admin list tables, the block editor's REST calls, AJAX, cron); only
 * a real front-end render should carry the language prefix, otherwise the editor
 * would receive prefixed permalinks and admin screens would show altered links.
 */
trait FrontRequestGuard {

	/**
	 * Whether the current request renders the front end for a visitor.
	 *
	 * @return bool
	 */
	private function is_front_request() {
		return ! is_admin()
			&& ! wp_doing_ajax()
			&& ! wp_doing_cron()
			&& ! wp_is_json_request();
	}
}
