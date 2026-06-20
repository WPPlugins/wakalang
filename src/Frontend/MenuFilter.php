<?php
/**
 * Keeps nav-menu item URLs on the current language.
 *
 * @package WakaLang
 */

namespace WakaLang\Frontend;

use WakaLang\Language\LanguageContext;
use WakaLang\Routing\LinkLocalizer;

defined( 'ABSPATH' ) || exit;

/**
 * Filters `wp_nav_menu_objects` so each menu item URL carries the current
 * language prefix. Rewriting $item->url here is reflected in the rendered href,
 * so the separate `nav_menu_link_attributes` filter is not needed. The exclusion
 * policy (external links, custom-link mailto:, …) lives in LinkLocalizer.
 */
class MenuFilter {

	use FrontRequestGuard;

	/**
	 * URL localizer (prefix + exclusion policy).
	 *
	 * @var LinkLocalizer
	 */
	private $localizer;

	/**
	 * Current-language context.
	 *
	 * @var LanguageContext
	 */
	private $context;

	/**
	 * Constructor.
	 *
	 * @param LinkLocalizer   $localizer URL localizer.
	 * @param LanguageContext $context   Current-language context.
	 */
	public function __construct( LinkLocalizer $localizer, LanguageContext $context ) {
		$this->localizer = $localizer;
		$this->context   = $context;
	}

	/**
	 * Register the menu filter (front-end requests only).
	 *
	 * @return void
	 */
	public function register() {
		if ( ! $this->is_front_request() ) {
			return;
		}

		add_filter( 'wp_nav_menu_objects', array( $this, 'filter' ), 10, 1 );
	}

	/**
	 * Localize each menu item URL to the current language.
	 *
	 * @param mixed $items Menu item objects (array of stdClass in WordPress).
	 * @return mixed The same items with localized URLs.
	 */
	public function filter( $items ) {
		$code = $this->context->get_current_language();

		foreach ( (array) $items as $item ) {
			if ( is_object( $item ) && isset( $item->url ) && is_string( $item->url ) ) {
				$item->url = $this->localizer->localize( $item->url, $code );
			}
		}

		return $items;
	}
}
