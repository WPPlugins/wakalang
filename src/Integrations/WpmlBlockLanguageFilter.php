<?php
/**
 * Shows a block only in the language WPML limited it to.
 *
 * @package WakaLang
 */

namespace WakaLang\Integrations;

use WakaLang\Frontend\FrontRequestGuard;
use WakaLang\Language\LanguageContext;

defined( 'ABSPATH' ) || exit;

/**
 * WPML block visibility per language, kept after a migration (W19).
 *
 * WPML lets an editor display a block on one language only and stores the
 * choice in the block's attributes (`"wpml_language":"ja"`). Sites use it to
 * keep one block per language side by side, for example a footer block widget
 * holding a Japanese, a Chinese and an English address group. Without WPML the
 * attribute means nothing and every language shows all of them.
 *
 * Part of the WPML compatibility layer ({@see WpmlCompatLayer}), so it runs only
 * while that layer runs (setting `wpml_compat`). It hooks `pre_render_block`:
 * a block whose `wpml_language` names another language renders as an empty
 * string before WordPress renders it or its inner blocks, so a hidden parent
 * hides its children and their assets are not enqueued. Every block renderer
 * goes through `render_block()`, so post content, reusable (synced) blocks,
 * block widgets and template parts are covered. Blocks without the attribute,
 * or with `all`, are not touched: the filter never changes the bytes of a block
 * it keeps (see MarkdownBlockNonInterferenceTest). Front-end requests only: the
 * block editor and its REST previews still show every block.
 */
class WpmlBlockLanguageFilter {

	use FrontRequestGuard;

	/**
	 * Current language context.
	 *
	 * @var LanguageContext
	 */
	private $context;

	/**
	 * Constructor.
	 *
	 * @param LanguageContext $context Current language context.
	 */
	public function __construct( LanguageContext $context ) {
		$this->context = $context;
	}

	/**
	 * Register the filter (front-end requests only).
	 *
	 * @return void
	 */
	public function register() {
		if ( ! $this->is_front_request() ) {
			return;
		}

		add_filter( 'pre_render_block', array( $this, 'filter' ), 10, 2 );
	}

	/**
	 * Short-circuit a block limited to another language.
	 *
	 * @param string|null $pre_render   The pre-rendered content (null: render normally).
	 * @param mixed       $parsed_block The parsed block.
	 * @return string|null An empty string to hide the block, else $pre_render unchanged.
	 */
	public function filter( $pre_render, $parsed_block ) {
		if ( null !== $pre_render ) {
			return $pre_render;
		}

		if ( ! is_array( $parsed_block ) || ! isset( $parsed_block['attrs'] ) || ! is_array( $parsed_block['attrs'] ) || ! array_key_exists( WpmlLanguageVisibility::KEY, $parsed_block['attrs'] ) ) {
			return $pre_render;
		}

		if ( WpmlLanguageVisibility::is_visible( $parsed_block['attrs'][ WpmlLanguageVisibility::KEY ], (string) $this->context->get_current_language() ) ) {
			return $pre_render;
		}

		return '';
	}
}
