<?php
/**
 * Outputs og:locale / og:locale:alternate meta tags.
 *
 * @package WakaLang
 */

namespace WakaLang\Frontend;

use WakaLang\Diagnostics\SeoEnvironment;
use WakaLang\Infrastructure\Options;
use WakaLang\Language\Language;
use WakaLang\Language\LanguageContext;
use WakaLang\Language\LanguageRepository;
use WakaLang\Routing\UrlResolver;

defined( 'ABSPATH' ) || exit;

/**
 * Emits `<meta property="og:locale">` for the current page's language and
 * `<meta property="og:locale:alternate">` for each of its other enabled-language
 * translations (Issue #711).
 *
 * {@see \WakaLang\Seo\SeoConsistencyAnalyzer} already diagnoses an `og:locale` /
 * `og:locale:alternate` mismatch, but until now WakaLang never emitted either
 * tag itself — the diagnostic could only ever report on markup a theme or SEO
 * plugin happened to produce. This renderer closes that gap for the common
 * "no SEO plugin" case (a detected plugin — {@see SeoEnvironment} — already
 * owns Open Graph output, so this renderer stays silent rather than duplicating
 * or conflicting with it) and is itself opt-out (`emit_og_locale` setting,
 * Settings → SEO & hreflang).
 *
 * Scope mirrors {@see HreflangRenderer} exactly (shared
 * {@see HeadAlternatesScopeTrait}): singular / front page / term archive / post
 * type, author and date archives (each including page 2+), at least two enabled
 * languages. og:locale:alternate is only emitted for a language the current page
 * actually resolves to (via {@see UrlResolver::resolve_for_language()}, the same
 * resolution hreflang uses) — a language with no translation of the current page
 * is not listed as an alternate.
 */
class OpenGraphLocaleRenderer {

	use HeadAlternatesScopeTrait;

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $repository;

	/**
	 * Current-language context.
	 *
	 * @var LanguageContext
	 */
	private $context;

	/**
	 * Request-context URL resolver.
	 *
	 * @var UrlResolver
	 */
	private $resolver;

	/**
	 * Options gateway.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * SEO plugin detection.
	 *
	 * @var SeoEnvironment
	 */
	private $seo;

	/**
	 * Constructor.
	 *
	 * @param LanguageRepository  $repository Language registry.
	 * @param LanguageContext     $context    Current-language context.
	 * @param UrlResolver         $resolver   Request-context URL resolver.
	 * @param Options             $options    Options gateway.
	 * @param SeoEnvironment|null $seo        SEO plugin detection.
	 */
	public function __construct( LanguageRepository $repository, LanguageContext $context, UrlResolver $resolver, Options $options, ?SeoEnvironment $seo = null ) {
		$this->repository = $repository;
		$this->context    = $context;
		$this->resolver   = $resolver;
		$this->options    = $options;
		$this->seo        = $seo ? $seo : new SeoEnvironment();
	}

	/**
	 * Hook into wp_head.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'wp_head', array( $this, 'output' ) );
	}

	/**
	 * Whether og:locale / og:locale:alternate should be emitted for the current
	 * request.
	 *
	 * @return bool
	 */
	public function should_output() {
		if ( ! $this->options->emit_og_locale() ) {
			return false;
		}

		if ( null !== $this->seo->active_plugin() ) {
			return false;
		}

		return $this->head_alternates_apply();
	}

	/**
	 * Emit the og:locale / og:locale:alternate meta tags.
	 *
	 * @return void
	 */
	public function output() {
		if ( ! $this->should_output() ) {
			return;
		}

		$current_code = $this->context->get_current_language();
		$current      = $this->repository->get( $current_code );

		if ( null === $current ) {
			return;
		}

		printf( '<meta property="og:locale" content="%s" />' . "\n", esc_attr( self::locale_for( $current ) ) );

		$current_url = $this->resolver->current_url();

		foreach ( $this->repository->enabled() as $language ) {
			if ( $language->code() === $current_code ) {
				continue;
			}

			$href = $this->resolver->resolve_for_language( $current_url, $language->code() );
			if ( '' === $href ) {
				continue;
			}

			printf( '<meta property="og:locale:alternate" content="%s" />' . "\n", esc_attr( self::locale_for( $language ) ) );
		}
	}

	/**
	 * The `og:locale` value for a language: its configured WordPress locale
	 * (e.g. `en_US`), falling back to the bare language code when no locale is
	 * configured.
	 *
	 * @param Language $language Language.
	 * @return string
	 */
	private static function locale_for( Language $language ) {
		$locale = $language->locale();

		return '' !== $locale ? $locale : $language->code();
	}
}
