<?php
/**
 * Guarantees `<html lang>`/`dir` from the language registry.
 *
 * @package WakaLang
 */

namespace WakaLang\Frontend;

use WakaLang\Language\Language;
use WakaLang\Language\LanguageRepository;
use WakaLang\Language\TextDirection;
use WakaLang\Routing\UrlPrefixParser;

defined( 'ABSPATH' ) || exit;

/**
 * Hooks WordPress core's `language_attributes` filter to set `lang`/`dir`
 * directly from the current URL's language, independent of whether
 * {@see LocaleSwitcher} succeeded (Issue #707, PRODUCT_SPEC's URL-is-the-source-
 * of-truth principle, §2.1).
 *
 * Core's own `get_language_attributes()` derives `lang` from `get_bloginfo(
 * 'language')` (the WordPress locale) and `dir` from `is_rtl()`, which in turn
 * depends on the current locale's installed `.mo` metadata. Both can therefore
 * disagree with the URL: `enable_locale_switch` may be off, a language's
 * `locale` may be blank, or the visitor's language pack may not be installed at
 * all — the last of which means `is_rtl()` reports 'ltr' for an Arabic/Hebrew
 * page even though the *content itself* renders right-to-left. This filter is
 * the defensive layer that fixes both regardless of any of that.
 *
 * An unresolved prefix (root `/`, an ordinary page under
 * `url_mode=hide_default_prefix`, or an unknown segment) falls back to the
 * *default* language — matching {@see \WakaLang\Language\LanguageContext}'s own
 * fallback — rather than leaving core's own (possibly wrong) attributes in
 * place; otherwise the "guarantee" would silently not apply to the default
 * language's own unprefixed pages under that URL mode. Reads
 * {@see UrlPrefixParser} directly (recomputed on every call) rather than
 * `LanguageContext`, whose resolution is cached for the lifetime of the
 * request/object — the same reason {@see LocaleSwitcher} does the same.
 */
class LanguageAttributesFilter {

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
	 * Constructor.
	 *
	 * @param LanguageRepository $repository Language registry.
	 * @param UrlPrefixParser    $parser     URL prefix parser.
	 */
	public function __construct( LanguageRepository $repository, UrlPrefixParser $parser ) {
		$this->repository = $repository;
		$this->parser     = $parser;
	}

	/**
	 * Register the filter.
	 *
	 * High priority (20) so this wins over a theme or another plugin also
	 * hooking `language_attributes` at the default priority — WakaLang is the
	 * authority on the current language's `lang`/`dir` (PRODUCT_SPEC §2.1).
	 *
	 * @return void
	 */
	public function register() {
		add_filter( 'language_attributes', array( $this, 'filter' ), 20, 2 );
	}

	/**
	 * Override `lang`/`xml:lang`/`dir` in the attribute string core built.
	 *
	 * Any other attribute another filter already added (rare, but the filter
	 * is not exclusively core's) is preserved as-is.
	 *
	 * @param string $output  Attribute string built so far.
	 * @param string $doctype 'html' or 'xhtml'.
	 * @return string
	 */
	public function filter( $output, $doctype ) {
		if ( ! $this->is_front_request() ) {
			return $output;
		}

		$code = $this->parser->parse_from_request();

		if ( null === $code ) {
			$code = $this->repository->default_code();
		}

		$language = $this->repository->get( $code );

		if ( ! $language ) {
			return $output;
		}

		// Core builds $output as whitespace-joined whole `name="value"` tokens
		// (get_language_attributes()); drop the dir/lang/xml:lang tokens we are
		// about to replace and keep anything else another filter already added.
		$extra = implode(
			' ',
			array_filter(
				preg_split( '/\s+/', trim( (string) $output ) ),
				static function ( $token ) {
					return '' !== $token
						&& 0 !== strpos( $token, 'dir=' )
						&& 0 !== strpos( $token, 'lang=' )
						&& 0 !== strpos( $token, 'xml:lang=' );
				}
			)
		);

		$attributes = array();

		if ( 'rtl' === TextDirection::resolve( $language ) ) {
			$attributes[] = 'dir="rtl"';
		}

		$lang = $this->html_lang_value( $language );
		if ( '' !== $lang ) {
			$html_type = get_option( 'html_type' );

			// Mirrors core's own get_language_attributes(): `lang` for an HTML
			// document (or a non-HTML content type rendered as 'html'), `xml:lang`
			// for an XHTML document (or a non-HTML content type rendered as
			// 'xhtml') — so a theme's own doctype choice is respected.
			if ( 'text/html' === $html_type || 'html' === $doctype ) {
				$attributes[] = 'lang="' . esc_attr( $lang ) . '"';
			}
			if ( 'text/html' !== $html_type || 'xhtml' === $doctype ) {
				$attributes[] = 'xml:lang="' . esc_attr( $lang ) . '"';
			}
		}

		if ( '' !== $extra ) {
			$attributes[] = $extra;
		}

		return implode( ' ', $attributes );
	}

	/**
	 * The `lang`/`xml:lang` attribute value for a language: its locale
	 * (hyphenated, matching `get_bloginfo( 'language' )`'s own transform), or
	 * the bare language code when the locale is blank.
	 *
	 * @param Language $language Language.
	 * @return string
	 */
	private function html_lang_value( Language $language ) {
		$locale = $language->locale();

		return '' !== $locale ? str_replace( '_', '-', $locale ) : $language->code();
	}
}
