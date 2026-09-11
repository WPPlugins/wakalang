<?php
/**
 * Shared WordPress admin help tabs for WakaLang screens.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

use WakaLang\Admin\Hub\HubController;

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

		foreach ( $this->tabs( $screen ) as $tab ) {
			$screen->add_help_tab( $tab );
		}
	}

	/**
	 * Help tab definitions, including one screen-specific tab when applicable.
	 *
	 * @param object $screen Current admin screen.
	 * @return array<int,array{id:string,title:string,content:string}>
	 */
	private function tabs( $screen ) {
		$tabs = array(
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

		$specific = $this->screen_specific_tab( isset( $screen->id ) ? (string) $screen->id : '' );
		if ( null !== $specific ) {
			$tabs[] = $specific;
		}

		return $tabs;
	}

	/**
	 * One operational help tab tailored to the current WakaLang admin screen.
	 *
	 * @param string $screen_id {@see WP_Screen::$id} (tests often use the page slug directly).
	 * @return array{id:string,title:string,content:string}|null
	 */
	private function screen_specific_tab( $screen_id ) {
		$map = array(
			LanguagesPage::MENU_SLUG => array(
				'id'      => 'wakalang-help-languages',
				'title'   => __( 'This screen', 'wakalang' ),
				'content' => '<p>' . esc_html__( 'Add enabled languages, set the default, and reorder how they appear in the switcher. URL prefixes and locale codes are fixed after a language is created — remove and re-add to change them.', 'wakalang' ) . '</p>',
			),
			HubController::PAGE_SLUG => array(
				'id'      => 'wakalang-help-translation-hub',
				'title'   => __( 'This screen', 'wakalang' ),
				'content' => '<p>' . esc_html__( 'Filter content by type, language, status, or date, then create missing translations in bulk or open a row to edit. Filter URLs are shareable; use Screen Options to change how many rows appear per page.', 'wakalang' ) . '</p>',
			),
			ToolsPage::PAGE_SLUG     => array(
				'id'      => 'wakalang-help-tools',
				'title'   => __( 'This screen', 'wakalang' ),
				'content' => '<p>' . esc_html__( 'Run maintenance tasks: assign a default language to unlabeled content, review translation coverage, migrate from another plugin, and manage string translations or translation relationships.', 'wakalang' ) . '</p>',
			),
			SettingsPage::PAGE_SLUG  => array(
				'id'      => 'wakalang-help-settings',
				'title'   => __( 'This screen', 'wakalang' ),
				'content' => '<p>' . esc_html__( 'Configure URL routing, the language switcher, query filtering, and integration options. Changes here affect every language — save each tab before switching away.', 'wakalang' ) . '</p>',
			),
		);

		if ( isset( $map[ $screen_id ] ) ) {
			return $map[ $screen_id ];
		}

		foreach ( $map as $slug => $tab ) {
			if ( LanguagesPage::MENU_SLUG === $slug ) {
				if ( in_array( $screen_id, array( LanguagesPage::MENU_SLUG, 'toplevel_page_' . LanguagesPage::MENU_SLUG ), true ) ) {
					return $tab;
				}
				continue;
			}

			$suffix = '_page_' . $slug;
			if ( false !== strpos( $screen_id, $suffix ) && substr( $screen_id, -strlen( $slug ) ) === $slug ) {
				return $tab;
			}
		}

		return null;
	}
}
