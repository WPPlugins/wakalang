<?php
/**
 * Plugin bootstrap orchestrator.
 *
 * @package WakaLang
 */

namespace WakaLang;

use WakaLang\Bootstrap\AbilitiesRegistrar;
use WakaLang\Bootstrap\AdminRegistrar;
use WakaLang\Bootstrap\CliRegistrar;
use WakaLang\Bootstrap\Container;
use WakaLang\Bootstrap\CoreRegistrar;
use WakaLang\Bootstrap\FrontendRegistrar;
use WakaLang\Bootstrap\RequestContext;
use WakaLang\Frontend\LanguageSwitcher;
use WakaLang\Language\BrowserLanguageDetector;
use WakaLang\Language\LanguageContext;
use WakaLang\Language\LanguageRepository;
use WakaLang\Migration\MigrationPrepMode;
use WakaLang\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Wires WakaLang services into WordPress.
 */
class Plugin {

	/**
	 * The booted instance (for the public API functions).
	 *
	 * @var self|null
	 */
	private static $instance = null;

	/**
	 * Shared, memoised service container (built at boot).
	 *
	 * @var Container|null
	 */
	private $container = null;

	/**
	 * The declarative content-schema registry (lazily built).
	 *
	 * @var \WakaLang\Schema\ContentSchemaRegistry
	 */
	private $content_schema;

	/**
	 * The booted instance, or null before boot().
	 *
	 * @return self|null
	 */
	public static function instance() {
		return self::$instance;
	}

	/**
	 * The shared service container, or null before boot().
	 *
	 * Add-ons and the public API functions resolve services here instead of
	 * reaching into per-instance properties (Issue #721).
	 *
	 * @return Container|null
	 */
	public static function container() {
		return self::$instance ? self::$instance->container : null;
	}

	/**
	 * Boot the plugin: build the service container and run the registrars the
	 * current request needs.
	 *
	 * @return void
	 */
	public function boot() {
		self::$instance  = $this;
		$this->container = new Container( $this );
		$container       = $this->container;

		// Migration preparation mode (W7): while WPML is active it still owns
		// the public URLs, so nothing that changes a public URL or response is
		// wired. Decided once per request; admin, CLI and abilities stay on.
		$routing_enabled = ! MigrationPrepMode::is_active();

		// Core wiring runs on every request: front end, admin, REST, CLI, cron.
		( new CoreRegistrar( $container, $this, $routing_enabled ) )->register();

		// Front-end page-render services only: each one self-guards with the
		// very same conditions at filter time, so deferring their generation to
		// a genuine front-end render changes nothing behaviourally and reclaims
		// object generation on every other context (Issue #721, C-1).
		if ( $routing_enabled && RequestContext::is_front_request() ) {
			( new FrontendRegistrar( $container ) )->register();
		}

		if ( RequestContext::is_admin_request() ) {
			( new AdminRegistrar( $container, ! $routing_enabled ) )->register();
		}

		if ( RequestContext::is_cli_request() ) {
			( new CliRegistrar( $container ) )->register();
		}

		( new AbilitiesRegistrar( $container ) )->register();
	}

	/**
	 * The language registry.
	 *
	 * @return LanguageRepository|null
	 */
	public function repository() {
		return $this->container ? $this->container->repository() : null;
	}

	/**
	 * The current-language context.
	 *
	 * @return \WakaLang\Language\LanguageContext|null
	 */
	public function context() {
		return $this->container ? $this->container->context() : null;
	}

	/**
	 * The Accept-Language detector (used for root-access language negotiation).
	 *
	 * @return \WakaLang\Language\BrowserLanguageDetector|null
	 */
	public function browser_detector() {
		return $this->container ? $this->container->browser_detector() : null;
	}

	/**
	 * The front-end language switcher.
	 *
	 * @return LanguageSwitcher|null
	 */
	public function switcher() {
		return $this->container ? $this->container->switcher() : null;
	}

	/**
	 * The translation links repository.
	 *
	 * @return \WakaLang\Translation\TranslationRepository|null
	 */
	public function translations() {
		return $this->container ? $this->container->translations() : null;
	}

	/**
	 * The canonical URL resolver (the `wakalang_canonical_url` filter seam).
	 *
	 * @return \WakaLang\Seo\CanonicalUrlResolver|null
	 */
	public function canonical_url_resolver() {
		return $this->container ? $this->container->canonical_url_resolver() : null;
	}

	/**
	 * The declarative content-schema registry (a lazily-built provider).
	 *
	 * Instantiated on first access — never null — so callers always resolve the
	 * true schema (filter + wpml-config) rather than a stand-in default. The
	 * registry itself memoizes its build, so the filter is still read only once,
	 * on first consumption.
	 *
	 * @return \WakaLang\Schema\ContentSchemaRegistry
	 */
	public function content_schema() {
		if ( null === $this->content_schema ) {
			$this->content_schema = new Schema\ContentSchemaRegistry();
		}

		return $this->content_schema;
	}

	/**
	 * Register the feature flags WakaLang (free) provides.
	 *
	 * @param array<string,bool> $features Existing feature flags.
	 * @return array<string,bool>
	 */
	public function register_core_features( $features ) {
		$features                      = (array) $features;
		$features['url_routing']       = true;
		$features['language_context']  = true;
		$features['switcher']          = true;
		$features['hreflang']          = true;
		$features['link_localization'] = true;
		$features['locale_switch']     = true;
		$features['query_filter']      = true;
		$features['ai_translation']    = false;
		$features['source_fallback']   = true;

		return $features;
	}
}
