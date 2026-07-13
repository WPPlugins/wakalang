<?php
/**
 * Resolves the static front page / posts page per current language.
 *
 * @package WakaLang
 */

namespace WakaLang\Frontend;

use WakaLang\Language\LanguageRepository;
use WakaLang\Routing\UrlBuilder;
use WakaLang\Routing\UrlPrefixParser;
use WakaLang\Translation\TranslationResolver;

defined( 'ABSPATH' ) || exit;

/**
 * Under a static front page (`show_on_front=page`), WordPress core always reads
 * `page_on_front` / `page_for_posts` as configured, regardless of the current
 * URL prefix — so a non-default language home (e.g. `/en/`) rendered the
 * default language's page verbatim (Issue #222). This filters both options to
 * the current language's translation id via
 * {@see TranslationResolver::resolve_object_id()}, and separately normalizes the
 * switcher/hreflang target for the front page to the language home URL.
 *
 * Current-language resolution intentionally bypasses the cached
 * `LanguageContext`, the same way {@see QueryLanguageFilter} does: these options
 * are read from `WP_Query::parse_query()` during `WP::main()`'s `query_posts()`
 * step, which runs before the `wp` action that `LanguageContext::boot()` hangs
 * off — a cached context could still hold a previous request's language at that
 * point (relevant across repeated `go_to()` calls in Track B). Re-parsing the
 * URL prefix fresh on every call is stateless and always correct instead.
 *
 * The base/no-op language is `LanguageRepository::default_code()`, never
 * `main_code()` (which follows the WordPress site locale and can disagree).
 *
 * Filter contract: a missing translation returns the original option value
 * untouched (never 0/null) — the default language's own page keeps rendering,
 * so the URL never errors. `fallback_mode` (hide / default_language /
 * language_home) does not apply here; the mismatch is only ever surfaced as data
 * via {@see \WakaLang\Translation\StaticFrontPageCoverage}.
 *
 * `redirect_canonical` needs no accommodation here: WordPress core already
 * canonicalizes a `page_on_front` object back to `home_url('/')` (which
 * `HomeUrlFilter` localizes to the current language), so once this filter makes
 * `get_queried_object_id()` agree with the (equally filtered) `page_on_front`
 * option, visiting the translated page's own permalink directly 301s to its
 * language home instead of co-existing as duplicate content.
 */
class StaticPageFilter {

	use FrontRequestGuard;

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $repository;

	/**
	 * URL prefix parser (source of truth for the current language).
	 *
	 * @var UrlPrefixParser
	 */
	private $parser;

	/**
	 * Translation target resolver.
	 *
	 * @var TranslationResolver
	 */
	private $resolver;

	/**
	 * URL builder (language home URLs).
	 *
	 * @var UrlBuilder
	 */
	private $builder;

	/**
	 * Constructor.
	 *
	 * @param LanguageRepository  $repository Language registry.
	 * @param UrlPrefixParser     $parser     URL prefix parser.
	 * @param TranslationResolver $resolver   Translation target resolver.
	 * @param UrlBuilder          $builder    URL builder (language home URLs).
	 */
	public function __construct( LanguageRepository $repository, UrlPrefixParser $parser, TranslationResolver $resolver, UrlBuilder $builder ) {
		$this->repository = $repository;
		$this->parser     = $parser;
		$this->resolver   = $resolver;
		$this->builder    = $builder;
	}

	/**
	 * Register the option filters and the front-page URL normalizer.
	 *
	 * @return void
	 */
	public function register() {
		if ( ! $this->is_front_request() ) {
			return;
		}

		// Not gated on show_on_front here: init (where register() runs) fires
		// once per request in production, but a site can flip Reading Settings
		// between requests without a process restart, and — more strictly —
		// PHPUnit's WP_UnitTestCase runs many logical "requests" against a
		// single init firing. The callback itself re-reads show_on_front fresh
		// on every option read, so gating only there stays correct either way.
		add_filter( 'option_page_on_front', array( $this, 'resolve_for_current_language' ) );
		add_filter( 'option_page_for_posts', array( $this, 'resolve_for_current_language' ) );

		// Priority 20: after TranslationUrlFilter (10) and
		// MarkdownRendererIntegration (11), so this wins the front page's target.
		add_filter( 'wakalang_translate_post_url', array( $this, 'normalize_front_page_url' ), 20, 3 );
	}

	/**
	 * Resolve a `page_on_front` / `page_for_posts` option value to the current
	 * language's translation id, or the original value when none applies.
	 *
	 * @param mixed $value Raw option value.
	 * @return mixed
	 */
	public function resolve_for_current_language( $value ) {
		if ( 'page' !== get_option( 'show_on_front' ) ) {
			return $value;
		}

		$object_id = (int) $value;
		if ( $object_id <= 0 ) {
			return $value;
		}

		$current = $this->current_language();
		$default = $this->repository->default_code();

		if ( $current === $default ) {
			return $value;
		}

		$resolved = $this->resolver->resolve_object_id( 'post', $object_id, $current );

		return null === $resolved ? $value : $resolved;
	}

	/**
	 * Normalize the switcher/hreflang target for the front page to the target
	 * language's home URL, instead of the individually resolved page permalink.
	 *
	 * Applies unconditionally (even to a language with no front-page translation
	 * of its own) — the language home always renders *something* for the front
	 * page (the fallback above guarantees it), unlike an arbitrary untranslated
	 * post, which may have no sensible URL at all.
	 *
	 * @param string $url             Default (prefix-swapped or resolved) URL.
	 * @param int    $object_id       Queried object id, or 0 on non-singular requests.
	 * @param string $target_language Target language code.
	 * @return string
	 */
	public function normalize_front_page_url( $url, $object_id, $target_language ) {
		if ( (int) $object_id <= 0 || ! function_exists( 'is_front_page' ) || ! is_front_page() ) {
			return $url;
		}

		$home = $this->builder->home( (string) $target_language );

		return '' !== $home ? $home : $url;
	}

	/**
	 * The current language from the URL prefix, resolved fresh (not cached).
	 *
	 * @return string
	 */
	private function current_language() {
		$code = $this->parser->parse_from_request();

		return ( null !== $code ) ? $code : $this->repository->default_code();
	}
}
