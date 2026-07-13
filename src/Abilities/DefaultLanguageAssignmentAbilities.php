<?php
/**
 * Default-language assignment ability.
 *
 * @package WakaLang
 */

namespace WakaLang\Abilities;

use WakaLang\Application\DefaultLanguageAssignmentService;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the metadata-onboarding ability for existing content.
 */
class DefaultLanguageAssignmentAbilities {

	use AbilitySupport;

	/**
	 * Shared assignment service.
	 *
	 * @var DefaultLanguageAssignmentService
	 */
	private $service;

	/**
	 * Constructor.
	 *
	 * @param DefaultLanguageAssignmentService $service Shared assignment service.
	 */
	public function __construct( DefaultLanguageAssignmentService $service ) {
		$this->service = $service;
	}

	/**
	 * Register the ability.
	 *
	 * @param callable $register Ability registrar.
	 * @return void
	 */
	public function register( callable $register ) {
		call_user_func( $register, 'wakalang/assign-default-language', $this->ability() );
	}

	/**
	 * Definition for `wakalang/assign-default-language`.
	 *
	 * @return array<string,mixed>
	 */
	private function ability() {
		$service = $this->service;

		return array(
			'label'               => __( 'Assign the default language to existing content', 'wakalang' ),
			'description'         => __( 'Preview or assign the default language to published posts that do not have a WakaLang language row yet. This tags existing content; it does not translate content.', 'wakalang' ),
			'category'            => AbilityRegistrar::CATEGORY,
			'permission_callback' => $this->require_capability( 'manage_options' ),
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'dry_run' => array(
						'type'        => 'boolean',
						'default'     => true,
						'description' => __( 'Preview without writing (default true).', 'wakalang' ),
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => self::result_schema_properties(),
			),
			'execute_callback'    => static function ( $input = null ) use ( $service ) {
				$input   = is_array( $input ) ? $input : array();
				$dry_run = ! isset( $input['dry_run'] ) || ! empty( $input['dry_run'] );

				return $dry_run ? $service->preview() : $service->assign();
			},
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array( 'readonly' => false ),
			),
		);
	}

	/**
	 * JSON-schema property map for the service result.
	 *
	 * @return array<string,mixed>
	 */
	private static function result_schema_properties() {
		return array(
			'default_language' => array( 'type' => 'string' ),
			'total'            => array( 'type' => 'integer' ),
			'assigned'         => array( 'type' => 'integer' ),
			'skipped'          => array( 'type' => 'integer' ),
			'failed'           => array( 'type' => 'integer' ),
			'post_types'       => array( 'type' => 'array' ),
		);
	}
}
