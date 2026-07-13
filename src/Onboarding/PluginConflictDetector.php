<?php
/**
 * Detects other active multilingual plugins for the Safe Start wizard.
 *
 * @package WakaLang
 */

namespace WakaLang\Onboarding;

use WakaLang\Migration\MigrationSource;

defined( 'ABSPATH' ) || exit;

/**
 * Warns the Safe Start wizard about a multilingual plugin already managing
 * this site, so a competing URL/language scheme can be flagged before WakaLang
 * writes its own — never auto-migrated or auto-disabled (out of scope).
 *
 * Reuses the existing {@see MigrationSource} readers (Polylang, WPML) so
 * "is another multilingual plugin active" has one detection path, then adds a
 * lightweight presence check for plugins with no migration reader
 * (TranslatePress, Weglot) via well-known constants each defines on load.
 */
class PluginConflictDetector {

	/**
	 * Migration sources whose availability doubles as an activity signal.
	 *
	 * @var MigrationSource[]
	 */
	private $migration_sources;

	/**
	 * Constructor.
	 *
	 * @param MigrationSource[] $migration_sources Known migration sources (Polylang, WPML, …).
	 */
	public function __construct( array $migration_sources = array() ) {
		$this->migration_sources = $migration_sources;
	}

	/**
	 * The multilingual plugins currently active on this site.
	 *
	 * @return array<int,array{id:string,label:string}>
	 */
	public function detect() {
		$found = array();

		foreach ( $this->migration_sources as $source ) {
			if ( $source->is_available() ) {
				$found[] = array(
					'id'    => $source->id(),
					'label' => $source->label(),
				);
			}
		}

		foreach ( $this->other_plugins() as $id => $plugin ) {
			if ( ! empty( $plugin['detected'] ) ) {
				$found[] = array(
					'id'    => $id,
					'label' => $plugin['label'],
				);
			}
		}

		return $found;
	}

	/**
	 * Presence checks for multilingual plugins with no {@see MigrationSource}.
	 *
	 * Isolated in its own method (rather than inlined in {@see detect()}) so unit
	 * tests can override it with canned results, the same seam pattern as
	 * {@see \WakaLang\Infrastructure\NavigationRefDetector::parsed_block_lists()}.
	 *
	 * @return array<string,array{label:string,detected:bool}>
	 */
	protected function other_plugins() {
		return array(
			'translatepress' => array(
				'label'    => 'TranslatePress',
				'detected' => defined( 'TRP_PLUGIN_VERSION' ),
			),
			'weglot'         => array(
				'label'    => 'Weglot',
				'detected' => defined( 'WEGLOT_VERSION' ),
			),
		);
	}
}
