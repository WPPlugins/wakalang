<?php
/**
 * Serves per-language site "face" fields on the front end.
 *
 * @package WakaLang
 */

namespace WakaLang\Frontend;

use WakaLang\Infrastructure\StringTranslations;
use WakaLang\Language\LanguageRepository;
use WakaLang\Routing\UrlPrefixParser;

defined( 'ABSPATH' ) || exit;

/**
 * Returns the language-specific site title (`blogname`), tagline
 * (`blogdescription`), date/time display format, week start day, logo
 * (`custom_logo` theme mod) and site icon (`site_icon` option) when the
 * visitor is browsing a non-default language, so the site's "face" follows the
 * URL prefix like the rest of the experience (PRODUCT_SPEC §3.3, §4.1
 * "サイト表層設定の言語別上書き", Issue #709).
 *
 * Hooks the `option_*` / `theme_mod_custom_logo` filters rather than gettext:
 * the values are stored settings, not translatable literals, so resolution is
 * driven purely by the URL prefix ({@see UrlPrefixParser} reading
 * `REQUEST_URI`) and is independent of WordPress core's locale ({@see
 * LocaleSwitcher}). The default language and any non-front-end request ({@see
 * FrontRequestGuard}) pass the original through untouched — the admin keeps
 * the real values, and neither the RSS `pubDate` (a fixed RFC-822 format core
 * never reads from the `date_format` option) nor any other feed field this
 * class does not hook is affected.
 *
 * `theme_mod_custom_logo` covers both the classic `the_custom_logo()` helper
 * and the block-theme `core/site-logo` block, which both read the same theme
 * mod. A language with no override falls back to the site's default logo /
 * icon / format, so an unconfigured language never renders empty.
 */
class StringTranslationFilter {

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
	 * Translation store.
	 *
	 * @var StringTranslations
	 */
	private $store;

	/**
	 * Memoised current-language code (null = pass the original through).
	 *
	 * @var string|null
	 */
	private $target_code;

	/**
	 * Whether {@see current_code()} has already resolved this request.
	 *
	 * @var bool
	 */
	private $resolved = false;

	/**
	 * Constructor.
	 *
	 * @param LanguageRepository $repository Language registry.
	 * @param UrlPrefixParser    $parser     URL prefix parser.
	 * @param StringTranslations $store      Translation store.
	 */
	public function __construct( LanguageRepository $repository, UrlPrefixParser $parser, StringTranslations $store ) {
		$this->repository = $repository;
		$this->parser     = $parser;
		$this->store      = $store;
	}

	/**
	 * Hook the core site-face option/theme_mod filters.
	 *
	 * @return void
	 */
	public function register() {
		add_filter( 'option_blogname', array( $this, 'filter_blogname' ) );
		add_filter( 'option_blogdescription', array( $this, 'filter_blogdescription' ) );
		add_filter( 'option_date_format', array( $this, 'filter_date_format' ) );
		add_filter( 'option_time_format', array( $this, 'filter_time_format' ) );
		add_filter( 'option_start_of_week', array( $this, 'filter_start_of_week' ) );
		add_filter( 'option_site_icon', array( $this, 'filter_site_icon' ) );
		add_filter( 'theme_mod_custom_logo', array( $this, 'filter_custom_logo' ) );
	}

	/**
	 * Filter the stored site title for the current language.
	 *
	 * @param mixed $value Stored blogname.
	 * @return mixed
	 */
	public function filter_blogname( $value ) {
		return $this->translate( 'blogname', $value );
	}

	/**
	 * Filter the stored tagline for the current language.
	 *
	 * @param mixed $value Stored blogdescription.
	 * @return mixed
	 */
	public function filter_blogdescription( $value ) {
		return $this->translate( 'blogdescription', $value );
	}

	/**
	 * Filter the stored date format for the current language.
	 *
	 * @param mixed $value Stored date_format.
	 * @return mixed
	 */
	public function filter_date_format( $value ) {
		return $this->translate( 'date_format', $value );
	}

	/**
	 * Filter the stored time format for the current language.
	 *
	 * @param mixed $value Stored time_format.
	 * @return mixed
	 */
	public function filter_time_format( $value ) {
		return $this->translate( 'time_format', $value );
	}

	/**
	 * Filter the stored week start day for the current language.
	 *
	 * @param mixed $value Stored start_of_week.
	 * @return mixed
	 */
	public function filter_start_of_week( $value ) {
		return $this->translate( 'start_of_week', $value );
	}

	/**
	 * Filter the stored site icon attachment id for the current language.
	 *
	 * @param mixed $value Stored site_icon.
	 * @return mixed
	 */
	public function filter_site_icon( $value ) {
		return $this->translate( 'site_icon', $value );
	}

	/**
	 * Filter the stored logo attachment id (theme mod) for the current language.
	 *
	 * @param mixed $value Stored custom_logo theme mod.
	 * @return mixed
	 */
	public function filter_custom_logo( $value ) {
		return $this->translate( 'custom_logo', $value );
	}

	/**
	 * Resolve one core field for the current request's language.
	 *
	 * @param string $field One of StringTranslations::FIELDS.
	 * @param mixed  $value Original (default-language) value.
	 * @return mixed Translation when one applies, otherwise the original.
	 */
	private function translate( $field, $value ) {
		$code = $this->current_code();

		if ( null === $code ) {
			return $value;
		}

		return $this->resolve_for_language( $field, $value, $code );
	}

	/**
	 * Resolve an explicit editor preview with the same fallback as the front end.
	 *
	 * @param string $field Site field.
	 * @param mixed  $value Original core value.
	 * @param string $code Preview language.
	 * @return mixed
	 */
	public function resolve_for_language( $field, $value, $code ) {
		$language = $this->repository->get( $code );
		if ( ! $language || ! $language->is_enabled() || $code === $this->repository->default_code() ) {
			return $value;
		}
		$translation = $this->store->get( $code, $field );

		return null !== $translation ? $translation : $value;
	}

	/**
	 * The non-default language to translate into, or null to pass through.
	 *
	 * Both option filters fire repeatedly per request (every `get_bloginfo()`),
	 * but the request URI — hence the resolved language — is fixed, so the URL
	 * parse and default-language check are memoised after the first call.
	 *
	 * @return string|null
	 */
	private function current_code() {
		if ( $this->resolved ) {
			return $this->target_code;
		}

		$this->resolved    = true;
		$this->target_code = null;

		if ( ! $this->is_front_request() ) {
			return null;
		}

		$code = $this->parser->parse_from_request();

		// No known prefix, or the default language: the original strings stand.
		if ( null === $code || $code === $this->repository->default_code() ) {
			return null;
		}

		$this->target_code = $code;

		return $code;
	}
}
