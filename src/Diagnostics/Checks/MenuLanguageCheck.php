<?php
/**
 * Check: per-language menu / block-navigation assignment.
 *
 * @package WakaLang
 */

namespace WakaLang\Diagnostics\Checks;

use WakaLang\Diagnostics\AbstractCheck;
use WakaLang\Diagnostics\Finding;
use WakaLang\Infrastructure\MenuLocations;
use WakaLang\Infrastructure\NavigationRefs;
use WakaLang\Infrastructure\Options;
use WakaLang\Language\LanguageRepository;

defined( 'ABSPATH' ) || exit;

/**
 * "メニュー/FSE Navigationの別言語混在" (issue #286).
 *
 * Without per-language menu assignment (classic {@see MenuLocations} or block
 * {@see NavigationRefs}), every language renders the default language's menus, so
 * a visitor on `/en/` sees Japanese menu labels. Bounded: reads the two
 * assignment maps and the language registry — no menu-item walk.
 */
class MenuLanguageCheck extends AbstractCheck {

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $languages;

	/**
	 * Settings.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Classic menu-location assignments.
	 *
	 * @var MenuLocations
	 */
	private $menu_locations;

	/**
	 * Block-navigation assignments.
	 *
	 * @var NavigationRefs
	 */
	private $navigation_refs;

	/**
	 * Constructor.
	 *
	 * @param LanguageRepository $languages       Language registry.
	 * @param Options            $options         Settings.
	 * @param MenuLocations      $menu_locations  Classic menu-location assignments.
	 * @param NavigationRefs     $navigation_refs Block-navigation assignments.
	 */
	public function __construct( LanguageRepository $languages, Options $options, MenuLocations $menu_locations, NavigationRefs $navigation_refs ) {
		$this->languages       = $languages;
		$this->options         = $options;
		$this->menu_locations  = $menu_locations;
		$this->navigation_refs = $navigation_refs;
	}

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function id() {
		return 'menu_language';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label() {
		return __( 'Menu languages', 'wakalang' );
	}

	/**
	 * Run the check.
	 *
	 * @return Finding[]
	 */
	public function run() {
		$non_default = array_filter(
			$this->languages->enabled(),
			static function ( $language ) {
				return ! $language->is_default();
			}
		);

		$fix = array(
			'label' => __( 'Open the Navigation menus settings', 'wakalang' ),
			'url'   => admin_url( 'admin.php?page=wakalang-settings-menus' ),
		);

		if ( empty( $non_default ) ) {
			return array(
				$this->good(
					'single_language',
					__( 'Only one language is enabled', 'wakalang' ),
					__( 'There is no other language to assign a separate menu to.', 'wakalang' )
				),
			);
		}

		$settings = $this->options->get_settings();
		if ( empty( $settings['menu_assignment_enabled'] ) ) {
			return array(
				$this->recommended(
					'assignment_disabled',
					__( 'Per-language menu assignment is off', 'wakalang' ),
					__( 'Every language shows the default language\'s menus and block navigation, so menu labels stay in the default language on translated pages. Enable per-language menu assignment to fix this.', 'wakalang' ),
					array(
						'type'  => 'setting',
						'value' => 'menu_assignment_enabled',
					),
					$fix
				),
			);
		}

		$assigned = $this->assigned_codes();
		$findings = array();
		foreach ( $non_default as $language ) {
			if ( ! in_array( $language->code(), $assigned, true ) ) {
				$findings[] = $this->recommended(
					'language_unassigned',
					__( 'A language has no menu assignment', 'wakalang' ),
					sprintf(
						/* translators: %s: language code. */
						__( 'Language "%s" has no menu or block-navigation assignment, so it falls back to the default language\'s menu (mixed-language links).', 'wakalang' ),
						$language->code()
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
			'languages_assigned',
			__( 'Every language has a menu assignment', 'wakalang' ),
			__( 'Each enabled language has at least one per-language menu or block-navigation assignment.', 'wakalang' )
		);
	}

	/**
	 * The set of language codes that appear in either assignment map.
	 *
	 * @return array<int,string>
	 */
	private function assigned_codes() {
		$codes = array();

		foreach ( array( $this->menu_locations->get_all(), $this->navigation_refs->get_all() ) as $map ) {
			foreach ( $map as $by_language ) {
				foreach ( $by_language as $code => $target ) {
					if ( (int) $target > 0 ) {
						$codes[ $code ] = true;
					}
				}
			}
		}

		return array_keys( $codes );
	}
}
