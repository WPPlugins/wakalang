<?php
/**
 * Registers the WP-CLI command surface.
 *
 * @package WakaLang
 */

namespace WakaLang\Bootstrap;

defined( 'ABSPATH' ) || exit;

use WakaLang\Cli\CliBootstrap;

/**
 * Builds {@see \WakaLang\Cli\CliBootstrap} and registers `wp wakalang …`.
 *
 * Runs only inside a WP-CLI context (Issue #721): the original monolithic
 * boot() built CliBootstrap and every diagnostic/migration service it needs on
 * every request, while `CliBootstrap::register()` self-guarded to a CLI
 * context anyway — so those objects were pure waste everywhere else. The
 * registrar gate keeps the guard, and moves it to generation time.
 *
 * The CLI bit is injected (defaulting to the `WP_CLI` constant check) so the
 * gating is unit-testable: PHP cannot undefine a constant, so a DB-less test
 * can never simulate both sides of a constant-only check.
 */
class CliRegistrar {

	/**
	 * Shared service container.
	 *
	 * @var Container
	 */
	private $container;

	/**
	 * Whether this request runs inside WP-CLI (null = detect at register()).
	 *
	 * @var bool|null
	 */
	private $is_cli;

	/**
	 * Constructor.
	 *
	 * @param Container $container Shared service container.
	 * @param bool|null $is_cli    Force the CLI verdict for tests; null defers
	 *                             to the `WP_CLI` constant.
	 */
	public function __construct( Container $container, $is_cli = null ) {
		$this->container = $container;
		$this->is_cli    = $is_cli;
	}

	/**
	 * Whether this request runs inside WP-CLI.
	 *
	 * @return bool
	 */
	public function should_register() {
		if ( null !== $this->is_cli ) {
			return (bool) $this->is_cli;
		}

		return RequestContext::is_cli_request();
	}

	/**
	 * Register the WP-CLI commands (no-op outside WP-CLI).
	 *
	 * @return void
	 */
	public function register() {
		if ( ! $this->should_register() ) {
			return;
		}

		$c = $this->container;

		( new CliBootstrap(
			$c->repository(),
			$c->options(),
			$c->health(),
			$c->doctor(),
			$c->translations(),
			$c->translation_resolver(),
			$c->draft_service(),
			$c->seo_meta_repository(),
			$c->settings_transfer(),
			$c->assignment(),
			$c->migrator(),
			$c->migration_sources(),
			$c->cutover_guard()
		) )->register();
	}
}
