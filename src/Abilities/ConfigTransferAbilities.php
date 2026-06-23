<?php
/**
 * Configuration export / import abilities (settings + language registry JSON).
 *
 * @package WakaLang
 */

namespace WakaLang\Abilities;

use WakaLang\Infrastructure\SettingsTransfer;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Registers `wakalang/export-config` and `wakalang/import-config`.
 *
 * Thin adapters over {@see SettingsTransfer}. Export is **allow-listed** (only
 * known WakaLang setting/language keys), so a portable config can never carry a
 * Pro add-on's keys. Both abilities are gated on `manage_options` and never
 * MCP-public.
 */
class ConfigTransferAbilities {

	use AbilitySupport;

	/**
	 * Settings/languages transfer service.
	 *
	 * @var SettingsTransfer
	 */
	private $transfer;

	/**
	 * Constructor.
	 *
	 * @param SettingsTransfer $transfer Settings/languages transfer service.
	 */
	public function __construct( SettingsTransfer $transfer ) {
		$this->transfer = $transfer;
	}

	/**
	 * Register the config-transfer abilities.
	 *
	 * @param callable $register Ability registrar (`wp_register_ability`-compatible).
	 * @return void
	 */
	public function register( callable $register ) {
		call_user_func( $register, 'wakalang/export-config', $this->export_ability() );
		call_user_func( $register, 'wakalang/import-config', $this->import_ability() );
	}

	/**
	 * Definition for `wakalang/export-config` (manage_options, read-only, not public).
	 *
	 * @return array<string,mixed>
	 */
	private function export_ability() {
		$transfer = $this->transfer;

		return array(
			'label'               => __( 'Export configuration', 'wakalang' ),
			'description'         => __( 'Export the WakaLang settings and language registry as a portable configuration.', 'wakalang' ),
			'category'            => AbilityRegistrar::CATEGORY,
			'permission_callback' => $this->require_capability( 'manage_options' ),
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => self::config_schema_properties(),
			),
			'execute_callback'    => static function ( $input = null ) use ( $transfer ) {
				unset( $input );

				return $transfer->export();
			},
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array( 'readonly' => true ),
			),
		);
	}

	/**
	 * Definition for `wakalang/import-config` (manage_options, write, not public).
	 *
	 * @return array<string,mixed>
	 */
	private function import_ability() {
		$transfer = $this->transfer;

		return array(
			'label'               => __( 'Import configuration', 'wakalang' ),
			'description'         => __( 'Restore WakaLang settings and languages from a previously exported configuration.', 'wakalang' ),
			'category'            => AbilityRegistrar::CATEGORY,
			'permission_callback' => $this->require_capability( 'manage_options' ),
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'config' => array(
						'type'        => 'object',
						'description' => __( 'A configuration previously returned by export-config.', 'wakalang' ),
					),
				),
				'required'             => array( 'config' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'imported' => array( 'type' => 'boolean' ),
				),
			),
			'execute_callback'    => static function ( $input = null ) use ( $transfer ) {
				$input  = is_array( $input ) ? $input : array();
				$config = isset( $input['config'] ) && is_array( $input['config'] ) ? $input['config'] : null;

				if ( null === $config ) {
					return new WP_Error( 'wakalang_invalid_config', __( 'No configuration was provided.', 'wakalang' ) );
				}

				$ok = $transfer->import_array( $config );
				if ( ! $ok ) {
					return new WP_Error( 'wakalang_invalid_config', __( 'The configuration was not a valid WakaLang export.', 'wakalang' ) );
				}

				return array( 'imported' => true );
			},
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array( 'readonly' => false ),
			),
		);
	}

	/**
	 * JSON-schema property map for an exported configuration.
	 *
	 * @return array<string,mixed>
	 */
	private static function config_schema_properties() {
		return array(
			'format'    => array( 'type' => 'string' ),
			'version'   => array( 'type' => 'string' ),
			'settings'  => array( 'type' => 'object' ),
			'languages' => array( 'type' => 'array' ),
		);
	}
}
