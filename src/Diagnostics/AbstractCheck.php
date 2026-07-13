<?php
/**
 * Base class for diagnostic checks with Finding factory helpers.
 *
 * @package WakaLang
 */

namespace WakaLang\Diagnostics;

defined( 'ABSPATH' ) || exit;

/**
 * Removes the per-finding boilerplate of stamping the owning check id/label onto
 * every {@see Finding}. Concrete checks call {@see self::critical()} /
 * {@see self::recommended()} / {@see self::good()} instead of constructing
 * Finding directly.
 */
abstract class AbstractCheck implements CheckInterface {

	/**
	 * Build a critical finding for this check.
	 *
	 * @param string                    $id      Finding slug.
	 * @param string                    $label   Short headline.
	 * @param string                    $message Evidence.
	 * @param array<string,string>|null $target  Optional target.
	 * @param array<string,string>|null $fix     Optional fix pointer.
	 * @return Finding
	 */
	protected function critical( $id, $label, $message, $target = null, $fix = null ) {
		return $this->finding( Finding::CRITICAL, $id, $label, $message, $target, $fix );
	}

	/**
	 * Build a recommended finding for this check.
	 *
	 * @param string                    $id      Finding slug.
	 * @param string                    $label   Short headline.
	 * @param string                    $message Evidence.
	 * @param array<string,string>|null $target  Optional target.
	 * @param array<string,string>|null $fix     Optional fix pointer.
	 * @return Finding
	 */
	protected function recommended( $id, $label, $message, $target = null, $fix = null ) {
		return $this->finding( Finding::RECOMMENDED, $id, $label, $message, $target, $fix );
	}

	/**
	 * Build a healthy ("good") finding for this check.
	 *
	 * A "good" finding also carries purely informational guidance (there is no
	 * separate "informational" severity), so it optionally accepts a target/fix
	 * pointer just like the problem factories.
	 *
	 * @param string                    $id      Finding slug.
	 * @param string                    $label   Short headline.
	 * @param string                    $message Evidence.
	 * @param array<string,string>|null $target  Optional target.
	 * @param array<string,string>|null $fix     Optional fix pointer.
	 * @return Finding
	 */
	protected function good( $id, $label, $message, $target = null, $fix = null ) {
		return $this->finding( Finding::GOOD, $id, $label, $message, $target, $fix );
	}

	/**
	 * Return the collected problem findings, or a single healthy finding when
	 * none were found — the common tail of a check that accumulates problems.
	 *
	 * @param Finding[] $findings Problem findings collected so far.
	 * @param string    $id       Healthy-finding slug.
	 * @param string    $label    Healthy-finding headline.
	 * @param string    $message  Healthy-finding evidence.
	 * @return Finding[]
	 */
	protected function problems_or_good( array $findings, $id, $label, $message ) {
		return empty( $findings ) ? array( $this->good( $id, $label, $message ) ) : $findings;
	}

	/**
	 * Construct a finding, stamping this check's id and label.
	 *
	 * @param string                    $severity Severity constant.
	 * @param string                    $id       Finding slug.
	 * @param string                    $label    Short headline.
	 * @param string                    $message  Evidence.
	 * @param array<string,string>|null $target   Optional target.
	 * @param array<string,string>|null $fix      Optional fix pointer.
	 * @return Finding
	 */
	private function finding( $severity, $id, $label, $message, $target = null, $fix = null ) {
		return new Finding( $severity, $this->id(), $this->label(), $id, $label, $message, $target, $fix );
	}
}
