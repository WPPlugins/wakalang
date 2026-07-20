<?php
/**
 * Suggests another language's translation on a 404.
 *
 * @package WakaLang
 */

namespace WakaLang\Frontend;

use WakaLang\Infrastructure\Options;
use WakaLang\Language\LanguageContext;
use WakaLang\Translation\NotFoundLanguageResolver;

defined( 'ABSPATH' ) || exit;

/**
 * Emits a modest, theme-independent notice in `wp_footer` on a 404 when the
 * requested path exists as a translation in another enabled language (Issue
 * #348). Off by default (opt-in setting); never redirects (PRODUCT_SPEC §2.1)
 * — this only ever adds a link the visitor can choose to follow.
 */
class NotFoundLanguageFallbackNotice {

	use FrontRequestGuard;

	/**
	 * 404 cross-language resolver.
	 *
	 * @var NotFoundLanguageResolver
	 */
	private $resolver;

	/**
	 * Options gateway.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Current-language context.
	 *
	 * @var LanguageContext
	 */
	private $context;

	/**
	 * Constructor.
	 *
	 * @param NotFoundLanguageResolver $resolver 404 cross-language resolver.
	 * @param Options                  $options  Options gateway.
	 * @param LanguageContext          $context  Current-language context.
	 */
	public function __construct( NotFoundLanguageResolver $resolver, Options $options, LanguageContext $context ) {
		$this->resolver = $resolver;
		$this->options  = $options;
		$this->context  = $context;
	}

	/**
	 * Hook into wp_footer (front-end requests only).
	 *
	 * @return void
	 */
	public function register() {
		if ( ! $this->is_front_request() ) {
			return;
		}

		add_action( 'wp_footer', array( $this, 'output' ) );
	}

	/**
	 * Whether the notice should be considered for the current request.
	 *
	 * @return bool
	 */
	public function should_output() {
		if ( ! function_exists( 'is_404' ) || ! is_404() ) {
			return false;
		}

		/**
		 * Filter whether the 404 language-fallback notice may render. (Provisional
		 * — the signature may change before 1.0.)
		 *
		 * @since 0.5.0
		 *
		 * @param bool $enabled The `not_found_language_fallback_enabled` setting.
		 */
		return (bool) apply_filters( 'wakalang_not_found_language_fallback_enabled', $this->options->not_found_language_fallback_enabled() );
	}

	/**
	 * Echo the notice when a translation exists for this 404.
	 *
	 * @return void
	 */
	public function output() {
		if ( ! $this->should_output() ) {
			return;
		}

		$result = $this->resolver->resolve( $this->request_path(), $this->context->get_current_language() );
		if ( null === $result ) {
			return;
		}

		$message = sprintf(
			/* translators: %s: language name the content is available in, e.g. "Japanese". */
			__( 'This page is also available in %s.', 'wakalang' ),
			$result['language_label']
		);

		$html = sprintf(
			'<p class="wakalang-not-found-language-fallback"><a href="%s">%s</a></p>' . "\n",
			esc_url( $result['url'] ),
			esc_html( $message )
		);

		/**
		 * Filter (or suppress, by returning '') the 404 language-fallback notice
		 * markup. (Provisional — the signature may change before 1.0.)
		 *
		 * @since 0.5.0
		 *
		 * @param string $html   Default notice markup.
		 * @param array  $result The resolved match (language_code, language_label, url).
		 */
		echo (string) apply_filters( 'wakalang_not_found_language_fallback_html', $html, $result ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $html is built above from esc_url()/esc_html(); the filter may only override it with equally-trusted markup, mirroring PostListLanguageFlags::render().
	}

	/**
	 * The current request path, without query or fragment.
	 *
	 * @return string
	 */
	private function request_path() {
		return isset( $_SERVER['REQUEST_URI'] )
			? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) )
			: '/';
	}
}
