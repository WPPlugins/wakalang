<?php
/**
 * Resolves a Query Loop block's language-scope attribute to a query target.
 *
 * @package WakaLang
 */

namespace WakaLang\Language;

defined( 'ABSPATH' ) || exit;

/**
 * Pure resolution logic shared by the front-end
 * ({@see \WakaLang\Frontend\QueryLoopLanguageScopeFilter}) and REST
 * ({@see \WakaLang\Rest\QueryLoopLanguageScopeRestFilter}) Query Loop language
 * overrides (Issue #291). Carries no hook wiring so both paths agree on exactly
 * the same semantics.
 *
 * The raw attribute value (`query.wakalangLanguageScope`) is one of:
 * - absent/empty  → no override (the block's pre-existing, un-scoped behaviour).
 * - `'all'`       → explicitly no language constraint.
 * - `'current'`   → the caller's current language, forced regardless of the
 *                   site-wide `secondary_query_filter_enabled` setting.
 * - a language code → that language, if it still exists and is enabled at read
 *                   time; otherwise the resolution fails closed to the current
 *                   language, mirroring {@see \WakaLang\Frontend\NavigationRefFilter}'s
 *                   re-validate-at-read-time guard rather than trusting a stored
 *                   value blindly.
 */
class QueryLoopLanguageScopeResolver {

	/**
	 * Sentinel meaning "no language constraint" (explicit "all languages").
	 */
	const ALL = 'all';

	/**
	 * Language registry (validity + enabled-state check).
	 *
	 * @var LanguageRepository
	 */
	private $languages;

	/**
	 * Constructor.
	 *
	 * @param LanguageRepository $languages Language registry.
	 */
	public function __construct( LanguageRepository $languages ) {
		$this->languages = $languages;
	}

	/**
	 * Resolve the raw attribute value to a query target.
	 *
	 * @param string|null $raw_scope              Raw `wakalangLanguageScope` value.
	 * @param string      $current_language_code  The caller's current language.
	 * @return string|null Null (no override), {@see self::ALL}, or a language code.
	 */
	public function resolve( $raw_scope, $current_language_code ) {
		$raw = (string) $raw_scope;

		if ( '' === $raw ) {
			return null;
		}

		if ( self::ALL === $raw ) {
			return self::ALL;
		}

		if ( 'current' === $raw ) {
			return (string) $current_language_code;
		}

		$language = $this->languages->get( $raw );
		if ( null !== $language && $language->is_enabled() ) {
			return $language->code();
		}

		return (string) $current_language_code;
	}
}
