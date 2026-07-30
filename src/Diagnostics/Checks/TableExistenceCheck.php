<?php
/**
 * Check: the wakalang_translations table exists.
 *
 * @package WakaLang
 */

namespace WakaLang\Diagnostics\Checks;

use WakaLang\Diagnostics\AbstractCheck;
use WakaLang\Diagnostics\Finding;
use WakaLang\Infrastructure\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Detects the worst-case failure mode a translation table can have: not
 * existing at all (issue #446). Without the table, every read degrades to a
 * silent "translation-free site" instead of an error, so this is the one
 * check every other translation-relationship finding implicitly assumes has
 * already passed. A single, cheap `SHOW TABLES` probe — bounded regardless of
 * site size, unlike a per-post scan.
 */
class TableExistenceCheck extends AbstractCheck {

	/**
	 * WordPress database access.
	 *
	 * @var \wpdb
	 */
	private $wpdb;

	/**
	 * Constructor.
	 *
	 * @param \wpdb $wpdb WordPress database access.
	 */
	public function __construct( \wpdb $wpdb ) {
		$this->wpdb = $wpdb;
	}

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function id() {
		return 'table_existence';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label() {
		return __( 'Translation table', 'wakalang' );
	}

	/**
	 * Run the check.
	 *
	 * @return Finding[]
	 */
	public function run() {
		$table = Database::table( $this->wpdb );

		if ( Database::exists( $this->wpdb ) ) {
			return array(
				$this->good(
					'table_present',
					__( 'Translation table is present', 'wakalang' ),
					sprintf(
						/* translators: %s: database table name. */
						__( 'The %s table exists.', 'wakalang' ),
						$table
					)
				),
			);
		}

		return array(
			$this->critical(
				'table_missing',
				__( 'Translation table is missing', 'wakalang' ),
				sprintf(
					/* translators: %s: database table name. */
					__( 'The %s table could not be found. Every translation link is unreadable until it is restored — WakaLang attempts to recreate it automatically on the next admin page load.', 'wakalang' ),
					$table
				),
				array(
					'type'  => 'table',
					'value' => $table,
				)
			),
		);
	}
}
