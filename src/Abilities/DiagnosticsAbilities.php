<?php
/**
 * Diagnostics ability (multilingual health) for the AI-native surface.
 *
 * @package WakaLang
 */

namespace WakaLang\Abilities;

use WakaLang\Diagnostics\HealthReport;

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
	 * Constructor.
	 *
	 * @param HealthReport $health Health-fact generator.
	 */
	public function __construct( HealthReport $health ) {
		$this->health = $health;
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

		return array(
			'label'               => __( 'Diagnose multilingual health', 'wakalang' ),
			'description'         => __( 'Report untranslated coverage per language, orphaned translation links, and the default language. Read-only.', 'wakalang' ),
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
				),
			),
			'execute_callback'    => static function ( $input = null ) use ( $health ) {
				unset( $input );

				return $health->generate();
			},
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array( 'readonly' => true ),
			),
		);
	}
}
