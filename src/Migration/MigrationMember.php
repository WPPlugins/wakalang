<?php
/**
 * A normalised member of a migration source's translation group.
 *
 * @package WakaLang
 */

namespace WakaLang\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Normalises one raw relationship-group row from {@see MigrationSource::relationships()}
 * into typed fields, shared by {@see IntegrityChecker} and {@see UrlDiffBuilder} so both
 * read the loosely-typed member shape the same way.
 */
final class MigrationMember {

	/**
	 * 'post' or 'term'.
	 *
	 * @var string
	 */
	public $object_type;

	/**
	 * Post type or taxonomy.
	 *
	 * @var string
	 */
	public $object_subtype;

	/**
	 * Object id.
	 *
	 * @var int
	 */
	public $object_id;

	/**
	 * Language code.
	 *
	 * @var string
	 */
	public $language_code;

	/**
	 * Constructor.
	 *
	 * @param string $object_type    'post' or 'term'.
	 * @param string $object_subtype Post type or taxonomy.
	 * @param int    $object_id      Object id.
	 * @param string $language_code  Language code.
	 */
	private function __construct( $object_type, $object_subtype, $object_id, $language_code ) {
		$this->object_type    = $object_type;
		$this->object_subtype = $object_subtype;
		$this->object_id      = $object_id;
		$this->language_code  = $language_code;
	}

	/**
	 * Build from a raw relationship member row.
	 *
	 * @param array<string,mixed> $member Raw member row.
	 * @return self
	 */
	public static function from_row( array $member ) {
		return new self(
			isset( $member['object_type'] ) ? (string) $member['object_type'] : '',
			isset( $member['object_subtype'] ) ? (string) $member['object_subtype'] : '',
			isset( $member['object_id'] ) ? (int) $member['object_id'] : 0,
			isset( $member['language_code'] ) ? (string) $member['language_code'] : ''
		);
	}

	/**
	 * Whether this member carries enough identity to act on — mirrors the
	 * unsupported-member guard in {@see Migrator::import_relationships()}.
	 *
	 * @return bool
	 */
	public function is_identifiable() {
		return '' !== $this->object_type && $this->object_id > 0;
	}
}
