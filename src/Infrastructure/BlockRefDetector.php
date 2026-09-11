<?php
/**
 * Detects synced patterns and template parts the active block theme references.
 *
 * @package WakaLang
 */

namespace WakaLang\Infrastructure;

defined( 'ABSPATH' ) || exit;

/**
 * Scans the active block theme's templates and template parts for `core/block`
 * (`ref` → `wp_block`) and `core/template-part` (`slug`) references.
 *
 * Used to auto-populate the Settings "Block references by language" matrices
 * ({@see \WakaLang\Admin\Settings\MenuAssignmentRenderer}).
 */
class BlockRefDetector {

	/**
	 * Detect referenced pattern refs and template-part slugs.
	 *
	 * @return array{pattern_refs:array<int,int>,template_part_slugs:array<int,string>}
	 */
	public function detect() {
		$pattern_refs        = array();
		$template_part_slugs = array();

		foreach ( $this->parsed_block_lists() as $blocks ) {
			$this->collect( $blocks, $pattern_refs, $template_part_slugs );
		}

		return array(
			'pattern_refs'        => array_values( $pattern_refs ),
			'template_part_slugs' => array_keys( $template_part_slugs ),
		);
	}

	/**
	 * Parse every template / template-part content into blocks.
	 *
	 * @return array<int,array<int,array<string,mixed>>>
	 */
	protected function parsed_block_lists() {
		if ( ! function_exists( 'get_block_templates' ) || ! function_exists( 'parse_blocks' ) ) {
			return array();
		}

		$templates = array_merge(
			get_block_templates( array(), 'wp_template_part' ),
			get_block_templates( array(), 'wp_template' )
		);

		$lists = array();
		foreach ( $templates as $template ) {
			if ( empty( $template->content ) ) {
				continue;
			}
			$lists[] = parse_blocks( (string) $template->content );
		}

		return $lists;
	}

	/**
	 * Walk a parsed-block subtree, collecting pattern refs and part slugs.
	 *
	 * @param array<int,mixed>   $blocks              Parsed blocks.
	 * @param array<int,int>     $pattern_refs        Accumulator keyed by ref id.
	 * @param array<string,bool> $template_part_slugs Accumulator keyed by slug.
	 * @return void
	 */
	private function collect( array $blocks, array &$pattern_refs, array &$template_part_slugs ) {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}

			$name = isset( $block['blockName'] ) ? $block['blockName'] : '';
			if ( 'core/block' === $name ) {
				$ref = isset( $block['attrs']['ref'] ) ? (int) $block['attrs']['ref'] : 0;
				if ( $ref > 0 ) {
					$pattern_refs[ $ref ] = $ref;
				}
			}

			if ( 'core/template-part' === $name && isset( $block['attrs']['slug'] ) ) {
				$slug = sanitize_title( (string) $block['attrs']['slug'] );
				if ( '' !== $slug ) {
					$template_part_slugs[ $slug ] = true;
				}
			}

			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				$this->collect( $block['innerBlocks'], $pattern_refs, $template_part_slugs );
			}
		}
	}
}
