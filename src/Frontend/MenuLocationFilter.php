<?php
/**
 * Swaps the nav menu shown at each theme location to the current language's menu.
 *
 * @package WakaLang
 */

namespace WakaLang\Frontend;

use WakaLang\Infrastructure\MenuLocations;
use WakaLang\Infrastructure\Options;
use WakaLang\Language\LanguageContext;
use WakaLang\Language\LanguageRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Filters `theme_mod_nav_menu_locations` so that, on a non-default-language
 * request, each theme menu location resolves to the menu the administrator
 * assigned for that language (Issue #185). Because `wp_nav_menu( ['theme_location'
 * => …] )` reads the assignment through this filter, the right menu — with its own
 * labels, items and order — renders per language. Item URLs are still localized by
 * {@see MenuFilter} (priority 10 on `wp_nav_menu_objects`); this runs at priority
 * 20 so the menu is chosen before its links are localized.
 *
 * The default language keeps the theme's own native assignment; nothing is stored
 * or swapped for it.
 */
class MenuLocationFilter {

	use FrontRequestGuard;

	/**
	 * Current-language context.
	 *
	 * @var LanguageContext
	 */
	private $context;

	/**
	 * Language registry (for the default-code check and enabled-state guard).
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
	 * Options gateway (for the feature toggle).
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Constructor.
	 *
	 * @param LanguageContext    $context        Current-language context.
	 * @param LanguageRepository $repository     Language registry.
	 * @param MenuLocations      $menu_locations Assignment store.
	 * @param Options            $options        Options gateway.
	 */
	public function __construct( LanguageContext $context, LanguageRepository $repository, MenuLocations $menu_locations, Options $options ) {
		$this->context        = $context;
		$this->repository     = $repository;
		$this->menu_locations = $menu_locations;
		$this->options        = $options;
	}

	/**
	 * Register the location filter (front-end requests only).
	 *
	 * @return void
	 */
	public function register() {
		if ( ! $this->is_front_request() ) {
			return;
		}

		add_filter( 'theme_mod_nav_menu_locations', array( $this, 'filter' ), 20, 1 );
	}

	/**
	 * Override per-location menu assignments for the current language.
	 *
	 * @param mixed $locations Map of location => menu (term) id, or non-array.
	 * @return mixed The same map with current-language overrides applied.
	 */
	public function filter( $locations ) {
		if ( ! is_array( $locations ) ) {
			return $locations;
		}

		$settings = $this->options->get_settings();
		if ( empty( $settings['menu_assignment_enabled'] ) ) {
			return $locations;
		}

		$code = $this->context->get_current_language();

		// Re-check the language is enabled and non-default at read time: a language
		// disabled or removed after an assignment was saved leaves an inert entry,
		// which this guard ignores rather than acting on stale data.
		$language = $this->repository->get( $code );
		if ( null === $language || ! $language->is_enabled() || $language->is_default() ) {
			return $locations;
		}

		foreach ( $locations as $location => $menu_id ) {
			$assigned = $this->menu_locations->get( (string) $location, $code );

			if ( null !== $assigned ) {
				$locations[ $location ] = $assigned;
			}
		}

		return $locations;
	}
}
