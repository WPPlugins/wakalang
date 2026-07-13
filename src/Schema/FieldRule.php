<?php
/**
 * One validated content-schema rule (immutable value object).
 *
 * @package WakaLang
 */

namespace WakaLang\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * A single declaration: how one post-meta key or block attribute is treated when
 * a translation draft is scaffolded.
 *
 * - `copy` — the value is language-neutral; duplicate it verbatim.
 * - `translate-manually` — the value is text to translate; seed the draft with
 *   the source value so a human edits it (Free never auto-translates).
 * - `ignore` — do not carry the value into the draft (the default for anything
 *   undeclared, and forced for sensitive keys).
 */
class FieldRule {

	const ACTION_COPY      = 'copy';
	const ACTION_TRANSLATE = 'translate-manually';
	const ACTION_IGNORE    = 'ignore';

	const KIND_META  = 'post_meta';
	const KIND_BLOCK = 'block_attribute';

	/**
	 * Target kind (post_meta | block_attribute).
	 *
	 * @var string
	 */
	private $kind;

	/**
	 * Declared action.
	 *
	 * @var string
	 */
	private $action;

	/**
	 * Who declared this rule (built-in | filter | wpml-config | ...).
	 *
	 * @var string
	 */
	private $origin;

	/**
	 * Optional value-type hint, or null when unspecified.
	 *
	 * @var string|null
	 */
	private $value_type;

	/**
	 * Post-meta key, for a meta rule.
	 *
	 * @var string|null
	 */
	private $meta_key;

	/**
	 * Block name, for a block-attribute rule.
	 *
	 * @var string|null
	 */
	private $block_name;

	/**
	 * Attribute name, for a block-attribute rule.
	 *
	 * @var string|null
	 */
	private $attribute;

	/**
	 * Constructor. Use the named factories rather than this directly.
	 *
	 * @param string      $kind       Target kind.
	 * @param string      $action     Declared action.
	 * @param string      $origin     Declaring source.
	 * @param string|null $value_type Optional value-type hint.
	 * @param string|null $meta_key   Meta key (meta rule).
	 * @param string|null $block_name Block name (block rule).
	 * @param string|null $attribute  Attribute name (block rule).
	 */
	private function __construct( $kind, $action, $origin, $value_type, $meta_key, $block_name, $attribute ) {
		$this->kind       = (string) $kind;
		$this->action     = (string) $action;
		$this->origin     = (string) $origin;
		$this->value_type = null !== $value_type ? (string) $value_type : null;
		$this->meta_key   = null !== $meta_key ? (string) $meta_key : null;
		$this->block_name = null !== $block_name ? (string) $block_name : null;
		$this->attribute  = null !== $attribute ? (string) $attribute : null;
	}

	/**
	 * Build a post-meta rule.
	 *
	 * @param string      $meta_key   Meta key.
	 * @param string      $action     Declared action.
	 * @param string      $origin     Declaring source.
	 * @param string|null $value_type Optional value-type hint.
	 * @return self
	 */
	public static function for_meta( $meta_key, $action, $origin = '', $value_type = null ) {
		return new self( self::KIND_META, $action, $origin, $value_type, $meta_key, null, null );
	}

	/**
	 * Build a block-attribute rule.
	 *
	 * @param string      $block_name Block name.
	 * @param string      $attribute  Attribute name.
	 * @param string      $action     Declared action.
	 * @param string      $origin     Declaring source.
	 * @param string|null $value_type Optional value-type hint.
	 * @return self
	 */
	public static function for_block_attribute( $block_name, $attribute, $action, $origin = '', $value_type = null ) {
		return new self( self::KIND_BLOCK, $action, $origin, $value_type, null, $block_name, $attribute );
	}

	/**
	 * A copy of this rule carrying a new action and origin (identity preserved).
	 *
	 * @param string $action New action.
	 * @param string $origin New declaring source.
	 * @return self
	 */
	public function with_action( $action, $origin ) {
		return new self( $this->kind, $action, $origin, $this->value_type, $this->meta_key, $this->block_name, $this->attribute );
	}

	/**
	 * Target kind.
	 *
	 * @return string
	 */
	public function kind() {
		return $this->kind;
	}

	/**
	 * Declared action.
	 *
	 * @return string
	 */
	public function action() {
		return $this->action;
	}

	/**
	 * Declaring source.
	 *
	 * @return string
	 */
	public function origin() {
		return $this->origin;
	}

	/**
	 * Optional value-type hint.
	 *
	 * @return string|null
	 */
	public function value_type() {
		return $this->value_type;
	}

	/**
	 * Meta key (meta rule) or null.
	 *
	 * @return string|null
	 */
	public function meta_key() {
		return $this->meta_key;
	}

	/**
	 * Block name (block rule) or null.
	 *
	 * @return string|null
	 */
	public function block_name() {
		return $this->block_name;
	}

	/**
	 * Attribute name (block rule) or null.
	 *
	 * @return string|null
	 */
	public function attribute() {
		return $this->attribute;
	}

	/**
	 * Whether this rule seeds the draft with the source value (copy or translate).
	 *
	 * @return bool
	 */
	public function copies() {
		return self::ACTION_COPY === $this->action || self::ACTION_TRANSLATE === $this->action;
	}

	/**
	 * Stable identity used to merge rules for the same target across sources.
	 *
	 * @return string
	 */
	public function identifier() {
		if ( self::KIND_BLOCK === $this->kind ) {
			return self::KIND_BLOCK . ':' . $this->block_name . '::' . $this->attribute;
		}

		return self::KIND_META . ':' . $this->meta_key;
	}

	/**
	 * A flat, diagnosable representation.
	 *
	 * @return array<string,string|null>
	 */
	public function to_array() {
		return array(
			'kind'       => $this->kind,
			'action'     => $this->action,
			'identifier' => $this->identifier(),
			'origin'     => $this->origin,
			'value_type' => $this->value_type,
		);
	}
}
