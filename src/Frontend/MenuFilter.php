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
			if ( is_object( $item ) && isset( $item->url ) && is_string( $item->url ) && '' !== $item->url ) {
				$item->url = $this->localize_item( $item, $code );
			}
		}

		return $items;
	}

	/**
	 * Localize one menu item's URL, preferring its known linked object over a
	 * permalink reverse lookup when the item carries one (Issue #431).
	 *
	 * A `post_type` item's `object_id` is a real post id, so `localize_post()`
	 * resolves it directly. A `taxonomy` item's `object_id` is a term id in a
	 * separate namespace — passing it to `localize_post()` would resolve it
	 * against the wrong object type — so it is looked up via `get_term()`
	 * (already warm from WordPress' own `wp_setup_nav_menu_item()`, which calls
	 * both `get_term_link()` and `get_term()` while building the item) and
	 * localized via `localize_term()` instead. Any other item type (custom
	 * link, post type archive, an item with no recognized object) has no known
	 * object to resolve against and keeps the general prefix + reverse-lookup
	 * path.
	 *
	 * @param object $item Menu item object.
	 * @param string $code Target language code.
	 * @return string
	 */
	private function localize_item( $item, $code ) {
		$type      = isset( $item->type ) ? (string) $item->type : '';
		$object_id = isset( $item->object_id ) ? (int) $item->object_id : 0;

		if ( 'post_type' === $type && $object_id > 0 ) {
			return $this->localizer->localize_post( $item->url, $code, $object_id );
		}

		if ( 'taxonomy' === $type && $object_id > 0 ) {
			$taxonomy = isset( $item->object ) ? (string) $item->object : '';
			$term     = '' !== $taxonomy ? get_term( $object_id, $taxonomy ) : null;

			if ( is_object( $term ) && ! is_wp_error( $term ) ) {
				return $this->localizer->localize_term( $item->url, $code, $term, $taxonomy );
			}
		}

		return $this->localizer->localize( $item->url, $code );
	}
}
