<?php
/**
 * Settings abilities (get / update) for the AI-native surface.
 *
 * @package WakaLang
 */

namespace WakaLang\Abilities;

use WakaLang\Infrastructure\Options;
use WakaLang\Infrastructure\SettingsSchema;
use WakaLang\Schema\UiSchemaOption;

defined( 'ABSPATH' ) || exit;

/**
 * Registers `wakalang/get-settings` and `wakalang/update-settings`.
 *
 * The headline "conversational configuration" surface. `update-settings` routes
 * through {@see Options::patch_settings()} so a partial update never silently
 * resets the keys it does not mention.
 */
class SettingsAbilities {

	use AbilitySupport;

	/**
	 * Options gateway.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Constructor.
	 *
	 * @param Options $options Options gateway.
	 */
	public function __construct( Options $options ) {
		$this->options = $options;
	}

	/**
	 * Register the settings abilities.
	 *
	 * @param callable $register Ability registrar (`wp_register_ability`-compatible).
	 * @return void
	 */
	public function register( callable $register ) {
		call_user_func( $register, 'wakalang/get-settings', $this->get_ability() );
		call_user_func( $register, 'wakalang/update-settings', $this->update_ability() );
	}

	/**
	 * Definition for `wakalang/get-settings` (manage_options, read-only, not public).
	 *
	 * @return array<string,mixed>
	 */
	private function get_ability() {
		$options = $this->options;

		return array(
			'label'               => __( 'Get settings', 'wakalang' ),
			'description'         => __( 'Read the current WakaLang multilingual settings and the Content schema declarations.', 'wakalang' ),
			'category'            => AbilityRegistrar::CATEGORY,
			'permission_callback' => $this->require_capability( 'manage_options' ),
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => self::output_properties(),
			),
			'execute_callback'    => static function ( $input = null ) use ( $options ) {
				unset( $input );

				$result            = $options->get_settings();
				$result['content_schema'] = UiSchemaOption::read();

				return $result;
			},
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array( 'readonly' => true ),
			),
		);
	}

	/**
	 * Definition for `wakalang/update-settings` (manage_options, not public).
	 *
	 * @return array<string,mixed>
	 */
	private function update_ability() {
		$options = $this->options;

		return array(
			'label'               => __( 'Update settings', 'wakalang' ),
			'description'         => __( 'Change one or more WakaLang settings, or the Content schema field policies. Keys you omit keep their current values.', 'wakalang' ),
			'category'            => AbilityRegistrar::CATEGORY,
			'permission_callback' => $this->require_capability( 'manage_options' ),
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => self::input_properties(),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => self::output_properties(),
			),
			'execute_callback'    => static function ( $input = null ) use ( $options ) {
				$schema = is_array( $input ) && array_key_exists( 'content_schema', $input ) ? $input['content_schema'] : null;
				unset( $input['content_schema'] );

				if ( is_array( $schema ) ) {
					UiSchemaOption::update( $schema );
				}

				$options->patch_settings( is_array( $input ) ? $input : array() );

				$result            = $options->get_settings();
				$result['content_schema'] = UiSchemaOption::read();

				return $result;
			},
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array( 'readonly' => false ),
			),
		);
	}

	/**
	 * The output-schema properties: the scalar settings plus the Content schema.
	 *
	 * @return array<string,mixed>
	 */
	private static function output_properties() {
		$properties                   = SettingsSchema::json_schema_properties();
		$properties['content_schema'] = UiSchemaOption::json_schema();

		return $properties;
	}

	/**
	 * The input schema properties: the same keys as the output (a partial
	 * settings patch may include the Content schema declarations).
	 *
	 * @return array<string,mixed>
	 */
	private static function input_properties() {
		$properties                   = SettingsSchema::json_schema_properties();
		$properties['content_schema'] = UiSchemaOption::json_schema();

		return $properties;
	}
}
