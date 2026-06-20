<?php
/**
 * Resolves request-context URLs (current URL + per-language URL).
 *
 * @package WakaLang
 */

namespace WakaLang\Routing;

defined( 'ABSPATH' ) || exit;

/**
 * Shared by the language switcher and the hreflang renderer: given the current
 * request, produce the absolute current URL and the per-language target URL
 * (prefix swap + the translate filter). Localizing arbitrary theme/menu links is
 * a separate concern handled by LinkLocalizer.
 */
class UrlResolver {

	/**
	 * URL builder (prefix swapper).
	 *
	 * @var UrlBuilder
	 */
	private $builder;

	/**
	 * Constructor.
	 *
	 * @param UrlBuilder $builder URL builder.
	 */
	public function __construct( UrlBuilder $builder ) {
		$this->builder = $builder;
	}

	/**
	 * The current front-end URL (absolute, pinned to this site's origin).
	 *
	 * WordPress home_url() ltrims leading slashes off the request, which keeps
	 * the origin on this site and neutralises protocol-relative inputs
	 * (//evil.com). The value is only ever emitted through esc_url().
	 *
	 * @return string
	 */
	public function current_url() {
		$request = isset( $_SERVER['REQUEST_URI'] )
			? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) )
			: '/';

		return home_url( $request );
	}

	/**
	 * The queried object id for the current request (0 on non-singular requests).
	 *
	 * Centralised here so every consumer (switcher, hreflang, future link
	 * preservation) reads the same value through a single owner, rather than each
	 * calling get_queried_object_id() itself.
	 *
	 * @return int
	 */
	public function queried_object_id() {
		return function_exists( 'get_queried_object_id' ) ? (int) get_queried_object_id() : 0;
	}

	/**
	 * Resolve the URL of the current page for a given language.
	 *
	 * The default is the prefix-swapped current URL; the
	 * `wakalang_translate_post_url` filter lets Pro / the translation table
	 * override it (or return '' to indicate no translation).
	 *
	 * @param string $current_url Absolute current URL.
	 * @param string $code        Target language code.
	 * @return string Resolved URL (possibly empty).
	 */
	public function resolve_for_language( $current_url, $code ) {
		$url = $this->builder->build( $current_url, $code );

		/**
		 * Filter the target URL of the current page for a language. (Provisional
		 * — the signature may change before 1.0.) $object_id is the queried
		 * object id, or 0 on non-singular requests (home/archive/search/404).
		 *
		 * @since 0.1.0
		 *
		 * @param string $url            Default (prefix-swapped) URL.
		 * @param int    $object_id      Queried object id, or 0.
		 * @param string $target_language Target language code.
		 */
		return (string) apply_filters( 'wakalang_translate_post_url', $url, $this->queried_object_id(), $code );
	}
}
