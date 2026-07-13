<?php
/**
 * Multilingual health report (shared by the ability and the WP-CLI doctor).
 *
 * @package WakaLang
 */

namespace WakaLang\Diagnostics;

use WakaLang\Language\LanguageRepository;
use WakaLang\Translation\CoverageReport;
use WakaLang\Translation\OrphanScanner;
use WakaLang\Translation\StaticFrontPageCoverage;

defined( 'ABSPATH' ) || exit;

/**
 * Computes the "WakaLang doctor" facts once, so the `wakalang/diagnose` ability
 * and the `wp wakalang doctor` command return the exact same shape (no drift).
 *
 * Facts only — counts and the default language. No upsell/"Pro" copy.
 */
class HealthReport {

	/**
	 * Untranslated-coverage report.
	 *
	 * @var CoverageReport
	 */
	private $coverage;

	/**
	 * Orphaned-link scanner.
	 *
	 * @var OrphanScanner
	 */
	private $orphans;

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $languages;

	/**
	 * Static front page / posts page translation coverage.
	 *
	 * @var StaticFrontPageCoverage
	 */
	private $static_front_page;

	/**
	 * Constructor.
	 *
	 * @param CoverageReport          $coverage          Untranslated-coverage report.
	 * @param OrphanScanner           $orphans           Orphaned-link scanner.
	 * @param LanguageRepository      $languages         Language registry.
	 * @param StaticFrontPageCoverage $static_front_page Static front page / posts page translation coverage.
	 */
	public function __construct( CoverageReport $coverage, OrphanScanner $orphans, LanguageRepository $languages, StaticFrontPageCoverage $static_front_page ) {
		$this->coverage          = $coverage;
		$this->orphans           = $orphans;
		$this->languages         = $languages;
		$this->static_front_page = $static_front_page;
	}

	/**
	 * Generate the health facts.
	 *
	 * @return array{default_language:string,enabled_languages:int,coverage:array<int,array{language:string,native_name:string,untranslated:int}>,links:array{total:int,orphaned:int},static_front_page:array{enabled:bool,missing:array<int,array{language:string,role:string}>}}
	 */
	public function generate() {
		$coverage = array();
		foreach ( $this->coverage->summary() as $row ) {
			$coverage[] = array(
				'language'     => $row['language']->code(),
				'native_name'  => $row['language']->native_name(),
				'untranslated' => (int) $row['count'],
			);
		}

		$report = $this->orphans->report();

		return array(
			'default_language'  => $this->languages->default_code(),
			'enabled_languages' => count( $this->languages->enabled() ),
			'coverage'          => $coverage,
			'links'             => array(
				'total'    => (int) $report['total'],
				'orphaned' => (int) $report['orphans'],
			),
			'static_front_page' => $this->static_front_page->summary(),
		);
	}
}
