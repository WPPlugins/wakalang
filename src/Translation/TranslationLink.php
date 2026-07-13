<?php
/**
 * A single object's membership in a translation group (one table row).
 *
 * @package WakaLang
 */

namespace WakaLang\Translation;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable value object for one `wakalang_translations` row.
 *
 * Despite the spec name "translation group", a row represents ONE object's link
 * to a group (its language membership); a group is the set of rows sharing a
 * `group_id`. See docs/ARCHITECTURE.md.
 */
class TranslationLink {

	/**
	 * Row id (null until persisted).
	 *
	 * @var int|null
	 */
	private $id;

	/**
	 * Translation group id (UUID v4).
	 *
	 * @var string
	 */
	private $group_id;

	/**
	 * Object type (e.g. "post").
	 *
	 * @var string
	 */
	private $object_type;

	/**
	 * Object subtype (the WordPress post type), or null.
	 *
	 * @var string|null
	 */
	private $object_subtype;

	/**
	 * Object id (e.g. post id).
	 *
	 * @var int
	 */
	private $object_id;

	/**
	 * Language code of this object.
	 *
	 * @var string
	 */
	private $language_code;

	/**
	 * Source language code this was translated from, or null.
	 *
	 * @var string|null
	 */
	private $source_language_code;

	/**
	 * Translation status (default "manual").
	 *
	 * @var string
	 */
	private $translation_status;

	/**
	 * Hash of the source fields used for freshness checks, or null.
	 *
	 * @var string|null
	 */
	private $content_hash;

	/**
	 * Whether this translation needs an update from its source.
	 *
	 * @var bool
	 */
	private $needs_update;

	/**
	 * Timestamp when the update marker was set.
	 *
	 * @var string|null
	 */
	private $needs_update_since;

	/**
	 * Creation timestamp (GMT, "Y-m-d H:i:s").
	 *
	 * @var string
	 */
	private $created_at;

	/**
	 * Last-update timestamp (GMT, "Y-m-d H:i:s").
	 *
	 * @var string
	 */
	private $updated_at;

	/**
	 * Constructor.
	 *
	 * @param string      $group_id             Group id (UUID v4).
	 * @param string      $object_type          Object type.
	 * @param string|null $object_subtype       Object subtype (post type) or null.
	 * @param int         $object_id            Object id.
	 * @param string      $language_code        Language code.
	 * @param string|null $source_language_code Source language code or null.
	 * @param string      $translation_status   Status (default "manual").
	 * @param string|null $content_hash         Freshness hash or null.
	 * @param bool        $needs_update         Whether the row needs an update.
	 * @param string|null $needs_update_since   Marker timestamp or null.
	 * @param int|null    $id                   Row id (null until persisted).
	 * @param string      $created_at           Creation timestamp.
	 * @param string      $updated_at           Update timestamp.
	 */
	public function __construct(
		$group_id,
		$object_type,
		$object_subtype,
		$object_id,
		$language_code,
		$source_language_code,
		$translation_status = 'manual',
		$content_hash = null,
		$needs_update = false,
		$needs_update_since = null,
		$id = null,
		$created_at = '',
		$updated_at = ''
	) {
		$this->group_id             = (string) $group_id;
		$this->object_type          = (string) $object_type;
		$this->object_subtype       = ( null === $object_subtype || '' === $object_subtype ) ? null : (string) $object_subtype;
		$this->object_id            = (int) $object_id;
		$this->language_code        = (string) $language_code;
		$this->source_language_code = ( null === $source_language_code || '' === $source_language_code ) ? null : (string) $source_language_code;
		$this->translation_status   = '' === (string) $translation_status ? 'manual' : (string) $translation_status;
		$this->content_hash         = ( null === $content_hash || '' === $content_hash ) ? null : (string) $content_hash;
		$this->needs_update         = (bool) $needs_update;
		$this->needs_update_since   = ( null === $needs_update_since || '' === $needs_update_since ) ? null : (string) $needs_update_since;
		$this->id                   = ( null === $id ) ? null : (int) $id;
		$this->created_at           = (string) $created_at;
		$this->updated_at           = (string) $updated_at;
	}

