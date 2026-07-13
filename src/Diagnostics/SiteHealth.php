<?php
/**
 * WordPress Site Health integration for the Multilingual Doctor.
 *
 * @package WakaLang
 */

namespace WakaLang\Diagnostics;

defined( 'ABSPATH' ) || exit;

/**
 * Surfaces the {@see MultilingualDoctor} findings on WordPress Site Health
 * (issue #286 acceptance: "WordPress Site Healthへ重大/推奨項目を表示する").
 *
 * One direct Site Health test is registered per diagnostic check; its status is
 * the worst severity among that check's findings (critical > recommended >
 * good), so problems land in the Critical / Recommended lists and healthy checks
 * in "Passed tests". A `debug_information` section adds the same facts to the
 * Info tab. Read-only throughout — the tests only read the doctor's findings.
 */
class SiteHealth {

	/**
	 * The shared multilingual doctor.
	 *
	 * @var MultilingualDoctor
	 */
	private $doctor;

	/**
	 * Findings grouped by check id, computed once per request.
	 *
	 * @var array<string,array{label:string,findings:Finding[]}>|null
	 */
	private $groups = null;

	/**
	 * Constructor.
	 *
	 * @param MultilingualDoctor $doctor Shared multilingual doctor.
	 */
	public function __construct( MultilingualDoctor $doctor ) {
		$this->doctor = $doctor;
	}

	/**
	 * Hook into Site Health.
	 *
	 * @return void
	 */
	public function register() {
		add_filter( 'site_status_tests', array( $this, 'add_tests' ) );
		add_filter( 'debug_information', array( $this, 'add_debug_information' ) );
	}

	/**
	 * Register one direct test per diagnostic check.
	 *
	 * @param mixed $tests Site Health test registry (filter input).
	 * @return array<string,mixed>
	 */
	public function add_tests( $tests ) {
		if ( ! is_array( $tests ) ) {
			$tests = array();
		}

		foreach ( $this->grouped() as $check_id => $group ) {
			$test_id = 'wakalang_' . $check_id;

			$tests['direct'][ $test_id ] = array(
				'label' => $group['label'],
				'test'  => function () use ( $check_id ) {
					return $this->test_result( $check_id );
				},
			);
		}

		return $tests;
	}

	/**
	 * Build the Site Health result for a single check's findings.
	 *
	 * @param string $check_id Check id.
	 * @return array<string,mixed>
	 */
	public function test_result( $check_id ) {
		$groups = $this->grouped();
		$group  = isset( $groups[ $check_id ] ) ? $groups[ $check_id ] : array(
			'label'    => $check_id,
			'findings' => array(),
		);

		$status   = $this->worst_status( $group['findings'] );
		$problems = array_filter(
			$group['findings'],
			static function ( Finding $finding ) {
				return $finding->is_problem();
			}
		);

		if ( empty( $problems ) ) {
			$description = '<p>' . esc_html( $this->first_message( $group['findings'], __( 'No issues detected.', 'wakalang' ) ) ) . '</p>';
			$actions     = '';
		} else {
			$description = $this->describe( $problems );
			$actions     = $this->actions( $problems );
		}

		return array(
			'label'       => $group['label'],
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'Multilingual', 'wakalang' ),
				// Finding severities are deliberately the same vocabulary as Site
				// Health statuses (critical/recommended/good), so a severity is
				// handed to `status` unchanged.
				'color' => Finding::GOOD === $status ? 'blue' : 'orange',
			),
			'description' => $description,
			'actions'     => $actions,
			'test'        => 'wakalang_' . $check_id,
		);
	}

	/**
	 * Add a WakaLang section to the Site Health Info tab.
	 *
	 * @param mixed $info Debug-information registry (filter input).
	 * @return array<string,mixed>
	 */
	public function add_debug_information( $info ) {
		if ( ! is_array( $info ) ) {
			$info = array();
		}

		$summary = $this->doctor->summary();
		$fields  = array(
			'critical'    => array(
				'label' => __( 'Critical findings', 'wakalang' ),
				'value' => (string) $summary['critical'],
			),
			'recommended' => array(
				'label' => __( 'Recommended findings', 'wakalang' ),
				'value' => (string) $summary['recommended'],
			),
		);

		foreach ( $this->doctor->run() as $index => $finding ) {
			if ( ! $finding->is_problem() ) {
				continue;
			}

			$fields[ 'finding_' . $index ] = array(
				'label' => $finding->check_label() . ': ' . $finding->label(),
				'value' => $finding->severity(),
			);
		}

		$info['wakalang'] = array(
			'label'       => __( 'WakaLang multilingual', 'wakalang' ),
			'description' => __( 'Multilingual Doctor findings (read-only diagnostics).', 'wakalang' ),
			'fields'      => $fields,
		);

		return $info;
	}

	/**
	 * Group the doctor's findings by owning check, preserving order.
	 *
	 * @return array<string,array{label:string,findings:Finding[]}>
	 */
	private function grouped() {
		if ( null !== $this->groups ) {
			return $this->groups;
		}

		$groups = array();
		foreach ( $this->doctor->run() as $finding ) {
			$check = $finding->check();
			if ( ! isset( $groups[ $check ] ) ) {
				$groups[ $check ] = array(
					'label'    => $finding->check_label(),
					'findings' => array(),
				);
			}
			$groups[ $check ]['findings'][] = $finding;
		}

		$this->groups = $groups;

		return $groups;
	}

	/**
	 * The most severe Site Health status among findings.
	 *
	 * @param Finding[] $findings Findings.
	 * @return string One of critical|recommended|good.
	 */
	private function worst_status( array $findings ) {
		$status = Finding::GOOD;
		foreach ( $findings as $finding ) {
			if ( Finding::weight( $finding->severity() ) < Finding::weight( $status ) ) {
				$status = $finding->severity();
			}
		}

		return $status;
	}

	/**
	 * The first finding's message, or a fallback.
	 *
	 * @param Finding[] $findings Findings.
	 * @param string    $fallback Fallback message.
	 * @return string
	 */
	private function first_message( array $findings, $fallback ) {
		foreach ( $findings as $finding ) {
			return $finding->to_array()['message'];
		}

		return $fallback;
	}

	/**
	 * Render problem findings as a description paragraph list.
	 *
	 * @param Finding[] $problems Problem findings.
	 * @return string
	 */
	private function describe( array $problems ) {
		$html = '';
		foreach ( $problems as $finding ) {
			$html .= '<p>' . esc_html( $finding->to_array()['message'] ) . '</p>';
		}

		return $html;
	}

	/**
	 * Render fix pointers as Site Health action links.
	 *
	 * @param Finding[] $problems Problem findings.
	 * @return string
	 */
	private function actions( array $problems ) {
		$seen = array();
		$html = '';
		foreach ( $problems as $finding ) {
			$data = $finding->to_array();
			if ( empty( $data['fix']['url'] ) || isset( $seen[ $data['fix']['url'] ] ) ) {
				continue;
			}
			$seen[ $data['fix']['url'] ] = true;

			$html .= sprintf(
				'<p><a href="%s">%s</a></p>',
				esc_url( $data['fix']['url'] ),
				esc_html( $data['fix']['label'] )
			);
		}

		return $html;
	}
}
