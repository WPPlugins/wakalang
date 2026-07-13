<?php
/**
 * Contract for a single multilingual-diagnostic rule.
 *
 * @package WakaLang
 */

namespace WakaLang\Diagnostics;

defined( 'ABSPATH' ) || exit;

/**
 * A diagnostic check inspects one aspect of the multilingual setup and returns
 * zero or more {@see Finding}s.
 *
 * Every check MUST be read-only and bounded: it may read settings, options and
 * the (already bounded) coverage/orphan/front-page summaries, but it must never
 * write, and it must never trigger an unbounded per-post scan (issue #286
 * acceptance: "1000投稿規模でも無制限全件走査を1リクエストで行わない"). A check
 * SHOULD return a single {@see Finding::GOOD} finding when everything is healthy
 * so the report — and Site Health's "passed tests" list — is complete.
 */
interface CheckInterface {

	/**
	 * Stable slug identifying this check (also the Site Health test id suffix).
	 *
	 * @return string
	 */
	public function id();

	/**
	 * Human-readable heading for this check's group of findings.
	 *
	 * @return string
	 */
	public function label();

	/**
	 * Run the check.
	 *
	 * @return Finding[]
	 */
	public function run();
}
