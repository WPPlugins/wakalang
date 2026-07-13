<?php
/**
 * Reports missing static front page / posts page translations.
 *
 * @package WakaLang
 */

namespace WakaLang\Translation;

use WakaLang\Language\LanguageRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Under a static front page (`show_on_front=page`), {@see \WakaLang\Frontend\StaticPageFilter}
 * deliberately keeps rendering the default language's page when a non-default
 * language has no translation of `page_on_front` / `page_for_posts` (backward
 * compatible; `fallback_mode` does not apply there). This surfaces that gap as
 * data for `Diagnostics\HealthReport` / `wp wakalang doctor`, instead of hiding
 * or redirecting anything on the front end.
 */
class StaticFrontPageCoverage {

	/**
	 * Translation target resolver.
	 *
	 * @var TranslationResolver
	 */
	private $resolver;

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $languages;

	/**
	 * Constructor.
	 *
	 * @param TranslationResolver $resolver  Translation target resolver.
	 * @param LanguageRepository  $languages Language registry.
	 */
	public function __construct( TranslationResolver $resolver, LanguageRepository $languages ) {
		$this->resolver  = $resolver;
		$this->languages = $languages;
	}

	/**
	 * Which enabled non-default languages are missing a translation of
	 * `page_on_front` / `page_for_posts`.
	 *
	 * @return array{enabled:bool,missing:array<int,array{language:string,role:string}>}
	 */
	public function summary() {
		if ( 'page' !== get_option( 'show_on_front' ) ) {
			return array(
				'enabled' => false,
				'missing' => array(),
			);
		}

		$default = $this->languages->default_code();
		$enabled = $this->languages->enabled();
		$missing = array();

		foreach ( $this->roles() as $role => $object_id ) {
			if ( $object_id <= 0 ) {
				continue;
			}

			foreach ( $enabled as $language ) {
				$code = $language->code();

				if ( $code === $default ) {
					continue;
				}

				if ( null === $this->resolver->resolve_object_id( 'post', $object_id, $code ) ) {
					$missing[] = array(
						'language' => $code,
						'role'     => $role,
					);
				}
			}
		}

		return array(
			'enabled' => true,
			'missing' => $missing,
		);
	}

	/**
	 * The configured front-page-role option values.
	 *
	 * @return array<string,int>
	 */
	private function roles() {
		return array(
			'page_on_front'  => (int) get_option( 'page_on_front' ),
			'page_for_posts' => (int) get_option( 'page_for_posts' ),
		);
	}
}
