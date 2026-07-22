<?php
/**
 * A migration source over already-normalised, in-memory relationship groups.
 *
 * @package WakaLang
 */

namespace WakaLang\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Adapts a plain array of translation groups to {@see MigrationSource}, so
 * relationships that were resolved elsewhere can be imported by the very same
 * {@see Migrator} walk the Polylang / WPML readers go through — same group
 * creation, same already-linked handling, same dry run, same counters.
 *
 * Used by {@see RelationshipTransfer} (issue #347), which resolves a WakaLang
 * relationship export's portable identities to local object ids and hands the
 * result over. Languages are intentionally empty: an export of
 * relationships never registers languages (the settings export owns those), so
 * an unregistered language is reported rather than silently created.
 */
class ArrayMigrationSource implements MigrationSource {

	/**
	 * Source id.
	 *
	 * @var string
	 */
	private $id;

	/**
	 * Human-readable label.
	 *
	 * @var string
	 */
	private $label;

	/**
	 * Normalised translation groups.
	 *
	 * @var array<int,array<int,array<string,mixed>>>
	 */
	private $relationships;

	/**
	 * Constructor.
	 *
	 * @param string                                    $id            Source id.
	 * @param string                                    $label         Human-readable label.
	 * @param array<int,array<int,array<string,mixed>>> $relationships Normalised groups.
	 */
	public function __construct( $id, $label, array $relationships ) {
		$this->id            = (string) $id;
		$this->label         = (string) $label;
		$this->relationships = $relationships;
	}

	/**
	 * {@inheritDoc}
	 */
	public function id() {
		return $this->id;
	}

	/**
	 * {@inheritDoc}
	 */
	public function label() {
		return $this->label;
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_available() {
		return true;
	}

	/**
	 * {@inheritDoc}
	 */
	public function languages() {
		return array();
	}

	/**
	 * {@inheritDoc}
	 */
	public function relationships() {
		return $this->relationships;
	}
}
