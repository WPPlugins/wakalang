<?php
/**
 * Discoverability notice on the Appearance → Menus screen.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

use WakaLang\Infrastructure\MenuLocations;
use WakaLang\Language\LanguageRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Points administrators from the native nav-menus screen to WakaLang's
 * per-language menu assignment.
 *
 * The per-language menu UI lives on the WakaLang settings screen (it is
 * theme-agnostic and so cannot be soldered into the core Menus screen, which
 * does not even exist on pure block themes). This thin info notice closes the
 * discoverability gap: it appears only on the classic Menus screen, only while
 * the feature is actually usable and unconfigured, and it links straight to the
 * assignment section. It disappears once at least one assignment is saved, so it
 * never becomes a permanent nag.
 */
class MenuAssignmentNotice {

	/**
	 * Per-user dismissal key (issue #444).
	 */
	const NOTICE_KEY = 'menu_assignment';

	/**
	 * Language registry (used to detect a multilingual site).
	 *
	 * @var LanguageRepository
	 */
	private $repository;

	/**
	 * Per-language menu-location assignment store.
	 *
	 * @var MenuLocations
	 */
	private $menu_locations;

	/**
	 * Per-user notice dismissal.
	 *
	 * @var NoticeDismissal
	 */
	private $dismissal;

	/**
	 * Constructor.
	 *
	 * @param LanguageRepository $repository     Language registry.
	 * @param MenuLocations      $menu_locations Menu-location assignment store.
	 * @param NoticeDismissal    $dismissal      Per-user notice dismissal, or null for a new instance.
	 */
	public function __construct( LanguageRepository $repository, MenuLocations $menu_locations, ?NoticeDismissal $dismissal = null ) {
		$this->repository     = $repository;
		$this->menu_locations = $menu_locations;
		$this->dismissal      = null !== $dismissal ? $dismissal : new NoticeDismissal();
	}

	/**
	 * Hook into the admin.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_notices', array( $this, 'render' ) );
	}

	/**
	 * Output the notice when every display gate is satisfied.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! $this->should_show() ) {
			return;
		}

		$url = SettingsPage::menu_assignment_url();

		printf(
			'<div class="notice notice-info is-dismissible" %1$s><p>%2$s <a href="%3$s">%4$s</a></p></div>',
			$this->dismissal->data_attributes( self::NOTICE_KEY ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- data_attributes() returns pre-escaped HTML.
			esc_html__( 'Want a different navigation menu per language? Assign one in', 'wakalang' ),
			esc_url( $url ),
			esc_html__( 'WakaLang → Settings → Navigation menus', 'wakalang' )
		);
	}

	/**
	 * Whether the discoverability notice should appear on the current request.
	 *
	 * Gates are ordered cheapest-first so unrelated admin requests bail before
	 * touching the language registry or the assignment option.
	 *
	 * @return bool
	 */
	public function should_show() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return false;
		}

		if ( ! $this->is_nav_menus_screen() ) {
			return false;
		}

		// Themes that register no menu locations (e.g. pure block themes) cannot
		// use the location-based assignment, so the notice would be misleading.
		if ( empty( get_registered_nav_menus() ) ) {
			return false;
		}

		if ( ! $this->has_non_default_language() ) {
			return false;
		}

		if ( $this->dismissal->is_dismissed( self::NOTICE_KEY ) ) {
			return false;
		}

		// Already configured: hide the hint so it never becomes a permanent nag.
		return empty( $this->menu_locations->get_all() );
	}

	/**
	 * Whether the current admin screen is Appearance → Menus.
	 *
	 * @return bool
	 */
	private function is_nav_menus_screen() {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return false;
		}

		$screen = get_current_screen();

		return null !== $screen && 'nav-menus' === $screen->id;
	}

	/**
	 * Whether at least one enabled language is not the default.
	 *
	 * On a single-language site the per-language menu assignment is meaningless,
	 * so the notice is suppressed. Disabled languages are excluded because
	 * {@see LanguageRepository::enabled()} only returns enabled ones.
	 *
	 * @return bool
	 */
	private function has_non_default_language() {
		foreach ( $this->repository->enabled() as $language ) {
			if ( ! $language->is_default() ) {
				return true;
			}
		}

		return false;
	}
}
