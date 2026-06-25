<?php
/**
 * Per-language nav-menu assignments by theme menu location.
 *
 * @package WakaLang
 */

namespace WakaLang\Infrastructure;

defined( 'ABSPATH' ) || exit;

/**
 * Stores which nav menu each theme location should show per language, in the
 * autoloaded `wakalang_menu_locations` option (Issue #185).
 *
 * The shape is `['<location>' => ['<lang>' => <menu_id:int>]]`. Note the axis
 * order is **location-first**, the mirror image of {@see StringTranslations}
 * (which is language-first): the admin table renders one row per registered menu
 * location and one column per language, so location-first keeps the storage in
 * step with how the UI iterates it. The default language is never stored — it
 * keeps the theme's own native assignment ({@see \WakaLang\Frontend\MenuLocationFilter}).
 *
 * Autoloaded because {@see \WakaLang\Frontend\MenuLocationFilter} reads it on
 * (almost) every front-end request via the `theme_mod_nav_menu_locations` filter.
 */
class MenuLocations {

	const OPTION = 'wakalang_menu_locations';

	/**
	 * Read the raw (already-sanitised on write) assignment map.
	 *
	 * @return array<string,array<string,int>>
	 */
	public function get_all() {
		$saved = get_option( self::OPTION, array() );

		return is_array( $saved ) ? $saved : array();
	}

	/**
	 * Resolve the menu assigned to a location for a language, or null when absent.
	 *
	 * @param string $location Theme nav menu location.
	 * @param string $code     Target language code.
	 * @return int|null Positive menu id, or null when nothing is assigned.
	 */
	public function get( $location, $code ) {
		$all = $this->get_all();

		if ( isset( $all[ $location ][ $code ] ) && $all[ $location ][ $code ] > 0 ) {
			return (int) $all[ $location ][ $code ];
		}

		return null;
	}

	/**
	 * Sanitise an untrusted assignment map.
	 *
	 * Keeps only registered locations and allowed languages, casts each menu id
	 * with absint, drops zero / non-existent menus (verified with
	 * wp_get_nav_menu_object), and drops any location left empty. Operates purely
	 * on the passed-in value — it does not read the stored option, and it does not
	 * check the language enabled-state (that is re-checked at read time in
	 * {@see \WakaLang\Frontend\MenuLocationFilter} so a later-disabled language
	 * becomes inert rather than an error). Persistence is the caller's concern;
	 * the admin registers this as a Settings API `sanitize_callback`.
	 *
	 * @param array<string,mixed> $raw               Untrusted assignment map.
	 * @param array<int,string>   $allowed_locations Registered nav menu location names.
	 * @param array<int,string>   $allowed_codes     Language codes that may be stored.
	 * @return array<string,array<string,int>>
	 */
	public function sanitize( array $raw, array $allowed_locations, array $allowed_codes ) {
		$locations = array_fill_keys( array_map( 'strval', $allowed_locations ), true );

		$codes = array();
		foreach ( $allowed_codes as $code ) {
			$codes[ sanitize_key( $code ) ] = true;
		}

		$clean = array();

		foreach ( $raw as $location => $by_language ) {
			$location = (string) $location;

			if ( ! isset( $locations[ $location ] ) || ! is_array( $by_language ) ) {
				continue;
			}

			$entry = array();

			foreach ( $by_language as $code => $menu_id ) {
				$code    = sanitize_key( $code );
				$menu_id = absint( $menu_id );

				if ( '' === $code || ! isset( $codes[ $code ] ) || 0 === $menu_id ) {
					continue;
				}

				// Drop assignments to menus that no longer exist so the option
				// never points at a deleted term.
				if ( ! wp_get_nav_menu_object( $menu_id ) ) {
					continue;
				}

				$entry[ $code ] = $menu_id;
			}

			if ( ! empty( $entry ) ) {
				$clean[ $location ] = $entry;
			}
		}

		return $clean;
	}

	/**
	 * Remove every reference to a deleted menu from the stored map.
	 *
	 * Called from the `wp_delete_nav_menu` hook so the option never points at a
	 * term that no longer exists. Persists only when something actually changed.
	 *
	 * @param int $menu_id The deleted nav menu (term) id.
	 * @return void
	 */
	public function forget_menu( $menu_id ) {
		$menu_id = (int) $menu_id;
		$all     = $this->get_all();
		$changed = false;

		foreach ( $all as $location => $by_language ) {
			foreach ( $by_language as $code => $assigned ) {
				if ( (int) $assigned === $menu_id ) {
					unset( $all[ $location ][ $code ] );
					$changed = true;
				}
			}

			if ( empty( $all[ $location ] ) ) {
				unset( $all[ $location ] );
			}
		}

		if ( $changed ) {
			update_option( self::OPTION, $all, true );
		}
	}
}
