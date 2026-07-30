<?php
/**
 * Admin notice for a missing wakalang_translations table.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

use WakaLang\Infrastructure\Database;
use WakaLang\Infrastructure\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Surfaces a hard-to-miss warning when the `wakalang_translations` table is
 * missing (issue #446): without it, every translation link is unreadable and
 * the plugin silently behaves like a freshly installed, translation-free
 * site. The Multilingual Doctor and Site Health also report this (via
 * {@see \WakaLang\Diagnostics\Checks\TableExistenceCheck}), but a passive
 * `admin_notices` banner does not require an admin to go looking at either
 * screen.
 *
 * Table presence is probed live on every render rather than trusted from the
 * install-error option alone, so the notice disappears the instant the table
 * is confirmed present again — including the common case where
 * {@see Database::maybe_upgrade()} silently recreates it on this very
 * request's `admin_init`, before this notice even renders. When it does
 * appear, the table genuinely could not be (re)created, so the recorded
 * database error (if any) is shown to explain why.
 */
class TableInstallNotice {

	/**
	 * WordPress database access.
	 *
	 * @var \wpdb
	 */
	private $wpdb;

	/**
	 * Settings/state store (holds the last recorded install error, if any).
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Constructor.
	 *
	 * @param \wpdb   $wpdb    WordPress database access.
	 * @param Options $options Settings/state store.
	 */
	public function __construct( \wpdb $wpdb, Options $options ) {
		$this->wpdb    = $wpdb;
		$this->options = $options;
	}

	/**
	 * Hook into the admin.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_notices', array( $this, 'render' ) );
	}

	/**
	 * Render the notice when the table is confirmed missing.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( Database::exists( $this->wpdb ) ) {
			return;
		}

		$table = Database::table( $this->wpdb );
		$error = $this->options->get_table_install_error();

		echo '<div class="notice notice-error"><p>';
		printf(
			/* translators: %s: database table name, wrapped in <code>. */
			esc_html__( 'WakaLang: the %s database table is missing. Every translation link is unreadable until it is restored. WakaLang attempts to recreate it automatically on each admin page load — if this notice persists, check your database user\'s privileges or contact your host.', 'wakalang' ),
			'<code>' . esc_html( $table ) . '</code>'
		);

		if ( '' !== $error ) {
			echo ' ' . esc_html(
				sprintf(
					/* translators: %s: database error message. */
					__( 'Last database error: %s', 'wakalang' ),
					$error
				)
			);
		}

		echo '</p></div>';
	}
}
