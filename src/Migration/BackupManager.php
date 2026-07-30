<?php
/**
 * Snapshots settings/language registry immediately before a cutover.
 *
 * @package WakaLang
 */

namespace WakaLang\Migration;

use WakaLang\Infrastructure\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Snapshots WakaLang's settings + language registry immediately before a
 * migration cutover, and restores them on request. This is the rollback path
 * for the part of a cutover WakaLang can undo mechanically — the translation
 * links imported during the run are not tracked for automated rollback (see
 * {@see CutoverGuard}'s rollback report).
 */
class BackupManager {

	/**
	 * Option name the latest snapshot is stored under (single slot: one backup
	 * at a time, taken immediately before each cutover run).
	 */
	const OPTION = 'wakalang_migration_backup';

	/**
	 * Options gateway.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Constructor.
	 *
	 * @param Options|null $options Options gateway.
	 */
	public function __construct( ?Options $options = null ) {
		$this->options = $options ? $options : new Options();
	}

	/**
	 * Snapshot the current settings + language registry and persist it.
	 *
	 * @return array<string,mixed>|\WP_Error The stored snapshot, or an error when it could not be persisted.
	 */
	public function backup() {
		$snapshot = array(
			'created_at' => function_exists( 'current_time' ) ? current_time( 'mysql', true ) : gmdate( 'Y-m-d H:i:s' ),
			'settings'   => $this->options->get_settings(),
			'languages'  => $this->options->get_languages(),
		);

		// Not autoloaded: a maintenance snapshot, read only around a cutover.
		if ( ! update_option( self::OPTION, $snapshot, false ) ) {
			return new \WP_Error(
				'wakalang_migration_backup_failed',
				__( 'The pre-cutover backup could not be saved. No migration changes were made.', 'wakalang' )
			);
		}

		return $snapshot;
	}

	/**
	 * The most recent backup, or null when none exists.
	 *
	 * @return array<string,mixed>|null
	 */
	public function latest() {
		$stored = get_option( self::OPTION, null );

		return ( is_array( $stored ) && isset( $stored['settings'], $stored['languages'] ) ) ? $stored : null;
	}

	/**
	 * Restore settings + language registry from the latest backup.
	 *
	 * @return bool Whether a backup existed and was restored.
	 */
	public function restore() {
		$snapshot = $this->latest();

		if ( null === $snapshot ) {
			return false;
		}

		$this->options->update_settings( $snapshot['settings'] );
		$this->options->update_languages( $snapshot['languages'] );

		return true;
	}
}
