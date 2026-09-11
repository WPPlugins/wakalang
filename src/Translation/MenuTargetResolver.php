<?php
/**
 * Per-language link-target resolution for the menu-sync tools (Issue #716).
 *
 * @package WakaLang
 */

namespace WakaLang\Translation;

use WakaLang\Language\LanguageRepository;
use WakaLang\Routing\LinkLocalizer;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves the target-language version of one source menu item / navigation
 * block link, for the Tools "Menu sync" services.
 *
 * Two kinds of resolution:
 * - Object links (`post_type` / `taxonomy` menu items, navigation blocks that
 *   reference a post id): the translation group's member in the target
 *   language. A missing translation returns 0 — the caller keeps the source
 *   object, and the front-end filters apply the configured `fallback_mode`
 *   at render time (a generated link can never be "hidden", mirroring
 *   {@see \WakaLang\Translation\TranslationUrlFilter}).
 * - Custom-link URLs: the same exclusion policy + prefix swap the front-end
 *   localizer applies, via {@see LinkLocalizer::localize_prefix()} so the
 *   batch sync stays filter-free and deterministic.
 */
class MenuTargetResolver {

	/**
	 * Translation links repository.
	 *
	 * @var TranslationRepository
	 */
	private $translations;

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $languages;

	/**
	 * Localizer (exclusion policy + prefix swap, without object filters).
	 *
	 * @var LinkLocalizer
	 */
	private $localizer;

	/**
	 * Constructor.
	 *
	 * @param TranslationRepository $translations Translation links repository.
	 * @param LanguageRepository    $languages    Language registry.
	 * @param LinkLocalizer         $localizer    URL localizer (prefix path only).
	 */
	public function __construct( TranslationRepository $translations, LanguageRepository $languages, LinkLocalizer $localizer ) {
		$this->translations = $translations;
		$this->languages    = $languages;
		$this->localizer    = $localizer;
	}

	/**
	 * The target-language member of an object's translation group, or 0.
	 *
	 * @param string $object_type Object type (`post` or `term`).
	 * @param int    $object_id   Source object id.
	 * @param string $code        Target language code.
	 * @return int Positive target object id, or 0 when unlinked or missing.
	 */
	public function target_object_id( $object_type, $object_id, $code ) {
		$object_id = (int) $object_id;
		$code      = (string) $code;

		if ( $object_id <= 0 || '' === $code ) {
			return 0;
		}

		$link = $this->translations->find_for_object( (string) $object_type, $object_id );

		if ( null === $link ) {
			return 0;
		}

		$target = $this->translations->find_in_group_by_language( $link->group_id(), (string) $object_type, $code );

		if ( null === $target || $target->object_id() === $object_id ) {
			return 0;
		}

		return $target->object_id();
	}

	/**
	 * Prefix-swap an internal custom-link URL to a language, or leave it alone.
	 *
	 * External links, anchors, mailto:, reserved paths and already-prefixed
	 * URLs are returned unchanged by {@see LinkLocalizer}'s exclusion policy.
	 *
	 * @param string $url  Source URL.
	 * @param string $code Target language code.
	 * @return string
	 */
	public function localize_url( $url, $code ) {
		return $this->localizer->localize_prefix( (string) $url, (string) $code );
	}

	/**
	 * The enabled, non-default language codes a sync may target.
	 *
	 * @param array<int,mixed> $requested Requested language codes (raw form input).
	 * @return array<int,string> Allowlisted codes, intersected with enabled
	 *                           non-default languages, de-duplicated.
	 */
	public function filter_target_codes( array $requested ) {
		$default = $this->languages->default_code();

		$codes = array();
		foreach ( $requested as $code ) {
			$code = sanitize_key( is_scalar( $code ) ? (string) $code : '' );

			if ( '' === $code || $code === $default || isset( $codes[ $code ] ) ) {
				continue;
			}

			$language = $this->languages->get( $code );

			if ( null === $language || ! $language->is_enabled() ) {
				continue;
			}

			$codes[ $code ] = true;
		}

		return array_keys( $codes );
	}
}
