<?php
/**
 * Invalidates the WordPress posts query cache when translation links change.
 *
 * @package WakaLang
 */

namespace WakaLang\Translation;

defined( 'ABSPATH' ) || exit;

/**
 * Bumps the `posts` group's `last_changed` marker whenever a translation group's
 * membership changes (PRODUCT_SPEC §14.4).
 *
 * `WP_Query` keys its cached result sets on `wp_cache_get_last_changed('posts')`.
 * The language-filter clauses ({@see LanguageQueryClauses}) make a query's result
 * depend on `wakalang_translations`, but that table is invisible to core's cache
 * key — so linking/unlinking a post would otherwise let a persistent object cache
 * keep serving a stale `/en/` listing. Bumping `last_changed` forces those cached
 * queries to be recomputed.
 *
 * The `terms` group is bumped too: `WP_Term_Query` keys its cache the same way,
 * and the front-end term lists ({@see \WakaLang\Frontend\TermQueryLanguageFilter},
 * Issue #1116) and the language-split sitemap depend on term language rows.
 */
class PostsCacheInvalidator {

	/**
	 * Re-entrancy depth of an active {@see defer()} scope. While this is above
	 * zero, {@see bump()} records that a bump is owed instead of performing it.
	 *
	 * @var int
	 */
	private static $suspended = 0;

	/**
	 * Whether a bump was suppressed during the current defer() scope and still
	 * needs to be replayed once the outermost scope ends.
	 *
	 * @var bool
	 */
	private static $pending = false;

	/**
	 * Whether the {@see shutdown_fallback()} safety net is registered.
	 *
	 * @var bool
	 */
	private static $shutdown_fallback_registered = false;

	/**
	 * Hook into translation-group changes.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'wakalang_translation_group_updated', array( $this, 'bump' ), 10, 2 );
	}

	/**
	 * Invalidate cached posts queries.
	 *
	 * Deferred (not performed) while a {@see defer()} scope is active, so a
	 * batch of writes bumps the shared marker at most once instead of once per
	 * write (issue #434).
	 *
	 * @param string $group_id   Group id (unused; the whole posts group is bumped).
	 * @param int[]  $object_ids Object ids in the group (unused).
	 * @return void
	 */
	public function bump( $group_id = '', $object_ids = array() ) {
		unset( $group_id, $object_ids );

		if ( self::$suspended > 0 ) {
			self::$pending = true;
			return;
		}

		self::invalidate();
	}

	/**
	 * Run a batch of translation-group writes with invalidation deferred to a
	 * single bump at the end, instead of once per write (issue #434) — the
	 * bulk default-language assignment, the Polylang/WPML migrator, and the
	 * translation-relationship import each write many links in one request.
	 *
	 * Re-entrant: a nested defer() call (a batch writer that itself calls
	 * another batch writer, e.g. the relationship importer delegating to the
	 * migrator) flattens to the outermost scope, so the whole operation still
	 * bumps at most once. Never bumps at all when the batch made no writes.
	 *
	 * A PHP fatal error (e.g. the request's own execution-time limit — the
	 * exact failure mode this defer() exists to make less likely, on a host
	 * where the chunk limit is still too large) does not run `finally`, so a
	 * {@see shutdown_fallback()} safety net is armed for the life of the
	 * process: if the batch never reaches its own `finally`, the still-pending
	 * bump still lands when PHP shuts down instead of silently never
	 * happening. A normal return or a caught/rethrown exception is handled by
	 * `finally` alone; the shutdown function then finds nothing pending.
	 *
	 * @param callable $batch Batch of writes to run with invalidation deferred.
	 * @return mixed $batch's return value.
	 */
	public static function defer( callable $batch ) {
		self::arm_shutdown_fallback();

		++self::$suspended;

		try {
			return $batch();
		} finally {
			--self::$suspended;

			if ( 0 === self::$suspended && self::$pending ) {
				self::$pending = false;
				self::invalidate();
			}
		}
	}

	/**
	 * Register the shutdown-time fallback bump once per process.
	 *
	 * @return void
	 */
	private static function arm_shutdown_fallback() {
		if ( self::$shutdown_fallback_registered ) {
			return;
		}

		self::$shutdown_fallback_registered = true;
		register_shutdown_function( array( __CLASS__, 'flush_on_shutdown' ) );
	}

	/**
	 * Replay a bump left pending by a defer() scope that never reached its own
	 * `finally` (a fatal error mid-batch). A no-op on a normal shutdown, since
	 * `finally` will already have cleared `$pending`.
	 *
	 * @return void
	 */
	public static function flush_on_shutdown() {
		if ( self::$pending ) {
			self::$pending = false;
			self::invalidate();
		}
	}

	/**
	 * Bump the posts and terms query caches.
	 *
	 * @return void
	 */
	private static function invalidate() {
		wp_cache_set_last_changed( 'posts' );
		wp_cache_set_last_changed( 'terms' );
	}

	/**
	 * Reset the class's static state (test seam, Issue #721).
	 *
	 * `$suspended`/`$pending` are per-request by design (a batch writer that
	 * died mid-scope should not suspend the next request's bumps), and the
	 * shutdown fallback flag is process-scoped only because the shutdown
	 * function itself is. Track B rolls the DB back per test but not statics,
	 * so `WakaLang\Testing\StateReset` clears them in every test's `set_up()`.
	 * The already-registered shutdown function stays registered (PHP cannot
	 * unregister one) but becomes harmless: `$pending` is false.
	 *
	 * @return void
	 */
	public static function reset_for_tests() {
		self::$suspended                    = 0;
		self::$pending                      = false;
		self::$shutdown_fallback_registered = false;
	}
}
