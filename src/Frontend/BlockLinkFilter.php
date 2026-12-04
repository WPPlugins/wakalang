<?php
/**
 * Keeps block-theme / FSE navigation link URLs on the current language.
 *
 * @package WakaLang
 */

namespace WakaLang\Frontend;

use WakaLang\Blocks\TranslationUrlBinding;
use WakaLang\Language\LanguageContext;
use WakaLang\Routing\LinkLocalizer;

defined( 'ABSPATH' ) || exit;

/**
 * Filters `render_block` so the rendered `<a href>` of the core navigation
 * blocks (block themes / FSE) carries the current language prefix. The classic
 * counterpart is `MenuFilter` (`wp_nav_menu_objects`); a block theme renders its
 * menu through `core/navigation` instead, which `MenuFilter` never sees.
 *
 * An anchor that declares its own `hreflang` already names its destination
 * language (a language switcher, or a navigation item bound to
 * `wakalang/translation-url`), so it is left as it is. The bound item itself is
 * skipped too: its `hreflang` is added only after this filter runs.
 *
 * Only the outermost anchor's `href` attribute is rewritten — never a `<link>`,
 * `data-*` attribute, or an `href` embedded in JSON. The exclusion policy
 * (external hosts, `mailto:`, anchors, reserved paths, already-prefixed URLs)
 * lives in `LinkLocalizer`, so a link that classic `MenuFilter` and this filter
 * both touch (or a nested navigation block re-processed under its parent) is
 * idempotent: an already-prefixed URL is passed straight through.
 *
 * Caching note (see docs/ARCHITECTURE.md): a full-page or block cache MUST key on
 * the URL language prefix, otherwise a cached `/en/` render could leak to `/ja/`.
 */
class BlockLinkFilter {

	use FrontRequestGuard;

	/**
	 * Block types whose rendered links are localized by default.
	 *
	 * @var string[]
	 */
	private const DEFAULT_BLOCK_TYPES = array(
		'core/navigation',
		'core/navigation-link',
		'core/navigation-submenu',
		'core/page-list',
		'core/home-link',
	);

	/**
	 * Matches the `href` attribute of an `<a>` start tag (quoted value only).
	 *
	 * - `<a\b` matches `<a ` / `<a\t` / `<a>` but never `<area`/`<abbr`/`<link>`.
	 * - The lookahead skips a start tag carrying `hreflang` anywhere in it: that
	 *   anchor deliberately points at another language.
	 * - `[^>]*?` stays inside the start tag (cannot cross `>`), so an `href` in
	 *   element text or in a following `<link>` is out of reach.
	 * - `(?<![\w-])href` requires a non-word, non-hyphen char before `href`, so
	 *   `data-href` and a JSON `"href"` key (preceded by `-`/`"`) never match.
	 * - The `\2` back-reference re-uses whichever quote opened the value (group 2),
	 *   so mixed single/double quotes are handled and only a properly closed value
	 *   matches; group 3 is the URL itself.
	 *
	 * @var string
	 */
	private const HREF_PATTERN = '#(<a\b(?![^>]*(?<![\w-])hreflang\s*=)[^>]*?(?<![\w-])href\s*=\s*)(["\'])(.*?)\2#is';

	/**
	 * URL localizer (prefix + exclusion policy).
	 *
	 * @var LinkLocalizer
	 */
	private $localizer;

	/**
	 * Current-language context.
	 *
	 * @var LanguageContext
	 */
	private $context;

	/**
	 * Memoized localized block types (request-invariant; null until resolved).
	 *
	 * @var string[]|null
	 */
	private $block_types = null;

	/**
	 * Constructor.
	 *
	 * @param LinkLocalizer   $localizer URL localizer.
	 * @param LanguageContext $context   Current-language context.
	 */
	public function __construct( LinkLocalizer $localizer, LanguageContext $context ) {
		$this->localizer = $localizer;
		$this->context   = $context;
	}

	/**
	 * Register the block filter (front-end requests only).
	 *
	 * @return void
	 */
	public function register() {
		if ( ! $this->is_front_request() ) {
			return;
		}

		add_filter( 'render_block', array( $this, 'filter' ), 10, 2 );
	}

	/**
	 * Localize the outermost anchor hrefs of a navigation block to the current
	 * language.
	 *
	 * @param mixed $block_content Rendered block HTML (string in WordPress).
	 * @param mixed $block         Parsed block (array with a `blockName` key).
	 * @return mixed The block content, with localized hrefs when applicable.
	 */
	public function filter( $block_content, $block ) {
		if ( ! is_string( $block_content ) || '' === $block_content ) {
			return $block_content;
		}

		$name = ( is_array( $block ) && isset( $block['blockName'] ) ) ? (string) $block['blockName'] : '';
		if ( '' === $name ) {
			return $block_content;
		}

		// `render_block` fires for every block on the page; reject the common case
		// (no anchor) with a cheap string scan before the block-type test, so the
		// `wakalang_localized_block_types` filter only runs for blocks that could
		// actually be rewritten.
		if ( false === stripos( $block_content, '<a' ) ) {
			return $block_content;
		}

		if ( ! in_array( $name, $this->localized_block_types(), true ) ) {
			return $block_content;
		}

		if ( TranslationUrlBinding::SOURCE === ( $block['attrs']['metadata']['bindings']['url']['source'] ?? '' ) ) {
			return $block_content;
		}

		$code = $this->context->get_current_language();

		$result = preg_replace_callback(
			self::HREF_PATTERN,
			function ( $matches ) use ( $code ) {
				$localized = $this->localizer->localize( $matches[3], $code );

				// esc_url is required here (unlike the object-property siblings
				// MenuFilter/LinkFilter, whose values WordPress escapes on render):
				// this value is written straight back into raw block markup.
				return $matches[1] . $matches[2] . esc_url( $localized ) . $matches[2];
			},
			$block_content
		);

		// preg_replace_callback returns null on a PCRE error (e.g. backtrack
		// limit on pathological input); fall back to the untouched content.
		return ( null === $result ) ? $block_content : $result;
	}

	/**
	 * Block types whose rendered links are localized.
	 *
	 * @return string[]
	 */
	private function localized_block_types() {
		if ( null === $this->block_types ) {
			/**
			 * Filter the block types whose rendered `<a href>` is localized to the
			 * current language. Add a custom navigation block's name to extend the
			 * set. Resolved once per request (the result is memoized).
			 *
			 * @since 0.1.0
			 *
			 * @param string[] $types Block names (e.g. `core/navigation`).
			 */
			$this->block_types = (array) apply_filters( 'wakalang_localized_block_types', self::DEFAULT_BLOCK_TYPES );
		}

		return $this->block_types;
	}
}
