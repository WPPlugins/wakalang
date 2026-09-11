<?php
/**
 * Keeps theme/core permalinks on the current language.
 *
 * @package WakaLang
 */

namespace WakaLang\Frontend;

use WakaLang\Language\LanguageContext;
use WakaLang\Routing\LinkLocalizer;

defined( 'ABSPATH' ) || exit;

/**
 * Filters the core permalink filters (post_link / page_link / post_type_link /
 * term_link) so internal links carry the current language prefix. The exclusion
 * policy lives in LinkLocalizer; this class only wires the hooks and supplies the
 * current language.
 *
 * `get_permalink()`/`get_term_link()` always resolve through these filters, so a
 * caller that wants the *bare*, request-language-independent permalink of a
 * specific, already-known object (e.g. resolving a different object's own URL
 * for a 404 fallback, rather than "this page in another language") must wrap the
 * call with {@see without()} — mirroring {@see HomeUrlFilter::without()}'s
 * pattern for the same class of problem.
 */
class LinkFilter {

	use FrontRequestGuard;

	/**
	 * Whether the filter is globally suppressed (e.g. inside without()).
	 *
	 * Static so any instance honours the flag; there is only one in production,
	 * but tests may construct several.
	 *
	 * @var bool
	 */
	private static $suppressed = false;

	/**
	 * Suppress post_link/page_link/post_type_link/term_link localization for the
	 * duration of a callable, so get_permalink()/get_term_link() returns the raw,
	 * un-prefixed permalink.
	 *
	 * Restores the *previous* flag value rather than hard-resetting to false, so
	 * a nested call (a suppressed callback that itself calls without()) leaves
	 * the outer suppression intact once the inner one returns.
	 *
	 * @param callable $callback Code to run with the filters suppressed.
	 * @return mixed Return value of $callback.
	 */
	public static function without( $callback ) {
		$previous         = self::$suppressed;
		self::$suppressed = true;
		try {
			return $callback();
		} finally {
			self::$suppressed = $previous;
		}
	}

	/**
	 * Reset the class's static state (test seam, Issue #721).
	 *
	 * `without()` restores its own flag in a `finally`, but a fatal/failed test
	 * could still leave it stuck; `WakaLang\Testing\StateReset` clears it in
	 * every test's `set_up()` regardless.
	 *
	 * @return void
	 */
	public static function reset_for_tests() {
		self::$suppressed = false;
	}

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
	 * Register the permalink filters (front-end requests only).
	 *
	 * @return void
	 */
	public function register() {
		if ( ! $this->is_front_request() ) {
			return;
		}

		add_filter( 'post_link', array( $this, 'filter' ), 10, 2 );
		add_filter( 'page_link', array( $this, 'filter' ), 10, 2 );
		add_filter( 'post_type_link', array( $this, 'filter' ), 10, 2 );
		add_filter( 'term_link', array( $this, 'filter_term' ), 10, 3 );
	}

	/**
	 * Localize a permalink to the current language.
	 *
	 * Carries WordPress' known post (or page id) through to the translation
	 * resolver. This avoids a url_to_postid() rewrite lookup for every permalink
	 * rendered in a loop.
	 *
	 * @param string            $url  Permalink.
	 * @param \WP_Post|int|null $post Source post object (or page id).
	 * @return string
	 */
	public function filter( $url, $post = null ) {
		if ( self::$suppressed ) {
			return (string) $url;
		}

		return $this->localizer->localize_post( (string) $url, $this->context->get_current_language(), $post );
	}

	/**
	 * Localize a term link and expose the source term to the translation resolver.
	 *
	 * @param string          $url      Term link.
	 * @param \WP_Term|object $term     Term object.
	 * @param string          $taxonomy Taxonomy name.
	 * @return string
	 */
	public function filter_term( $url, $term, $taxonomy ) {
		if ( self::$suppressed ) {
			return (string) $url;
		}

		$language = $this->context->get_current_language();
		// The typed term filter below owns translation resolution. Running the
		// generic localized-url filter first would try url_to_postid() against a
		// taxonomy URL and then repeat the work with the known term (Issue #719).
		$localized = $this->localizer->localize_prefix( (string) $url, $language );

		/**
		 * Filter a localized term URL with term context. (Provisional — the
		 * signature may change before 1.0.)
		 *
		 * @since 0.1.0
		 *
		 * @param string          $url          Localized URL.
		 * @param string          $original_url Original URL.
		 * @param string          $code         Target language code.
		 * @param \WP_Term|object $term         Source term.
		 * @param string          $taxonomy     Taxonomy name.
		 */
		return (string) apply_filters( 'wakalang_localized_term_url', $localized, (string) $url, $language, $term, (string) $taxonomy );
	}
}