	/**
	 * Build from a database row (all values arrive as strings).
	 *
	 * @param array<string,mixed> $row Database row.
	 * @return self
	 */
	public static function from_row( array $row ) {
		return new self(
			isset( $row['group_id'] ) ? $row['group_id'] : '',
			isset( $row['object_type'] ) ? $row['object_type'] : '',
			isset( $row['object_subtype'] ) ? $row['object_subtype'] : null,
			isset( $row['object_id'] ) ? $row['object_id'] : 0,
			isset( $row['language_code'] ) ? $row['language_code'] : '',
			isset( $row['source_language_code'] ) ? $row['source_language_code'] : null,
			isset( $row['translation_status'] ) ? $row['translation_status'] : 'manual',
			isset( $row['content_hash'] ) ? $row['content_hash'] : null,
			! empty( $row['needs_update'] ),
			isset( $row['needs_update_since'] ) ? $row['needs_update_since'] : null,
			isset( $row['id'] ) ? $row['id'] : null,
			isset( $row['created_at'] ) ? $row['created_at'] : '',
			isset( $row['updated_at'] ) ? $row['updated_at'] : ''
		);
	}

	/**
	 * Column => value map for $wpdb writes.
	 *
	 * Excludes id (AUTO_INCREMENT) and the timestamps (the repository stamps
	 * created_at/updated_at at write time).
	 *
	 * @return array<string,mixed>
	 */
	public function to_row() {
		return array(
			'group_id'             => $this->group_id,
			'object_type'          => $this->object_type,
			'object_subtype'       => $this->object_subtype,
			'object_id'            => $this->object_id,
			'language_code'        => $this->language_code,
			'source_language_code' => $this->source_language_code,
			'translation_status'   => $this->translation_status,
			'content_hash'         => $this->content_hash,
			'needs_update'         => $this->needs_update ? 1 : 0,
			'needs_update_since'   => $this->needs_update_since,
		);
	}

	/**
	 * Generate a fresh group id (UUID v4).
	 *
	 * @return string
	 */
	public static function new_group_id() {
		return wp_generate_uuid4();
	}

	/**
	 * Row id, or null when not yet persisted.
	 *
	 * @return int|null
	 */
	public function id() {
		return $this->id;
	}

	/**
	 * Translation group id.
	 *
	 * @return string
	 */
	public function group_id() {
		return $this->group_id;
	}

	/**
	 * Object type.
	 *
	 * @return string
	 */
	public function object_type() {
		return $this->object_type;
	}

	/**
	 * Object subtype (post type), or null.
	 *
	 * @return string|null
	 */
	public function object_subtype() {
		return $this->object_subtype;
	}

	/**
	 * Object id.
	 *
	 * @return int
	 */
	public function object_id() {
		return $this->object_id;
	}

	/**
	 * Language code.
	 *
	 * @return string
	 */
	public function language_code() {
		return $this->language_code;
	}

	/**
	 * Freshness content hash, or null before the first baseline save.
	 *
	 * @return string|null
	 */
	public function content_hash() {
		return $this->content_hash;
	}

	/**
	 * Whether this row needs a manual translation update.
	 *
	 * @return bool
	 */
	public function needs_update() {
		return $this->needs_update;
	}

	/**
	 * Marker timestamp, or null.
	 *
	 * @return string|null
	 */
	public function needs_update_since() {
		return $this->needs_update_since;
	}

	/**
	 * Source language code, or null.
	 *
	 * @return string|null
	 */
	public function source_language_code() {
		return $this->source_language_code;
	}

	/**
	 * Translation status.
	 *
	 * @return string
	 */
	public function translation_status() {
		return $this->translation_status;
	}

	/**
	 * Creation timestamp (GMT).
	 *
	 * @return string
	 */
	public function created_at() {
		return $this->created_at;
	}

	/**
	 * Update timestamp (GMT).
	 *
	 * @return string
	 */
	public function updated_at() {
		return $this->updated_at;
	}
}
