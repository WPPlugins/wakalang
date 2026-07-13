<?php
/**
 * Diagnostics ability (multilingual health) for the AI-native surface.
 *
 * @package WakaLang
 */

namespace WakaLang\Abilities;

use WakaLang\Diagnostics\HealthReport;
use WakaLang\Diagnostics\MultilingualDoctor;

defined( 'ABSPATH' ) || exit;

/**
 * Registers `wakalang/diagnose` — the "WakaLang doctor" health audit.
 *
 * Read-only and **facts only** (per-language untranslated counts, orphaned link
 * counts, the default language, the enabled-language count). It must never carry
 * upsell/"Pro" copy: the free-plugin boundary forbids it and the package hygiene
 * scan only catches verbatim strings, so this is enforced by review and by
 * {@see \WakaLang\Tests\Unit\Abilities\DiagnosticsAbilitiesTest}.
 *
 * The facts are computed by {@see HealthReport} (shared with the `wp wakalang
 * doctor` command so the two surfaces never drift). The data path runs
 * `get_post_types()` via CoverageReport, so it relies on the request being on or
 * after `init`; ability execution always happens after `init`.
 */
class DiagnosticsAbilities {

	use AbilitySupport;

	/**
	 * Health-fact generator.
	 *
	 * @var HealthReport
	 */
	private $health;

	/**
	 * Multilingual doctor rule engine (severity / evidence / fix findings).
	 *
	 * @var MultilingualDoctor
	 */
	private $doctor;

	/**
	 * Constructor.
	 *
	 * @param HealthReport       $health Health-fact generator.
	 * @param MultilingualDoctor $doctor Multilingual doctor rule engine.
	 */
	public function __construct( HealthReport $health, MultilingualDoctor $doctor ) {
		$this->health = $health;
		$this->doctor = $doctor;
	}

	/**
	 * Register the diagnostics ability.
	 *
	 * @param callable $register Ability registrar (`wp_register_ability`-compatible).
	 * @return void
	 */
	public function register( callable $register ) {
		call_user_func( $register, 'wakalang/diagnose', $this->diagnose_ability() );
	}

	/**
	 * Definition for `wakalang/diagnose` (manage_options, read-only, not public).
	 *
	 * @return array<string,mixed>
	 */
	private function diagnose_ability() {
		$health = $this->health;
		$doctor = $this->doctor;

		return array(
			'label'               => __( 'Diagnose multilingual health', 'wakalang' ),
			'description'         => __( 'Report untranslated coverage per language, orphaned translation links, the default language, and the Multilingual Doctor findings (hreflang, canonical, indexing, sitemaps, menus, front page, locales) with severity and a fix pointer. Read-only.', 'wakalang' ),
			'category'            => AbilityRegistrar::CATEGORY,
			'permission_callback' => $this->require_capability( 'manage_options' ),
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'default_language'  => array( 'type' => 'string' ),
					'enabled_languages' => array( 'type' => 'integer' ),
					'coverage'          => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'language'     => array( 'type' => 'string' ),
								'native_name'  => array( 'type' => 'string' ),
								'untranslated' => array( 'type' => 'integer' ),
							),
						),
					),
					'links'             => array(
						'type'       => 'object',
						'properties' => array(
							'total'    => array( 'type' => 'integer' ),
							'orphaned' => array( 'type' => 'integer' ),
						),
					),
					'static_front_page' => array(
						'type'       => 'object',
						'properties' => array(
							'enabled' => array( 'type' => 'boolean' ),
							'missing' => array(
								'type'  => 'array',
								'items' => array(
									'type'       => 'object',
									'properties' => array(
										'language' => array( 'type' => 'string' ),
										'role'     => array( 'type' => 'string' ),
									),
								),
							),
						),
					),
					'findings'          => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'id'          => array( 'type' => 'string' ),
								'severity'    => array( 'type' => 'string' ),
								'check'       => array( 'type' => 'string' ),
								'check_label' => array( 'type' => 'string' ),
								'label'       => array( 'type' => 'string' ),
								'message'     => array( 'type' => 'string' ),
								'target'      => array( 'type' => 'object' ),
								'fix'         => array( 'type' => 'object' ),
							),
						),
					),
				),
			),
			'execute_callback'    => static function ( $input = null ) use ( $health, $doctor ) {
				unset( $input );

				$data             = $health->generate();
				$data['findings'] = $doctor->to_array();

				return $data;
			},
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array( 'readonly' => true ),
			),
		);
	}
}
