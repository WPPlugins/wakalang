<?php
/**
 * Migration abilities (import from Polylang / WPML) for the AI-native surface.
 *
 * @package WakaLang
 */

namespace WakaLang\Abilities;

use WakaLang\Migration\MigrationSource;
use WakaLang\Migration\Migrator;

defined( 'ABSPATH' ) || exit;

/**
 * Registers `wakalang/import-from-<source>` for each available migration source.
 *
 * Thin adapter over {@see Migrator}. An ability is only registered when its
 * source is actually present on the site (PRODUCT_SPEC: degrade safely / do not
 * register a surface for an absent source), so an agent never sees an import
 * ability it cannot run. Each ability defaults to a **dry run** (`dry_run: true`)
 * so a single call previews the plan without writing; passing `dry_run: false`
 * performs the import. Both are gated on `manage_options` and never MCP-public.
 * Every read/write is local — no external communication.
 */
class MigrationAbilities {

	use AbilitySupport;

	/**
	 * Import coordinator.
	 *
	 * @var Migrator
	 */
	private $migrator;

	/**
	 * Available migration sources, keyed by id.
	 *
	 * @var array<int,MigrationSource>
	 */
	private $sources;

	/**
	 * Constructor.
	 *
	 * @param Migrator                   $migrator Import coordinator.
	 * @param array<int,MigrationSource> $sources  Candidate migration sources.
	 */
	public function __construct( Migrator $migrator, array $sources ) {
		$this->migrator = $migrator;
		$this->sources  = $sources;
	}

	/**
	 * Register an import ability for each available source.
	 *
	 * @param callable $register Ability registrar (`wp_register_ability`-compatible).
	 * @return void
	 */
	public function register( callable $register ) {
		foreach ( $this->sources as $source ) {
			if ( ! $source->is_available() ) {
				continue;
			}

			call_user_func( $register, 'wakalang/import-from-' . $source->id(), $this->import_ability( $source ) );
		}
	}

	/**
	 * Definition for `wakalang/import-from-<source>` (manage_options, not public).
	 *
	 * @param MigrationSource $source Source to import from.
	 * @return array<string,mixed>
	 */
	private function import_ability( MigrationSource $source ) {
		$migrator = $this->migrator;

		return array(
			'label'               => sprintf(
				/* translators: %s: source plugin name (e.g. Polylang). */
				__( 'Import translations from %s', 'wakalang' ),
				$source->label()
			),
			'description'         => sprintf(
				/* translators: %s: source plugin name (e.g. Polylang). */
				__( 'Import language assignments and translation groups from %s into WakaLang. Defaults to a dry run that previews the plan without writing; pass dry_run=false to perform the import. Post content and slugs are never moved.', 'wakalang' ),
				$source->label()
			),
			'category'            => AbilityRegistrar::CATEGORY,
			'permission_callback' => $this->require_capability( 'manage_options' ),
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'dry_run'          => array(
						'type'        => 'boolean',
						'default'     => true,
						'description' => __( 'Preview the import without writing (default true).', 'wakalang' ),
					),
					'import_languages' => array(
						'type'        => 'boolean',
						'default'     => true,
						'description' => __( 'Also register the source plugin\'s languages (default true).', 'wakalang' ),
					),
					'limit'            => array(
						'type'        => 'integer',
						'description' => __( 'Maximum translation links to import in this run.', 'wakalang' ),
					),
				),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => self::result_schema_properties(),
			),
			'execute_callback'    => static function ( $input = null ) use ( $migrator, $source ) {
				$input = is_array( $input ) ? $input : array();

				$opts = array(
					'import_languages' => ! isset( $input['import_languages'] ) || ! empty( $input['import_languages'] ),
				);
				if ( isset( $input['limit'] ) ) {
					$opts['limit'] = (int) $input['limit'];
				}

				$dry_run = ! isset( $input['dry_run'] ) || ! empty( $input['dry_run'] );

				return $dry_run ? $migrator->plan( $source, $opts ) : $migrator->migrate( $source, $opts );
			},
			'meta'                => array(
				// A capable write surface (it can perform the import), so it is not
				// readonly; never MCP-public. The dry-run default keeps it safe by
				// default for conversational agents. Exposed on the core Abilities
				// REST API (#164) but still gated by the manage_options permission.
				'show_in_rest' => true,
				'annotations'  => array( 'readonly' => false ),
			),
		);
	}

	/**
	 * JSON-schema property map for a migration result.
	 *
	 * @return array<string,mixed>
	 */
	private static function result_schema_properties() {
		return array(
			'source'    => array( 'type' => 'string' ),
			'available' => array( 'type' => 'boolean' ),
			'executed'  => array( 'type' => 'boolean' ),
			'limit'     => array( 'type' => 'integer' ),
			'languages' => array( 'type' => 'object' ),
			'groups'    => array( 'type' => 'object' ),
			'links'     => array( 'type' => 'object' ),
		);
	}
}
