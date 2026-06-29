<?php
/**
 * Swaps the core/navigation block's ref to the current language's navigation.
 *
 * @package WakaLang
 */

namespace WakaLang\Frontend;

use WakaLang\Infrastructure\NavigationRefs;
use WakaLang\Infrastructure\Options;
use WakaLang\Language\LanguageContext;
use WakaLang\Language\LanguageRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Filters `render_block_data` so that, on a non-default-language request, every
 * `core/navigation` block that references a `wp_navigation` post the administrator
 * mapped renders the language's own navigation instead. This is the block-theme /
 * FSE counterpart of {@see MenuLocationFilter} (classic `theme_mod_nav_menu_locations`):
 * a block theme renders its menu through `core/navigation`, which that filter never
 * sees.
 *
 * `render_block_data` only fires for the top-level blocks handed to `render_block()`,
 * so the handler walks `innerBlocks` depth-first to also reach a navigation nested in
 * a group / row / header part. Mutating `attrs.ref` before the `WP_Block` is built
 * makes core ({@see render_block_core_navigation()}) load and render the mapped post.
 *
 * Only a ref that is a *source key* in the map is rewritten, in a single hop (never
 * chained), so a ref that is merely a target is left alone and there is no cycle. The
 * default language keeps the block's own ref; nothing is stored or swapped for it.
 *
 * Item URLs inside the swapped navigation are still localized by {@see BlockLinkFilter}
 * (`render_block`); this runs earlier (`render_block_data`) so the navigation is chosen
 * before its links are localized.
 *
 * Caching note (see docs/ARCHITECTURE.md): a full-page or block cache MUST key on the
 * URL language prefix, otherwise a cached `/en/` render could leak to `/ja/`.
 */
class NavigationRefFilter {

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
	 * Per-language navigation-ref assignment store.
	 *
	 * @var NavigationRefs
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
	 * @param NavigationRefs     $refs       Assignment store.
	 * @param Options            $options    Options gateway.
	 */
	public function __construct( LanguageContext $context, LanguageRepository $repository, NavigationRefs $refs, Options $options ) {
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
	 * Swap mapped `core/navigation` refs in a parsed block for the current language.
	 *
	 * @param mixed $parsed_block Parsed block array, or non-array.
	 * @return mixed The parsed block, with mapped refs swapped when applicable.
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

		// Re-check the language is enabled and non-default at read time: a language
		// disabled or removed after an assignment was saved leaves an inert entry,
		// which this guard ignores rather than acting on stale data.
		$language = $this->repository->get( $code );
		if ( null === $language || ! $language->is_enabled() || $language->is_default() ) {
			return $parsed_block;
		}

		$map = $this->refs->get_all();
		if ( empty( $map ) ) {
			return $parsed_block;
		}

		return $this->swap_refs( $parsed_block, $code, $map );
	}

	/**
	 * Recursively rewrite mapped core/navigation refs in a parsed block subtree.
	 *
	 * @param array<string,mixed>          $block Parsed block node.
	 * @param string                       $code  Current language code.
	 * @param array<int,array<string,int>> $map   Source ref => lang => target ref.
	 * @return array<string,mixed>
	 */
	private function swap_refs( array $block, $code, array $map ) {
		$name = isset( $block['blockName'] ) ? $block['blockName'] : '';

		if ( 'core/navigation' === $name && isset( $block['attrs']['ref'] ) ) {
			$ref = (int) $block['attrs']['ref'];

			// Single hop: only rewrite a ref that is a source key, never a target,
			// so there is no transitive chain and no cycle.
			if ( isset( $map[ $ref ][ $code ] ) && $map[ $ref ][ $code ] > 0 ) {
				$block['attrs']['ref'] = (int) $map[ $ref ][ $code ];
			}
		}

		if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
			foreach ( $block['innerBlocks'] as $index => $inner ) {
				if ( is_array( $inner ) ) {
					$block['innerBlocks'][ $index ] = $this->swap_refs( $inner, $code, $map );
				}
			}
		}

		return $block;
	}
}
