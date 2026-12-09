<?php
/**
 * Migration preparation mode: WakaLang coexisting with an active WPML.
 *
 * @package WakaLang
 */

namespace WakaLang\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Decides whether WakaLang runs in "migration preparation mode" (W7).
 *
 * While WPML (`sitepress-multilingual-cms`) is active it still owns the site's
 * URL scheme: activating WakaLang next to it used to switch every public URL
 * at once (WakaLang's prefix rewrite rules, the `/` → `/ja/` root redirect,
 * localized permalinks), so a language WakaLang did not know yet answered 404.
 * In this mode the boot registrars skip every service that changes a public
 * URL or response, and activation does not flush WakaLang's rewrite rules;
 * the admin screens, WP-CLI and the abilities keep working so the migration
 * itself (`migrate` / `migrate-strings` / `cutover`) can be run. Deactivating
 * WPML ends the mode on the next request.
 *
 * The decision is stateless (read from the active-plugin list on every call)
 * so it can never go stale across a WPML activation or deactivation. Rewrite
 * rules are the one cached artefact: {@see sync_rewrite_rules()} remembers the
 * mode the rules were last built for and flushes once on `init` whenever the
 * current request's mode differs. That covers activating or deactivating WPML
 * from any surface (admin, WP-CLI, or a plugin folder removed by hand, which
 * fires no deactivation hook) and the filter below.
 *
 * See docs/ARCHITECTURE.md "Migration preparation mode".
 */
final class MigrationPrepMode {

	/**
	 * WPML's plugin basename.
	 */
	const WPML_BASENAME = 'sitepress-multilingual-cms/sitepress.php';

	/**
	 * Option recording the mode the rewrite rules were last built for
	 * ('1' = preparation mode, '0' = normal). Autoloaded: read on every request.
	 */
	const STATE_OPTION = 'wakalang_migration_prep_state';

	/**
	 * Whether WakaLang must keep its hands off public URLs for this request.
	 *
	 * @return bool
	 */
	public static function is_active() {
		$reason = self::is_wpml_active() ? 'wpml' : '';

		/**
		 * Filters whether WakaLang runs in migration preparation mode.
		 *
		 * True pauses every WakaLang service that changes public URLs or
		 * responses (rewrite rules, redirects, link localization, hreflang,
		 * locale switching). Evaluated at plugin load, so a callback must be
		 * added before WakaLang loads (for example in an mu-plugin).
		 *
		 * @param bool   $active Whether the mode is active.
		 * @param string $reason 'wpml' when WPML is active, '' otherwise.
		 */
		return (bool) apply_filters( 'wakalang_migration_prep_mode', '' !== $reason, $reason );
	}

	/**
	 * Whether WPML is active on this site (regardless of plugin load order).
	 *
	 * @return bool
	 */
	public static function is_wpml_active() {
		if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
			return true;
		}

		if ( in_array( self::WPML_BASENAME, (array) get_option( 'active_plugins', array() ), true ) ) {
			return true;
		}

		if ( is_multisite() ) {
			$network = (array) get_site_option( 'active_sitewide_plugins', array() );

			return isset( $network[ self::WPML_BASENAME ] );
		}

		return false;
	}

	/**
	 * Keep the rewrite rules in step with the mode this request booted under.
	 *
	 * Registered on every request, regardless of the mode.
	 *
	 * @param bool $active The mode this request's registrars were wired for.
	 * @return void
	 */
	public static function register( $active ) {
		$active = (bool) $active;

		add_action(
			'init',
			static function () use ( $active ) {
				MigrationPrepMode::sync_rewrite_rules( $active );
			},
			99
		);
	}

	/**
	 * Flush the rewrite rules once when the mode changed since they were built.
	 *
	 * Runs on `init` after WakaLang's own rules were registered (or skipped),
	 * so the flush bakes in exactly what this mode serves. A site that never
	 * ran in preparation mode has no stored state and is treated as normal, so
	 * upgrading does not flush.
	 *
	 * @param bool $active Whether this request runs in preparation mode.
	 * @return void
	 */
	public static function sync_rewrite_rules( $active ) {
		$current = $active ? '1' : '0';
		$stored  = (string) get_option( self::STATE_OPTION, '0' );

		if ( $stored === $current ) {
			return;
		}

		update_option( self::STATE_OPTION, $current, true );
		flush_rewrite_rules( false );
	}
}
