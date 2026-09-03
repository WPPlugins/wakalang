<?php
/**
 * Check: language `<html>` attribute configuration.
 *
 * @package WakaLang
 */

namespace WakaLang\Diagnostics\Checks;

use WakaLang\Diagnostics\AbstractCheck;
use WakaLang\Diagnostics\Finding;
use WakaLang\Language\LanguageRepository;
use WakaLang\Language\TextDirection;

defined( 'ABSPATH' ) || exit;

/**
 * "言語ごとの lang / dir 属性の設定" (Issue #707).
 *
 * {@see \WakaLang\Frontend\LanguageAttributesFilter} always renders a correct
 * `<html lang>`/`dir` regardless of the findings below — this check surfaces
 * registry hygiene an admin may still want to fix: a blank `locale` (a bare
 * language code is valid but less precise than a full locale tag), a `code`
 * whose primary language subtag disagrees with its own `locale` (a likely
 * copy-paste mistake), and a configured `text_direction` whose *resolved*
 * value contradicts what the code/locale's script would suggest (an explicit
 * override fighting the language's own script). Bounded: reads the language
 * registry only.
 */
class LanguageAttributesCheck extends AbstractCheck {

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
		return 'language_attributes';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label() {
		return __( 'Language attributes', 'wakalang' );
	}

	/**
	 * Run the check.
	 *
	 * @return Finding[]
	 */
	public function run() {
		$findings = array();
		$fix      = array(
			'label' => __( 'Open the Languages screen', 'wakalang' ),
			'url'   => admin_url( 'admin.php?page=wakalang' ),
		);

		foreach ( $this->languages->enabled() as $language ) {
			$locale = $language->locale();

			if ( '' === $locale ) {
				$findings[] = $this->recommended(
					'language_locale_empty',
					__( 'A language has no locale', 'wakalang' ),
					sprintf(
						/* translators: %s: language code. */
						__( 'Language "%s" has no locale configured. Its `<html lang>` falls back to the bare language code instead of a full locale tag.', 'wakalang' ),
						$language->code()
					),
					array(
						'type'  => 'language',
						'value' => $language->code(),
					),
					$fix
				);
			} else {
				// Only meaningful with a locale to compare against — skip for a
				// blank locale (already flagged above) rather than comparing
				// against an empty subtag. The direction check below has no such
				// dependency and still runs regardless.
				$code_subtag   = TextDirection::primary_subtag( '', $language->code() );
				$locale_subtag = TextDirection::primary_subtag( $locale, '' );

				if ( '' !== $code_subtag && '' !== $locale_subtag && $code_subtag !== $locale_subtag ) {
					$findings[] = $this->recommended(
						'language_lang_mismatch',
						__( 'A language code and locale disagree', 'wakalang' ),
						sprintf(
							/* translators: 1: language code, 2: locale. */
							__( 'Language "%1$s" uses locale "%2$s", whose primary language subtag does not match the code. Double-check this is not a copy-paste mistake.', 'wakalang' ),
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
			}

			$declared = TextDirection::resolve( $language );
			$expected = TextDirection::for_language( $language );

			if ( $declared !== $expected ) {
				$findings[] = $this->recommended(
					'language_direction_mismatch',
					__( 'A language direction may be misconfigured', 'wakalang' ),
					sprintf(
						/* translators: 1: language code, 2: configured direction, 3: expected direction. */
						__( 'Language "%1$s" is configured to render "%2$s", but its code/locale suggests "%3$s". Content may render in the wrong direction.', 'wakalang' ),
						$language->code(),
						$declared,
						$expected
					),
					array(
						'type'  => 'language',
						'value' => $language->code(),
					),
					$fix
				);
			}
		}

		return $this->problems_or_good(
			$findings,
			'language_attributes_ok',
			__( 'Language attributes are configured correctly', 'wakalang' ),
			__( 'Every enabled language has a locale, an agreeing code/locale pair, and a text direction that matches its code/locale.', 'wakalang' )
		);
	}
}
