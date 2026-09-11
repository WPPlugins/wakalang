<?php
/**
 * Test-scoped static-state reset seam.
 *
 * @package WakaLang
 */

namespace WakaLang\Testing;

defined( 'ABSPATH' ) || exit;

use WakaLang\Frontend\HomeUrlFilter;
use WakaLang\Frontend\LinkFilter;
use WakaLang\Infrastructure\Options;
use WakaLang\Infrastructure\SettingsSchema;
use WakaLang\Translation\PostsCacheInvalidator;

/**
 * Resets every request-scoped class static in one call.
 *
 * WordPress's own per-test cleanup (Track B) rolls the DB back but not class
 * statics, and the DB-less Track A stubs reset their globals but not the
 * plugin's statics either — so a test that leaves `HomeUrlFilter::$suppressed`
 * stuck (an exception inside `without()`) or a suspended
 * `PostsCacheInvalidator` could fail a later test depending on the run order.
 * Every class holding mutable static state exposes a `reset_for_tests()`;
 * this class calls them all, so each test's `set_up()` is one call:
 *
 * ```php
 * StateReset::reset();
 * ```
 *
 * Add-ons ride the same seam through the `wakalang_state_reset_handlers`
 * filter — it returns extra reset callables (e.g. Pro's
 * `ChunkResumeStore::reset_for_tests()`), and the hook itself only fires when
 * `reset()` runs, i.e. only under a test runner. See docs/TEST_PLAN.md
 * "Track B static-state reset seam".
 */
final class StateReset {

	/**
	 * Reset every WakaLang static state, plus any registered add-on handlers.
	 *
	 * @return void
	 */
	public static function reset() {
		HomeUrlFilter::reset_for_tests();
		LinkFilter::reset_for_tests();
		PostsCacheInvalidator::reset_for_tests();
		Options::reset_for_tests();
		SettingsSchema::reset_for_tests();

		foreach ( self::extra_handlers() as $handler ) {
			call_user_func( $handler );
		}
	}

	/**
	 * Extra reset callables contributed by add-ons.
	 *
	 * @return array<int,callable>
	 */
	private static function extra_handlers() {
		/**
		 * Filters the extra static-state reset callables run by StateReset::reset().
		 *
		 * Add-ons with request-scoped state of their own (the Pro add-on's
		 * ChunkResumeStore resume cache, for instance) return their
		 * `reset_for_tests()` callables here so the test suites clean them up
		 * through the same seam. Fires only when reset() runs — never during
		 * normal runtime, so the hook is free for add-ons to register on boot.
		 *
		 * @since 0.6.23
		 *
		 * @param array<int,callable> $handlers Reset callables (each receives no arguments).
		 */
		return (array) apply_filters( 'wakalang_state_reset_handlers', array() );
	}
}
