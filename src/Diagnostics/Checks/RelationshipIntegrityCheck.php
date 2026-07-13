<?php
/**
 * Check: orphaned translation links (deleted objects).
 *
 * @package WakaLang
 */

namespace WakaLang\Diagnostics\Checks;

use WakaLang\Diagnostics\AbstractCheck;
use WakaLang\Diagnostics\Finding;
use WakaLang\Translation\OrphanScanner;

defined( 'ABSPATH' ) || exit;

/**
 * "孤立グループ、重複言語、削除済みobject" (issue #286).
 *
 * A translation link that points at a post or term that no longer exists leaves
 * a group referencing a deleted object, which breaks switcher/hreflang
 * resolution. Wraps the read-only {@see OrphanScanner::report()} (a bounded scan
 * of the translation table, not a per-post walk) and points at the Tools cleanup.
 * Same-language duplicates are prevented by the table's unique key, so they
 * cannot occur here.
 */
class RelationshipIntegrityCheck extends AbstractCheck {

	/**
	 * Orphaned-link scanner.
	 *
	 * @var OrphanScanner
	 */
	private $orphans;

	/**
	 * Constructor.
	 *
	 * @param OrphanScanner $orphans Orphaned-link scanner.
	 */
	public function __construct( OrphanScanner $orphans ) {
		$this->orphans = $orphans;
	}

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function id() {
		return 'relationship_integrity';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label() {
		return __( 'Translation relationships', 'wakalang' );
	}

	/**
	 * Run the check.
	 *
	 * @return Finding[]
	 */
	public function run() {
		$report   = $this->orphans->report();
		$orphaned = (int) $report['orphans'];

		if ( $orphaned < 1 ) {
			return array(
				$this->good(
					'no_orphans',
					__( 'No orphaned translation links', 'wakalang' ),
					__( 'Every translation link points at a post or term that still exists.', 'wakalang' )
				),
			);
		}

		return array(
			$this->recommended(
				'orphaned_links',
				__( 'Some translation links are orphaned', 'wakalang' ),
				sprintf(
					/* translators: 1: orphaned link count, 2: total link count. */
					__( '%1$d of %2$d translation links point at a post or term that no longer exists. Clean them up so switcher and hreflang resolution stays correct.', 'wakalang' ),
					$orphaned,
					(int) $report['total']
				),
				array(
					'type'  => 'count',
					'value' => (string) $orphaned,
				),
				array(
					'label' => __( 'Open Translation records', 'wakalang' ),
					'url'   => admin_url( 'admin.php?page=wakalang-tools&tab=records' ),
				)
			),
		);
	}
}
