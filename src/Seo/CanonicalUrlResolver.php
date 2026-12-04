<?php
/**
 * Resolves the canonical URL an SEO plugin could use for an object/language.
 *
 * @package WakaLang
 */

namespace WakaLang\Seo;

use WakaLang\Language\LanguageContext;
use WakaLang\Routing\UrlBuilder;
use WakaLang\Routing\UrlResolver;
use WakaLang\Translation\TranslationResolver;

defined( 'ABSPATH' ) || exit;

/**
 * Ordinary pages emit no WakaLang canonical tag (PRODUCT_SPEC §8.2) —
 * that stays WordPress core's or an SEO plugin's job. Opt-in virtual source
 * views are the narrow exception; SourceFallback owns their canonical. What was missing was the
 * seam PRODUCT_SPEC §8.2 promised: a way for a theme, or a thin SEO-plugin
 * integration, to ask "what is the language-correct canonical URL for this
 * object?" and get an answer that accounts for WakaLang's own translation
 * links and URL prefixes, rather than the plugin's own (possibly prefix-naive)
 * guess (Issue #711).
 *
 * `resolve()` is the implementation the `wakalang_get_canonical_url()` public
 * function ({@see \wakalang_get_canonical_url()}) delegates to; both exist so a
 * theme's `functions.php`, or a small snippet wired into `wpseo_canonical` /
 * `rank_math/frontend/canonical`, can call one function and get the same answer
 * WakaLang's own hreflang would point at.
 */
class CanonicalUrlResolver {

	/**
	 * Object-id based translation resolver.
	 *
	 * @var TranslationResolver
	 */
	private $translation_resolver;

	/**
	 * URL builder (prefix swap fallback).
	 *
	 * @var UrlBuilder
	 */
	private $builder;

	/**
	 * Current-language context.
	 *
	 * @var LanguageContext
	 */
	private $context;

	/**
	 * Request-context URL resolver (current URL + queried object id).
	 *
	 * @var UrlResolver
	 */
	private $url_resolver;

	/**
	 * Constructor.
	 *
	 * @param TranslationResolver $translation_resolver Object-id based translation resolver.
	 * @param UrlBuilder          $builder              URL builder.
	 * @param LanguageContext     $context              Current-language context.
	 * @param UrlResolver         $url_resolver         Request-context URL resolver.
	 */
	public function __construct( TranslationResolver $translation_resolver, UrlBuilder $builder, LanguageContext $context, UrlResolver $url_resolver ) {
		$this->translation_resolver = $translation_resolver;
		$this->builder              = $builder;
		$this->context              = $context;
		$this->url_resolver         = $url_resolver;
	}

	/**
	 * Resolve the canonical URL for an object in a language.
	 *
	 * @param int    $object_id     Post/page id. 0 resolves the current queried object.
	 * @param string $language_code Target language code. '' resolves the current language.
	 * @return string Absolute URL, or '' when it cannot be resolved.
	 */
	public function resolve( $object_id = 0, $language_code = '' ) {
		$object_id = (int) $object_id;
		if ( 0 === $object_id ) {
			$object_id = $this->url_resolver->queried_object_id();
		}

		$language_code = '' !== (string) $language_code ? (string) $language_code : $this->context->get_current_language();

		$url = 0 !== $object_id
			? $this->resolve_for_object( $object_id, $language_code )
			: $this->url_resolver->resolve_for_language( $this->url_resolver->current_url(), $language_code );

		/**
		 * Filter the resolved canonical URL for an object/language. (PRODUCT_SPEC §8.2.)
		 *
		 * WakaLang never emits this itself; it is a seam a theme or an
		 * SEO-plugin integration can call (via `wakalang_get_canonical_url()`)
		 * to read the language-correct canonical target WakaLang would resolve
		 * for an object, e.g. from Yoast's `wpseo_canonical` or Rank Math's
		 * `rank_math/frontend/canonical`.
		 *
		 * @since 0.6.23
		 *
		 * @param string $url           Resolved URL (possibly empty).
		 * @param int    $object_id     Object id, or 0 on a non-singular request.
		 * @param string $language_code Target language code.
		 */
		return (string) apply_filters( 'wakalang_canonical_url', $url, $object_id, $language_code );
	}

	/**
	 * Resolve a specific object's URL in a language, falling back to a plain
	 * prefix swap of its own permalink when no translation link resolves it.
	 *
	 * @param int    $object_id     Object id.
	 * @param string $language_code Target language code.
	 * @return string
	 */
	private function resolve_for_object( $object_id, $language_code ) {
		$resolved = $this->translation_resolver->resolve_permalink( 'post', $object_id, $language_code );
		if ( '' !== $resolved ) {
			return $resolved;
		}

		$permalink = get_permalink( $object_id );
		if ( ! is_string( $permalink ) || '' === $permalink ) {
			return '';
		}

		return $this->builder->build( $permalink, $language_code );
	}
}
