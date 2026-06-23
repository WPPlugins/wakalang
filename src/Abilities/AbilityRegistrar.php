<?php
/**
 * Registrar for WakaLang's WordPress Abilities (the AI-native surface).
 *
 * @package WakaLang
 */

namespace WakaLang\Abilities;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the `wakalang` ability category and every `wakalang/*` ability.
 *
 * The Abilities API is WordPress 6.9+ (PHP API). WakaLang keeps a WP 6.4 floor,
 * so this surface is a **progressive enhancement**: on older core the
 * `wp_abilities_api_*` hooks never fire, and the registration callbacks also bail
 * when the registrar functions are not callable, so nothing happens and no core
 * function is referenced. On 6.9+ the abilities light up. The optional companion
 * `wordpress/mcp-adapter` then bridges them to MCP — WakaLang ships no MCP server.
 *
 * The registration functions are injected (defaulting to the core functions) so
 * the version-floor no-op is unit-testable without redefining global functions
 * (the DB-less stub layer defines functions permanently; PHP cannot undefine
 * them, so a constructor seam is the testable alternative).
 *
 * Contract pinned in `docs/AI_NATIVE.md` (Step 0 spike): registration must happen
 * inside the `wp_abilities_api_init` callback (calling `wp_register_ability()`
 * outside it triggers `_doing_it_wrong` and is ignored), and the category must be
 * registered first, on `wp_abilities_api_categories_init`.
 */
class AbilityRegistrar {

	/**
	 * The ability category slug all WakaLang abilities belong to.
	 */
	const CATEGORY = 'wakalang';

	/**
	 * Callable used to register a single ability (default `wp_register_ability`).
	 *
	 * @var callable|string
	 */
	private $register_ability;

	/**
	 * Callable used to register the category (default `wp_register_ability_category`).
	 *
	 * @var callable|string
	 */
	private $register_category;

	/**
	 * Ability providers. Each is a callable that receives the register-ability
	 * callable and performs its own `wp_register_ability()` calls.
	 *
	 * @var array<int,callable>
	 */
	private $providers;

	/**
	 * Constructor.
	 *
	 * @param array<int,callable> $providers         Ability providers.
	 * @param callable|string     $register_ability  Ability registrar. Default `wp_register_ability`.
	 * @param callable|string     $register_category Category registrar. Default `wp_register_ability_category`.
	 */
	public function __construct( array $providers = array(), $register_ability = 'wp_register_ability', $register_category = 'wp_register_ability_category' ) {
		$this->providers         = $providers;
		$this->register_ability  = $register_ability;
		$this->register_category = $register_category;
	}

	/**
	 * Whether the WordPress Abilities API is available on this site.
	 *
	 * Feature-detects the registration functions rather than the WordPress version,
	 * so it is true on 6.9+ core (and false on the 6.4–6.8 floor).
	 *
	 * @return bool
	 */
	public function is_available() {
		return is_callable( $this->register_ability ) && is_callable( $this->register_category );
	}

	/**
	 * Hook category and ability registration.
	 *
	 * Safe to call unconditionally: on WP < 6.9 the two hooks never fire, and the
	 * callbacks self-guard via {@see is_available()}.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_categories' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	/**
	 * Register the `wakalang` ability category (must precede ability registration).
	 *
	 * @return void
	 */
	public function register_categories() {
		if ( ! $this->is_available() ) {
			return;
		}

		// NOTE: verify in Track B (docs/AI_NATIVE.md §6) whether the abilities hooks
		// fire before `init`; if so, the bundled text domain is not loaded yet and
		// these labels fall back to English. Acceptable for a category slug; revisit
		// before wiring real user-facing ability labels.
		call_user_func(
			$this->register_category,
			self::CATEGORY,
			array(
				'label'       => __( 'WakaLang', 'wakalang' ),
				'description' => __( 'Inspect and configure WakaLang multilingual languages, settings and translation health.', 'wakalang' ),
			)
		);
	}

	/**
	 * Register every WakaLang ability via the configured providers.
	 *
	 * @return void
	 */
	public function register_abilities() {
		if ( ! $this->is_available() ) {
			return;
		}

		foreach ( $this->providers as $provider ) {
			call_user_func( $provider, $this->register_ability );
		}

		/**
		 * Fires so add-ons (e.g. WakaLang Pro) can register their own abilities.
		 *
		 * Runs inside the `wp_abilities_api_init` callback — the only safe place to
		 * call `wp_register_ability()` — and only when the Abilities API is present
		 * (WP 6.9+), so a consumer never has to feature-detect or pick a hook. The
		 * single argument is the ability registrar: a `wp_register_ability`-compatible
		 * callable `fn( string $name, array $args )`. Consumers must namespace their
		 * abilities under their own add-on prefix and supply their own
		 * `permission_callback`; the trust boundary is unchanged (writes/manage
		 * abilities must not be MCP-public).
		 *
		 * @since 0.2.0
		 *
		 * @param callable $register Ability registrar, `fn( string $name, array $args )`.
		 */
		do_action( 'wakalang_register_abilities', $this->register_ability );
	}
}
