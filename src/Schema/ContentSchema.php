<?php
/**
 * The resolved, immutable content schema consumed at draft-copy time.
 *
 * @package WakaLang
 */

namespace WakaLang\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * A validated, conflict-free view over the declared field rules. Undeclared
 * targets default to {@see FieldRule::ACTION_IGNORE}, so an empty schema copies
 * nothing beyond what a rule explicitly allows — the pre-schema behaviour is
 * reproduced by {@see self::built_in()}.
 */
class ContentSchema implements ContentSchemaProvider {

	/**
	 * Meta rules keyed by meta key.
	 *
	 * @var array<string,FieldRule>
	 */
	private $meta_rules = array();

	/**
	 * Block-attribute rules keyed by "<block>::<attribute>".
	 *
	 * @var array<string,FieldRule>
	 */
	private $block_rules = array();

	/**
	 * Diagnostic warnings gathered while resolving the schema.
	 *
	 * @var array<int,array<string,string>>
	 */
	private $warnings;

	/**
	 * Constructor.
	 *
	 * @param FieldRule[]                     $rules    Resolved rules (last write per identifier wins).
	 * @param array<int,array<string,string>> $warnings Diagnostic warnings.
	 */
	public function __construct( array $rules = array(), array $warnings = array() ) {
		foreach ( $rules as $rule ) {
			if ( FieldRule::KIND_BLOCK === $rule->kind() ) {
				$this->block_rules[ $rule->block_name() . '::' . $rule->attribute() ] = $rule;
			} else {
				$this->meta_rules[ (string) $rule->meta_key() ] = $rule;
			}
		}

		$this->warnings = array_values( $warnings );
	}

	/**
	 * The schema that reproduces the pre-schema draft-copy behaviour: the manual
	 * translation scaffold (featured image + page template) is copied, nothing else.
	 *
	 * @return self
	 */
	public static function built_in() {
		return new self( self::built_in_rules() );
	}

	/**
	 * The built-in default rules.
	 *
	 * @return FieldRule[]
	 */
	public static function built_in_rules() {
		return array(
			FieldRule::for_meta( '_thumbnail_id', FieldRule::ACTION_COPY, 'built-in' ),
			FieldRule::for_meta( '_wp_page_template', FieldRule::ACTION_COPY, 'built-in' ),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function content_schema() {
		return $this;
	}

	/**
	 * The action for a meta key; undeclared keys default to ignore.
	 *
	 * @param string $key Meta key.
	 * @return string
	 */
	public function meta_action( $key ) {
		$key = (string) $key;

		return isset( $this->meta_rules[ $key ] ) ? $this->meta_rules[ $key ]->action() : FieldRule::ACTION_IGNORE;
	}

	/**
	 * The action for a block attribute; undeclared attributes default to ignore.
	 *
	 * @param string $block     Block name.
	 * @param string $attribute Attribute name.
	 * @return string
	 */
	public function block_attribute_action( $block, $attribute ) {
		$id = (string) $block . '::' . (string) $attribute;

		return isset( $this->block_rules[ $id ] ) ? $this->block_rules[ $id ]->action() : FieldRule::ACTION_IGNORE;
	}

	/**
	 * The meta keys whose value should seed the draft (copy or translate-manually).
	 *
	 * @return string[]
	 */
	public function copyable_meta_keys() {
		$keys = array();
		foreach ( $this->meta_rules as $key => $rule ) {
			if ( $rule->copies() ) {
				$keys[] = $key;
			}
		}

		return $keys;
	}

	/**
	 * Diagnostic warnings gathered while resolving the schema.
	 *
	 * @return array<int,array<string,string>>
	 */
	public function warnings() {
		return $this->warnings;
	}

	/**
	 * A flat, diagnosable representation of the whole schema.
	 *
	 * @return array<string,mixed>
	 */
	public function to_array() {
		$meta = array();
		foreach ( $this->meta_rules as $key => $rule ) {
			$meta[ $key ] = $rule->to_array();
		}

		$blocks = array();
		foreach ( $this->block_rules as $id => $rule ) {
			$blocks[ $id ] = $rule->to_array();
		}

		return array(
			'post_meta'       => $meta,
			'block_attribute' => $blocks,
			'warnings'        => $this->warnings,
		);
	}
}
