<?php
/**
 * Read-only site inspection for the Safe Start setup wizard.
 *
 * @package WakaLang
 */

namespace WakaLang\Onboarding;

use WakaLang\Infrastructure\NavigationRefDetector;
use WakaLang\Infrastructure\Options;
use WakaLang\Infrastructure\TranslatablePostTypes;
use WakaLang\Language\LanguageRepository;
use WakaLang\Translation\StaticFrontPageCoverage;

defined( 'ABSPATH' ) || exit;

/**
 * Gathers the facts the wizard's first step shows before anything is written:
 * whether the site already has WakaLang settings, its current language
 * registry and URL mode, how much existing content there is, whether a
 * static front page / classic menus / block navigation are in play, and
 * whether another multilingual plugin is already active.
 *
 * Every method here is read-only — {@see inspect()} calls no write API, so it
 * is safe to run on every visit to the wizard's scan step, including a
 * resumed or repeated run (issue #283 acceptance: "no DB / rewrite / post
 * writes before the final confirm").
 */
class SiteInspector {

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $languages;

	/**
	 * Options gateway.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Static front/posts page translation coverage.
	 *
	 * @var StaticFrontPageCoverage
	 */
	private $static_front_page;

	/**
	 * Block-theme navigation detector.
	 *
	 * @var NavigationRefDetector
	 */
	private $navigation;

	/**
	 * Other multilingual plugin detector.
	 *
	 * @var PluginConflictDetector
	 */
	private $conflicts;

	/**
	 * Translatable post type resolver.
	 *
	 * @var TranslatablePostTypes
	 */
	private $post_types;

	/**
	 * Constructor.
	 *
	 * @param LanguageRepository      $languages         Language registry.
	 * @param Options                 $options           Options gateway.
	 * @param StaticFrontPageCoverage $static_front_page Static front/posts page coverage.
	 * @param NavigationRefDetector   $navigation         Block-theme navigation detector.
	 * @param PluginConflictDetector  $conflicts          Other multilingual plugin detector.
	 * @param TranslatablePostTypes   $post_types         Translatable post type resolver.
	 */
	public function __construct(
		LanguageRepository $languages,
		Options $options,
		StaticFrontPageCoverage $static_front_page,
		NavigationRefDetector $navigation,
		PluginConflictDetector $conflicts,
		TranslatablePostTypes $post_types
	) {
		$this->languages         = $languages;
		$this->options           = $options;
		$this->static_front_page = $static_front_page;
		$this->navigation        = $navigation;
		$this->conflicts         = $conflicts;
		$this->post_types        = $post_types;
	}

	/**
	 * Inspect the site.
	 *
	 * @return array{
	 *     has_existing_settings:bool,
	 *     existing_languages:array<int,array<string,mixed>>,
	 *     current_url_mode:string,
	 *     conflicting_plugins:array<int,array{id:string,label:string}>,
	 *     content_counts:array<string,int>,
	 *     static_front_page:array{enabled:bool,missing:array<int,mixed>},
	 *     navigation:array{classic_menu_locations:int,block_navigation_refs:int}
	 * }
	 */
	public function inspect() {
		$navigation_detected = $this->navigation->detect();

		return array(
			'has_existing_settings' => $this->options->has_saved_settings(),
			'existing_languages'    => $this->languages->rows(),
			'current_url_mode'      => $this->options->url_mode(),
			'conflicting_plugins'   => $this->conflicts->detect(),
			'content_counts'        => $this->content_counts(),
			'static_front_page'     => $this->static_front_page->summary(),
			'navigation'            => array(
				'classic_menu_locations' => $this->classic_menu_location_count(),
				'block_navigation_refs'  => count( $navigation_detected['refs'] ),
			),
		);
	}

	/**
	 * Existing content counts (publish + draft) per translatable post type.
	 *
	 * @return array<string,int>
	 */
	private function content_counts() {
		$counts = array();
		foreach ( $this->post_types->all() as $post_type ) {
			$counts[ $post_type ] = $this->post_count( $post_type );
		}

		return $counts;
	}

	/**
	 * Publish + draft count for one post type.
	 *
	 * Isolated so unit tests can inject canned counts without a real content
	 * store, the same seam pattern as {@see NavigationRefDetector::parsed_block_lists()}.
	 *
	 * @param string $post_type Post type slug.
	 * @return int
	 */
	protected function post_count( $post_type ) {
		if ( ! function_exists( 'wp_count_posts' ) ) {
			return 0;
		}

		$counts = wp_count_posts( $post_type );

		$publish = isset( $counts->publish ) ? (int) $counts->publish : 0;
		$draft   = isset( $counts->draft ) ? (int) $counts->draft : 0;

		return $publish + $draft;
	}

	/**
	 * Number of theme-registered classic nav menu locations.
	 *
	 * Isolated for the same testability reason as {@see post_count()}. Classic
	 * themes have no {@see NavigationRefDetector} equivalent, so this mirrors
	 * the `get_registered_nav_menus()` read already used by
	 * `Admin\SettingsPage::render_menu_assignments_field()`.
	 *
	 * @return int
	 */
	protected function classic_menu_location_count() {
		if ( ! function_exists( 'get_registered_nav_menus' ) ) {
			return 0;
		}

		return count( get_registered_nav_menus() );
	}
}
