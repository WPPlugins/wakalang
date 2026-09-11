<?php
/**
 * Check: multilingual SEO output consistency (canonical / OG / Twitter / Schema).
 *
 * @package WakaLang
 */

namespace WakaLang\Diagnostics\Checks;

use WakaLang\Diagnostics\AbstractCheck;
use WakaLang\Diagnostics\Finding;
use WakaLang\Seo\SeoConsistencyStore;

defined( 'ABSPATH' ) || exit;

/**
 * "多言語SEO出力の整合性診断" (issue #289).
 *
 * WakaLang emits no canonical / Twitter Card / Schema.org tags of its own —
 * those come from WordPress core or an SEO plugin. `og:locale` /
 * `og:locale:alternate` are the one exception: {@see \WakaLang\Frontend\OpenGraphLocaleRenderer}
 * emits them itself when no SEO plugin is detected (Issue #711), which is what
 * keeps the analyzer's own og:locale findings at zero on a bare theme (the
 * acceptance criterion this issue introduced). This check performs
 * no I/O; it reads the last front-end observation recorded by
 * {@see \WakaLang\Seo\SeoConsistencyObserver} in the {@see SeoConsistencyStore}, so
 * it stays read-only and bounded (one option read) and every surface — the Tools
 * panel, WP-CLI, the ability and Site Health — reports the same observation.
 *
 * Each observed issue already carries the target URL, the detected value and the
 * expected value; this check maps them one-to-one onto {@see Finding}s, keeping
 * the canonical/OG severities the analyzer assigned.
 */
class SeoConsistencyCheck extends AbstractCheck {

	/**
	 * The observation store (read only).
	 *
	 * @var SeoConsistencyStore
	 */
	private $store;

	/**
	 * Constructor.
	 *
	 * @param SeoConsistencyStore $store Observation store.
	 */
	public function __construct( SeoConsistencyStore $store ) {
		$this->store = $store;
	}

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function id() {
		return 'seo_consistency';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label() {
		return __( 'SEO output consistency', 'wakalang' );
	}

	/**
	 * Run the check.
	 *
	 * @return Finding[]
	 */
	public function run() {
		$result = $this->store->cached();

		if ( null === $result ) {
			return array(
				$this->recommended(
					'not_observed',
					__( 'SEO output has not been observed yet', 'wakalang' ),
					__( 'Open WakaLang → Tools or Site Health in your browser so WakaLang can check that canonical, Open Graph, Twitter Card and Schema.org tags match each page language. Those screens read each language home page and record the result for every surface, including WP-CLI.', 'wakalang' )
				),
			);
		}

		$findings = array();
		foreach ( $this->issues( $result ) as $issue ) {
			$findings[] = $this->finding_from_issue( $issue );
		}

		return $this->problems_or_good(
			$findings,
			'consistent',
			__( 'SEO output matches each page language', 'wakalang' ),
			__( 'The last scan found canonical, Open Graph, Twitter Card and Schema.org tags consistent with each page language.', 'wakalang' )
		);
	}

	/**
	 * Flatten every page's issues from a cached scan result.
	 *
	 * @param array<string,mixed> $result Cached scan.
	 * @return array<int,array<string,string>>
	 */
	private function issues( array $result ) {
		$issues = array();

		if ( empty( $result['pages'] ) || ! is_array( $result['pages'] ) ) {
			return $issues;
		}

		foreach ( $result['pages'] as $page ) {
			if ( empty( $page['issues'] ) || ! is_array( $page['issues'] ) ) {
				continue;
			}

			foreach ( $page['issues'] as $issue ) {
				$issues[] = $issue;
			}
		}

		return $issues;
	}

	/**
	 * Map one self-describing analyzer issue onto a Finding.
	 *
	 * The analyzer owns the kind, label, message and severity, so this trusts the
	 * issue's severity (only critical/recommended are ever emitted) and merely
	 * tags the target URL.
	 *
	 * @param array<string,string> $issue Analyzer issue.
	 * @return Finding
	 */
	private function finding_from_issue( array $issue ) {
		$target = ! empty( $issue['target'] )
			? array(
				'type'  => 'url',
				'value' => (string) $issue['target'],
			)
			: null;

		$kind    = isset( $issue['kind'] ) ? (string) $issue['kind'] : 'seo_inconsistency';
		$label   = isset( $issue['label'] ) ? (string) $issue['label'] : __( 'SEO inconsistency', 'wakalang' );
		$message = isset( $issue['message'] ) ? (string) $issue['message'] : '';

		if ( Finding::CRITICAL === $issue['severity'] ) {
			return $this->critical( $kind, $label, $message, $target );
		}

		return $this->recommended( $kind, $label, $message, $target );
	}
}
