<?php
/**
 * Swaps core/block refs and core/template-part slugs per language.
 *
 * @package WakaLang
 */

namespace WakaLang\Frontend;

use WakaLang\Infrastructure\BlockRefs;
use WakaLang\Infrastructure\Options;
use WakaLang\Language\LanguageContext;
use WakaLang\Language\LanguageRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Filters `render_block_data` on non-default-language requests so synced patterns
 * (`core/block` → `wp_block`) and template parts (`core/template-part` slug)
 * render the language-specific counterpart configured in {@see BlockRefs}.
 *
 * Gated by the same `menu_assignment_enabled` toggle as classic menus and block
 * navigation ({@see NavigationRefFilter}).
 */
class BlockRefFilter {

	use FrontRequestGuard;

	/**
	 * Current-language context.
	 *
	 * @var LanguageContext
	 */
	private $context;

	/**
	 * Language registry (for the default-code check and enabled-state guard).
	 *
	 * @var LanguageRepository
	 */
	private $repository;

	/**
	 * Per-language block-ref assignment store.
	 *
	 * @var BlockRefs
	 */
	private $refs;

	/**
	 * Options gateway (for the feature toggle).
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Constructor.
	 *
	 * @param LanguageContext    $context    Current-language context.
	 * @param LanguageRepository $repository Language registry.
	 * @param BlockRefs          $refs       Assignment store.
	 * @param Options            $options    Options gateway.
	 */
	public function __construct( LanguageContext $context, LanguageRepository $repository, BlockRefs $refs, Options $options ) {
		$this->context    = $context;
		$this->repository = $repository;
		$this->refs       = $refs;
		$this->options    = $options;
	}

	/**
	 * Register the block-data filter (front-end requests only).
	 *
	 * @return void
	 */
	public function register() {
		if ( ! $this->is_front_request() ) {
			return;
		}

		add_filter( 'render_block_data', array( $this, 'filter' ), 10, 1 );
	}

	/**
	 * Swap mapped core/block refs and template-part slugs for the current language.
	 *
	 * @param mixed $parsed_block Parsed block array, or non-array.
	 * @return mixed The parsed block, with mapped refs/slugs swapped when applicable.
	 */
	public function filter( $parsed_block ) {
		if ( ! is_array( $parsed_block ) ) {
			return $parsed_block;
		}

		$settings = $this->options->get_settings();
		if ( empty( $settings['menu_assignment_enabled'] ) ) {
			return $parsed_block;
		}

		$code = $this->context->get_current_language();

		$language = $this->repository->get( $code );
		if ( null === $language || ! $language->is_enabled() || $language->is_default() ) {
			return $parsed_block;
		}

		$patterns = $this->refs->get_pattern_assignments();
		$parts    = $this->refs->get_part_assignments();
		if ( empty( $patterns ) && empty( $parts ) ) {
			return $parsed_block;
		}

		return $this->swap( $parsed_block, $code, $patterns, $parts );
	}

	/**
	 * Recursively rewrite mapped refs/slugs in a parsed block subtree.
	 *
	 * @param array<string,mixed>                $block    Parsed block node.
	 * @param string                             $code     Current language code.
	 * @param array<int,array<string,int>>       $patterns Pattern assignment map.
	 * @param array<string,array<string,string>> $parts    Part slug map.
	 * @return array<string,mixed>
	 */
	private function swap( array $block, $code, array $patterns, array $parts ) {
		$name = isset( $block['blockName'] ) ? $block['blockName'] : '';

		if ( 'core/block' === $name && isset( $block['attrs']['ref'] ) ) {
			$ref = (int) $block['attrs']['ref'];
			if ( isset( $patterns[ $ref ][ $code ] ) && $patterns[ $ref ][ $code ] > 0 ) {
				$block['attrs']['ref'] = (int) $patterns[ $ref ][ $code ];
			}
		}

		if ( 'core/template-part' === $name && isset( $block['attrs']['slug'] ) ) {
			$slug = sanitize_title( (string) $block['attrs']['slug'] );
			if ( '' !== $slug && isset( $parts[ $slug ][ $code ] ) ) {
				$target = sanitize_title( (string) $parts[ $slug ][ $code ] );
				if ( '' !== $target ) {
					$block['attrs']['slug'] = $target;
				}
			}
		}

		if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
			foreach ( $block['innerBlocks'] as $index => $inner ) {
				if ( is_array( $inner ) ) {
					$block['innerBlocks'][ $index ] = $this->swap( $inner, $code, $patterns, $parts );
				}
			}
		}

		return $block;
	}
}
