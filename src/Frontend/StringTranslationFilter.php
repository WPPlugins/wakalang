<?php
/**
 * Serves per-language site title / tagline on the front end.
 *
 * @package WakaLang
 */

namespace WakaLang\Frontend;

use WakaLang\Infrastructure\StringTranslations;
use WakaLang\Language\LanguageRepository;
use WakaLang\Routing\UrlPrefixParser;

defined( 'ABSPATH' ) || exit;

/**
 * Returns the language-specific site title (`blogname`) and tagline
 * (`blogdescription`) when the visitor is browsing a non-default language, so
 * the site's "face" follows the URL prefix like the rest of the experience
 * (PRODUCT_SPEC §3.3).
 *
 * Hooks the `option_*` filters rather than gettext: the strings are stored
 * values, not translatable literals, so resolution is driven purely by the URL
 * prefix ({@see UrlPrefixParser} reading `REQUEST_URI`) and is independent of
 * WordPress core's locale ({@see LocaleSwitcher}). The default language and any
 * non-front-end request ({@see FrontRequestGuard}) pass the original through
 * untouched — the admin keeps the real site title.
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
	 * Hook the two core site-string option filters.
	 *
	 * @return void
	 */
	public function register() {
		add_filter( 'option_blogname', array( $this, 'filter_blogname' ) );
		add_filter( 'option_blogdescription', array( $this, 'filter_blogdescription' ) );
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
