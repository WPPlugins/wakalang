<?php
/**
 * Detects which wp_navigation the site's core/navigation blocks actually reference.
 *
 * @package WakaLang
 */

namespace WakaLang\Infrastructure;

defined( 'ABSPATH' ) || exit;

/**
 * Scans the active block theme's templates and template parts for `core/navigation`
 * blocks and reports which `wp_navigation` posts they reference (`ref`), plus whether
 * any navigation block has no `ref` at all.
 *
 * This exists to surface a configuration mismatch in the "Block navigation by
 * language" settings: the per-language swap ({@see \WakaLang\Frontend\NavigationRefFilter})
 * only works when the navigation the header actually references equals the base
 * (default-language) navigation chosen in {@see NavigationRefs}. A ref the block
 * never references — or a ref-less inline navigation — silently breaks the feature,
 * and the settings screen cannot otherwise show it.
 *
 * The scan range mirrors the runtime filter, which rewrites every `core/navigation`
 * regardless of template area, so this looks at all templates and template parts (not
 * just the header) to avoid reporting a match the runtime would still get wrong.
 * `get_block_templates()` (WP 5.9+) merges theme-file templates (`templates/*.html`,
 * `parts/*.html`) with their DB-customised counterparts, so both are covered by one API.
 *
 * Known limit: a navigation nested inside a `core/block` (synced pattern) is not
 * expanded by {@see parse_blocks()} (it resolves at render time), so it is not detected.
 * This is rare and accepted.
 */
class NavigationRefDetector {

	/**
	 * Detect the navigation refs the site references and whether any are ref-less.
	 *
	 * @return array{refs:array<int,int>,has_refless:bool} `refs` is the de-duplicated
	 *         list of referenced wp_navigation ids; `has_refless` is true when a
	 *         `core/navigation` block with no `ref` exists.
	 */
	public function detect() {
		$refs    = array();
		$refless = false;

		foreach ( $this->parsed_block_lists() as $blocks ) {
			$this->collect( $blocks, $refs, $refless );
		}

		return array(
			'refs'        => array_values( $refs ),
			'has_refless' => $refless,
		);
	}

	/**
	 * Parse every template / template-part content into blocks.
	 *
	 * Isolated so the WordPress API glue (`get_block_templates` + `parse_blocks`) is the
	 * only part the unit tests stub out: they override this to inject parsed-block
	 * fixtures and exercise {@see detect()}'s aggregation directly. Returns an empty
	 * list on a classic theme (or pre-5.9 WordPress), so no notice is shown there.
	 *
	 * @return array<int,array<int,array<string,mixed>>> One parsed-block tree per template.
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
	 * Walk a parsed-block subtree, collecting navigation refs and the ref-less flag.
	 *
	 * @param array<int,mixed> $blocks  Parsed blocks (elements may be malformed, hence the guard).
	 * @param array<int,int>   $refs    Accumulator keyed by ref id, so duplicates collapse (by reference).
	 * @param bool             $refless Set true when a ref-less navigation is seen (by reference).
	 * @return void
	 */
	private function collect( array $blocks, array &$refs, &$refless ) {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}

			$name = isset( $block['blockName'] ) ? $block['blockName'] : '';
			if ( 'core/navigation' === $name ) {
				$ref = isset( $block['attrs']['ref'] ) ? (int) $block['attrs']['ref'] : 0;
				if ( $ref > 0 ) {
					$refs[ $ref ] = $ref;
				} else {
					$refless = true;
				}
			}

			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				$this->collect( $block['innerBlocks'], $refs, $refless );
			}
		}
	}
}
