<?php
/**
 * Assembles the MultilingualDoctor with its full set of checks.
 *
 * @package WakaLang
 */

namespace WakaLang\Diagnostics;

use WakaLang\Diagnostics\Checks\CanonicalCheck;
use WakaLang\Diagnostics\Checks\HreflangCheck;
use WakaLang\Diagnostics\Checks\LanguageAttributesCheck;
use WakaLang\Diagnostics\Checks\LocaleMismatchCheck;
use WakaLang\Diagnostics\Checks\MenuLanguageCheck;
use WakaLang\Diagnostics\Checks\RelationshipIntegrityCheck;
use WakaLang\Diagnostics\Checks\RootRedirectCacheCheck;
use WakaLang\Diagnostics\Checks\SearchVisibilityCheck;
use WakaLang\Diagnostics\Checks\SeoConsistencyCheck;
use WakaLang\Diagnostics\Checks\SitemapCheck;
use WakaLang\Diagnostics\Checks\StaticFrontPageCheck;
use WakaLang\Diagnostics\Checks\StringTranslationCheck;
use WakaLang\Diagnostics\Checks\TableExistenceCheck;
use WakaLang\Diagnostics\Checks\WpmlApiUsageCheck;
use WakaLang\Infrastructure\MenuLocations;
use WakaLang\Infrastructure\NavigationRefs;
use WakaLang\Infrastructure\Options;
use WakaLang\Language\LanguageRepository;
use WakaLang\Migration\WpmlApiUsageScanner;
use WakaLang\Seo\SeoConsistencyStore;
use WakaLang\Translation\OrphanScanner;
use WakaLang\Translation\StaticFrontPageCoverage;

defined( 'ABSPATH' ) || exit;

/**
 * The single place the Multilingual Doctor's check list is declared (issue #286).
 *
 * Building it here — rather than inline in {@see \WakaLang\Plugin} — keeps the
 * wiring one line at every call site and makes the full check set assertable in
 * a unit test. The checks map one-to-one onto the issue's diagnostic items and
 * are all read-only and bounded.
 */
class DoctorFactory {

	/**
	 * Build a doctor wired with every diagnostic check.
	 *
	 * @param \wpdb                    $wpdb              WordPress database access.
	 * @param LanguageRepository       $languages         Language registry.
	 * @param Options                  $options           Settings.
	 * @param OrphanScanner            $orphans           Orphaned-link scanner.
	 * @param StaticFrontPageCoverage  $static_front_page Static front/posts page coverage.
	 * @param MenuLocations            $menu_locations    Classic menu-location assignments.
	 * @param NavigationRefs           $navigation_refs   Block-navigation assignments.
	 * @param SeoConsistencyStore      $seo_store         SEO output observation store (read only).
	 * @param WpmlApiUsageScanner|null $wpml_api_scanner  Site-code WPML API scanner (W16); built from $wpdb when null.
	 * @return MultilingualDoctor
	 */
	public static function create( \wpdb $wpdb, LanguageRepository $languages, Options $options, OrphanScanner $orphans, StaticFrontPageCoverage $static_front_page, MenuLocations $menu_locations, NavigationRefs $navigation_refs, SeoConsistencyStore $seo_store, ?WpmlApiUsageScanner $wpml_api_scanner = null ) {
		$seo = new SeoEnvironment();

		return new MultilingualDoctor(
			array(
				// Listed first for display order only — MultilingualDoctor::run()
				// buckets by severity regardless of array order, so this does not
				// gate the checks below. It is still worth reading first: a missing
				// table makes TranslationRepository return an empty/no-op result
				// rather than an error, so every other check below reads that as
				// "nothing to report" instead of surfacing the real cause.
				new TableExistenceCheck( $wpdb ),
				new \WakaLang\Diagnostics\Checks\SourceFallbackCheck( $wpdb, $languages, $options ),
				new HreflangCheck( $languages, $options ),
				new CanonicalCheck( $seo ),
				new SearchVisibilityCheck(),
				new SitemapCheck( $seo, $options ),
				new MenuLanguageCheck( $languages, $options, $menu_locations, $navigation_refs ),
				new StaticFrontPageCheck( $static_front_page ),
				new RelationshipIntegrityCheck( $orphans ),
				new RootRedirectCacheCheck( $options ),
				new LocaleMismatchCheck( $languages ),
				new LanguageAttributesCheck( $languages ),
				new StringTranslationCheck( new StringTranslationEnvironment() ),
				new SeoConsistencyCheck( $seo_store ),
				new WpmlApiUsageCheck( $wpml_api_scanner ? $wpml_api_scanner : new WpmlApiUsageScanner( $wpdb ), $options ),
			)
		);
	}
}
