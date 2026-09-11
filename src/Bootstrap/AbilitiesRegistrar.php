<?php
/**
 * Registers the WordPress Abilities surface.
 *
 * @package WakaLang
 */

namespace WakaLang\Bootstrap;

defined( 'ABSPATH' ) || exit;

use WakaLang\Abilities\AbilityRegistrar;
use WakaLang\Abilities\ConfigTransferAbilities;
use WakaLang\Abilities\DefaultLanguageAssignmentAbilities;
use WakaLang\Abilities\DiagnosticsAbilities;
use WakaLang\Abilities\LanguageAbilities;
use WakaLang\Abilities\MigrationAbilities;
use WakaLang\Abilities\SeoMetaAbilities;
use WakaLang\Abilities\SettingsAbilities;
use WakaLang\Abilities\TranslationAbilities;

/**
 * Registers the `wakalang/*` WordPress abilities (WP 6.9+, no-op below).
 *
 * The hook registration runs on every request, but the ability providers build
 * lazily: the providers are closures, so the diagnostics/migration services
 * they consume are constructed only when `wp_abilities_api_init` actually
 * fires — which happens the first time the abilities registry is requested
 * (a REST abilities call, the MCP adapter), never on a plain front-end render
 * (Issue #721, C-1). Below WP 6.9 the hooks never fire and the closures never
 * run, exactly like the previous eager-registration no-op.
 *
 * Contract pinned in `docs/AI_NATIVE.md` §2: registration must happen inside
 * the `wp_abilities_api_init` callback and the category must precede the
 * abilities — `AbilityRegistrar` owns both invariants.
 */
class AbilitiesRegistrar {

	/**
	 * Shared service container.
	 *
	 * @var Container
	 */
	private $container;

	/**
	 * Constructor.
	 *
	 * @param Container $container Shared service container.
	 */
	public function __construct( Container $container ) {
		$this->container = $container;
	}

	/**
	 * Hook the lazy ability registration.
	 *
	 * @return void
	 */
	public function register() {
		$c = $this->container;

		( new AbilityRegistrar(
			array(
				$this->provider(
					function ( $c, $register ) {
						( new LanguageAbilities( $c->repository() ) )->register( $register );
					}
				),
				$this->provider(
					function ( $c, $register ) {
						( new SettingsAbilities( $c->options() ) )->register( $register );
					}
				),
				$this->provider(
					function ( $c, $register ) {
						( new DiagnosticsAbilities( $c->health(), $c->doctor() ) )->register( $register );
					}
				),
				$this->provider(
					function ( $c, $register ) {
						( new TranslationAbilities( $c->translations(), $c->translation_resolver(), $c->draft_service(), $c->repository(), $c->candidate_finder(), null, $c->structure_check_store() ) )->register( $register );
					}
				),
				$this->provider(
					function ( $c, $register ) {
						( new SeoMetaAbilities( $c->seo_meta_repository() ) )->register( $register );
					}
				),
				$this->provider(
					function ( $c, $register ) {
						( new ConfigTransferAbilities( $c->settings_transfer() ) )->register( $register );
					}
				),
				$this->provider(
					function ( $c, $register ) {
						( new DefaultLanguageAssignmentAbilities( $c->assignment() ) )->register( $register );
					}
				),
				$this->provider(
					function ( $c, $register ) {
						( new MigrationAbilities( $c->migrator(), $c->migration_sources() ) )->register( $register );
					}
				),
			)
		) )->register();
	}

	/**
	 * Wrap a provider factory as a lazily-built ability provider.
	 *
	 * @param callable $factory Consumes ( Container $container, callable $register_ability )
	 *                         and performs its own `wp_register_ability()` calls.
	 * @return callable A provider callable as expected by {@see AbilityRegistrar}.
	 */
	private function provider( $factory ) {
		$c = $this->container;

		return static function ( $register_ability ) use ( $factory, $c ) {
			call_user_func( $factory, $c, $register_ability );
		};
	}
}
