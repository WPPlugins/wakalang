<?php
/**
 * Switches WordPress core's locale to the current request's language.
 *
 * @package WakaLang
 */

namespace WakaLang\Frontend;

use WakaLang\Infrastructure\Options;
use WakaLang\Language\LanguageRepository;
use WakaLang\Routing\UrlPrefixParser;

defined( 'ABSPATH' ) || exit;

/**
 * Aligns WordPress core's locale (theme/plugin `.mo` translations, date and
 * number formatting) with the language the visitor is actually browsing.
 *
 * `determine_locale` is the earliest possible seam — it runs before any
 * textdomain `.mo` file is loaded, so `switch_to_locale()` (which only takes
 * effect after the fact) is too late. The current language is still resolved
 * purely from the URL prefix ({@see UrlPrefixParser} reading `REQUEST_URI`
 * directly), never from the locale: the URL prefix remains the single source of
 * truth and the locale follows it, not the other way around. This also means
 * the switch works before {@see \WakaLang\Language\LanguageContext::boot()} has
 * run (the rewrite query var is not yet populated this early).
 */
class LocaleSwitcher {

	use FrontRequestGuard;

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $repository;

	/**
	 * URL prefix parser (REQUEST_URI source of truth).
	 *
	 * @var UrlPrefixParser
	 */
	private $parser;

	/**
	 * Options gateway.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Constructor.
	 *
	 * @param LanguageRepository $repository Language registry.
	 * @param UrlPrefixParser    $parser     URL prefix parser.
	 * @param Options            $options    Options gateway.
	 */
	public function __construct( LanguageRepository $repository, UrlPrefixParser $parser, Options $options ) {
		$this->repository = $repository;
		$this->parser     = $parser;
		$this->options    = $options;
	}

	/**
	 * Hook into determine_locale, unless the feature is disabled.
	 *
	 * Registered as early as the plugin loads (not deferred to `init`) so the
	 * filter is in place before theme/plugin textdomains load their `.mo` files.
	 *
	 * @return void
	 */
	public function register() {
		if ( ! $this->options->enable_locale_switch() ) {
			return;
		}

		add_filter( 'determine_locale', array( $this, 'filter_locale' ) );
	}

	/**
	 * Return the current language's locale for front-end page requests.
	 *
	 * Admin, AJAX, cron and REST/JSON requests pass through untouched so the
	 * dashboard and API responses keep WordPress's own locale. An unknown or
	 * absent prefix, or a language with no configured locale, also passes the
	 * incoming locale through unchanged.
	 *
	 * @param string $locale Locale WordPress has determined so far.
	 * @return string
	 */
	public function filter_locale( $locale ) {
		if ( ! $this->is_front_request() ) {
			return $locale;
		}

		$code = $this->parser->parse_from_request();

		if ( null === $code ) {
			return $locale;
		}

		$language = $this->repository->get( $code );

		if ( ! $language ) {
			return $locale;
		}

		$target = $language->locale();

		return '' !== $target ? $target : $locale;
	}
}
