<?php
/**
 * Finds a nav menu's translation in a language.
 *
 * @package WakaLang
 */

namespace WakaLang\Translation;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves a `nav_menu` term to its translation through its translation group.
 *
 * A WPML / Polylang migration imports per-language menus as `nav_menu` terms
 * linked in one group (W11). Menu sync reuses them, and the WPML widget
 * compatibility swaps a navigation menu widget to them (W20); both read the
 * group here so they can never disagree.
 */
class NavMenuTranslationResolver {

	/**
	 * Translation links.
	 *
	 * @var TranslationRepository
	 */
	private $translations;

	/**
	 * Constructor.
	 *
	 * @param TranslationRepository $translations Translation links.
	 */
	public function __construct( TranslationRepository $translations ) {
		$this->translations = $translations;
	}

	/**
	 * The menu linked to $menu_id as its translation in a language, or 0.
	 *
	 * Returns the group member for `$code` when it is a live nav menu other
	 * than `$menu_id` itself.
	 *
	 * @param int    $menu_id Menu (term) id.
	 * @param string $code    Language code.
	 * @return int
	 */
	public function translated_menu_id( $menu_id, $code ) {
		$menu_id = (int) $menu_id;
		if ( $menu_id <= 0 || '' === (string) $code ) {
			return 0;
		}

		$link = $this->translations->find_for_object( 'term', $menu_id );
		if ( null === $link ) {
			return 0;
		}

		$member = $this->translations->find_in_group_by_language( $link->group_id(), 'term', (string) $code );
		if ( null === $member ) {
			return 0;
		}

		$translated = (int) $member->object_id();
		if ( $translated <= 0 || $translated === $menu_id ) {
			return 0;
		}

		// wp_get_nav_menu_object() only resolves `nav_menu` terms, so a group
		// member of another taxonomy (or a deleted menu) never qualifies.
		return wp_get_nav_menu_object( $translated ) ? $translated : 0;
	}
}
