<?php
/**
 * The Multilingual Doctor: runs every diagnostic check and orders the findings.
 *
 * @package WakaLang
 */

namespace WakaLang\Diagnostics;

defined( 'ABSPATH' ) || exit;

/**
 * The single shared source of multilingual diagnostics (issue #286).
 *
 * The admin Tools screen, WP-CLI (`wp wakalang doctor`), the `wakalang/diagnose`
 * ability and WordPress Site Health all read their findings from this one
 * instance, so the surfaces can never drift (acceptance: "管理画面、WP-CLI、
 * Abilities の診断結果が同じサービスから生成される").
 *
 * Every wired {@see CheckInterface} is read-only and bounded; the Doctor merely
 * flattens and severity-orders their findings (critical first, healthy last).
 */
class MultilingualDoctor {

	/**
	 * Ordered list of checks.
	 *
	 * @var CheckInterface[]
	 */
	private $checks;

	/**
	 * Memoised, severity-ordered findings for this request, or null before the
	 * first {@see self::run()}.
	 *
	 * @var Finding[]|null
	 */
	private $findings = null;

	/**
	 * Constructor.
	 *
	 * @param CheckInterface[] $checks Checks to run, in display order.
	 */
	public function __construct( array $checks ) {
		$this->checks = $checks;
	}

	/**
	 * Run every check and return all findings, most severe first.
	 *
	 * Bucketing by severity keeps the order stable across PHP versions (the 7.4
	 * floor predates PHP 8.0's stable `usort`): findings keep their check/emit
	 * order within one severity. Memoised — the checks execute at most once per
	 * request, so {@see self::to_array()}/{@see self::summary()} and the four
	 * consumer surfaces share a single pass (some checks read the DB).
	 *
	 * @return Finding[]
	 */
	public function run() {
		if ( null !== $this->findings ) {
			return $this->findings;
		}

		$buckets = array(
			Finding::CRITICAL    => array(),
			Finding::RECOMMENDED => array(),
			Finding::GOOD        => array(),
		);

		foreach ( $this->checks as $check ) {
			foreach ( $check->run() as $finding ) {
				$buckets[ $finding->severity() ][] = $finding;
			}
		}

		$this->findings = array_merge( $buckets[ Finding::CRITICAL ], $buckets[ Finding::RECOMMENDED ], $buckets[ Finding::GOOD ] );

		return $this->findings;
	}

	/**
	 * Serialise every finding for JSON / Abilities / CLI output.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function to_array() {
		return array_map(
			static function ( Finding $finding ) {
				return $finding->to_array();
			},
			$this->run()
		);
	}

	/**
	 * Severity counts + total for a compact overview.
	 *
	 * @return array{critical:int,recommended:int,good:int,total:int}
	 */
	public function summary() {
		$summary = array(
			Finding::CRITICAL    => 0,
			Finding::RECOMMENDED => 0,
			Finding::GOOD        => 0,
			'total'              => 0,
		);

		foreach ( $this->run() as $finding ) {
			$severity = $finding->severity();
			if ( isset( $summary[ $severity ] ) ) {
				++$summary[ $severity ];
			}
			++$summary['total'];
		}

		return $summary;
	}
}
