<?php
/**
 * Check: language locales vs the installed WordPress locales.
 *
 * @package WakaLang
 */

namespace WakaLang\Diagnostics\Checks;

use WakaLang\Diagnostics\AbstractCheck;
use WakaLang\Diagnostics\Finding;
use WakaLang\Language\LanguageRepository;

defined( 'ABSPATH' ) || exit;

/**
 * "言語設定とWordPress localeの不整合" (issue #286).
 *
 * A WakaLang language whose `locale` is not actually installed cannot switch the
 * admin/theme/gettext strings for that language ({@see \WakaLang\Frontend\LocaleSwitcher}
 * feeds `determine_locale`), so visitors see English chrome around translated
 * content. Bounded: reads the language registry and the installed-locale list
 * only — no per-post work.
 */
class LocaleMismatchCheck extends AbstractCheck {

	/**
	 * Language registry.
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
	 * Slug.
	 *
	 * @return string
	 */
	public function id() {
		return 'locale_mismatch';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label() {
		return __( 'Language locales', 'wakalang' );
	}

	/**
	 * Run the check.
	 *
	 * @return Finding[]
	 */
	public function run() {
		$installed = array_merge( array( 'en_US' ), get_available_languages() );
		$findings  = array();
		$fix       = array(
			'label' => __( 'Open the Languages screen', 'wakalang' ),
			'url'   => admin_url( 'admin.php?page=wakalang' ),
		);

		foreach ( $this->languages->enabled() as $language ) {
			$locale = $language->locale();
			if ( '' === $locale || in_array( $locale, $installed, true ) ) {
				continue;
			}

			$findings[] = $this->recommended(
				'locale_not_installed',
				__( 'A language locale is not installed', 'wakalang' ),
				sprintf(
					/* translators: 1: language code, 2: locale. */
					__( 'Language "%1$s" uses locale "%2$s", which is not installed. Admin, theme and gettext strings fall back to English for this language.', 'wakalang' ),
					$language->code(),
					$locale
				),
				array(
					'type'  => 'language',
					'value' => $language->code(),
				),
				$fix
			);
		}

		$default = $this->languages->get_default();
		if ( null !== $default && '' !== $default->locale() && $default->locale() !== get_locale() ) {
			$findings[] = $this->recommended(
				'default_locale_differs',
				__( 'Default language locale differs from the site locale', 'wakalang' ),
				sprintf(
					/* translators: 1: default language locale, 2: WordPress site locale. */
					__( 'The default language locale ("%1$s") differs from the WordPress site language ("%2$s"). The default-language experience uses the site locale, not this value.', 'wakalang' ),
					$default->locale(),
					get_locale()
				),
				array(
					'type'  => 'setting',
					'value' => 'WPLANG',
				),
				array(
					'label' => __( 'Open General Settings', 'wakalang' ),
					'url'   => admin_url( 'options-general.php' ),
				)
			);
		}

		return $this->problems_or_good(
			$findings,
			'locales_installed',
			__( 'All language locales are installed', 'wakalang' ),
			__( 'Every enabled language uses an installed locale, so string translation can switch with the language.', 'wakalang' )
		);
	}
}
