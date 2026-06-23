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
	 * Constructor.
	 *
	 * @param CoverageReport     $coverage  Untranslated-coverage report.
	 * @param OrphanScanner      $orphans   Orphaned-link scanner.
	 * @param LanguageRepository $languages Language registry.
	 */
	public function __construct( CoverageReport $coverage, OrphanScanner $orphans, LanguageRepository $languages ) {
		$this->coverage  = $coverage;
		$this->orphans   = $orphans;
		$this->languages = $languages;
	}

	/**
	 * Generate the health facts.
	 *
	 * @return array{default_language:string,enabled_languages:int,coverage:array<int,array{language:string,native_name:string,untranslated:int}>,links:array{total:int,orphaned:int}}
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
		);
	}
}
