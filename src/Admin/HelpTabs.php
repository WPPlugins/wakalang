<?php
/**
 * Shared WordPress admin help tabs for WakaLang screens.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Adds short, standard WordPress help tabs to WakaLang admin screens.
 */
class HelpTabs {

	/**
	 * Register help tabs for a page hook returned by add_*_page().
	 *
	 * @param string|false $hook_suffix Admin page hook suffix.
	 * @return void
	 */
	public function register( $hook_suffix ) {
		if ( ! is_string( $hook_suffix ) || '' === $hook_suffix ) {
			return;
		}

		add_action( 'load-' . $hook_suffix, array( $this, 'add' ) );
	}

	/**
	 * Add the help tabs to the current screen.
	 *
	 * @return void
	 */
	public function add() {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return;
		}

		$screen = get_current_screen();
		if ( ! is_object( $screen ) ) {
			return;
		}

		foreach ( $this->tabs() as $tab ) {
			$screen->add_help_tab( $tab );
		}
	}

	/**
	 * Help tab definitions.
	 *
	 * @return array<int,array{id:string,title:string,content:string}>
	 */
	private function tabs() {
		return array(
			array(
				'id'      => 'wakalang-overview',
				'title'   => __( 'Overview', 'wakalang' ),
				'content' => '<p>' . esc_html__( 'WakaLang keeps each visitor in the language shown by the URL prefix and provides manual multilingual tools inside WordPress.', 'wakalang' ) . '</p>',
			),
			array(
				'id'      => 'wakalang-getting-started',
				'title'   => __( 'Getting Started', 'wakalang' ),
				'content' => '<p>' . esc_html__( 'Start by adding languages, setting the default language, choosing switcher placement, and linking translated posts or terms.', 'wakalang' ) . '</p>',
			),
			array(
				'id'      => 'wakalang-troubleshooting',
				'title'   => __( 'Troubleshooting', 'wakalang' ),
				'content' => '<p>' . esc_html__( 'If changes do not appear, flush rewrite rules, clear caches, confirm the URL prefix, and check whether the theme or another plugin is changing links.', 'wakalang' ) . '</p>',
			),
			array(
				'id'      => 'wakalang-support',
				'title'   => __( 'Support', 'wakalang' ),
				'content' => '<p>' . esc_html__( 'Use the Guide screen for full instructions. Free support belongs in the WordPress.org forum; Pro, billing, license, and account questions use the Pro support route shown in the plugin.', 'wakalang' ) . '</p>',
			),
		);
	}
}
