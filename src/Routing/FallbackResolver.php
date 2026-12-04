<?php
/**
 * Resolves the language-switcher fallback URL when no translation exists.
 *
 * @package WakaLang
 */

namespace WakaLang\Routing;

use WakaLang\Infrastructure\Options;
use WakaLang\Language\LanguageRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Owns the "no translation in the target language" display policy for the
 * language switcher (PRODUCT_SPEC §4.1 / §7.3). The translation resolver is
 * deliberately strict (a missing translation yields ''); this class decides what
 * the switcher links to in that case, per the configured `fallback_mode`:
 *
 * - `hide`             — return '' so the switcher omits that language.
 * - `language_home`    — link to the target language's home (`/{prefix}/`).
 * - `default_language` — link to the default-language version of the current
 *                        page, or the default language home when even that is
 *                        absent.
 *
 * hreflang does NOT use this fallback: it must only advertise real translations
 * + self, so the renderer keeps skipping empty URLs regardless of the mode.
 */
class FallbackResolver {

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $repository;

	/**
	 * Options gateway.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Request-context URL resolver (used for the default-language version).
	 *
	 * @var UrlResolver
	 */
	private $resolver;

	/**
	 * URL builder (used for the language-home URL).
	 *
	 * @var UrlBuilder
	 */
	private $builder;

	/**
	 * Constructor.
	 *
	 * @param LanguageRepository $repository Language registry.
	 * @param Options            $options    Options gateway.
	 * @param UrlResolver        $resolver   Request-context URL resolver.
	 * @param UrlBuilder         $builder    URL builder (language-home URLs).
	 */
	public function __construct( LanguageRepository $repository, Options $options, UrlResolver $resolver, UrlBuilder $builder ) {
		$this->repository = $repository;
		$this->options    = $options;
		$this->resolver   = $resolver;
		$this->builder    = $builder;
	}

	/**
	 * The fallback URL for a target language with no translation, or '' to hide.
	 *
	 * @param string        $current_url Absolute current URL.
	 * @param string        $target_code Target language code.
	 * @param callable|null $default_resolver Optional context-specific default-language URL resolver.
	 * @return string
	 */
	public function resolve( $current_url, $target_code, ?callable $default_resolver = null ) {
		switch ( $this->options->fallback_mode() ) {
			case 'language_home':
				return $this->builder->home( (string) $target_code );

			case 'default_language':
				return $this->default_language_url( (string) $current_url, (string) $target_code, $default_resolver );

			case 'hide':
			default:
				return '';
		}
	}

	/**
	 * The default-language version of the current page, or the default home.
	 *
	 * @param string        $current_url Absolute current URL.
	 * @param string        $target_code Target language code (the one with no translation).
	 * @param callable|null $default_resolver Optional context-specific default-language URL resolver.
	 * @return string
	 */
	private function default_language_url( $current_url, $target_code, ?callable $default_resolver = null ) {
		$default = $this->repository->default_code();
		if ( '' === $default ) {
			return '';
		}

		// Avoid pointing the default-language item back at itself; jump straight
		// to the default home in that case.
		if ( $default !== $target_code ) {
			$url = null !== $default_resolver ? $default_resolver( $default ) : $this->resolver->resolve_for_language( $current_url, $default );
			if ( '' !== $url ) {
				return $url;
			}
		}

		return $this->builder->home( $default );
	}
}
