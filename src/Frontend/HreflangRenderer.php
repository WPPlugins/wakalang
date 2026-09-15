<?php
/**
 * Outputs hreflang alternate links.
 *
 * @package WakaLang
 */

namespace WakaLang\Frontend;

use WakaLang\Infrastructure\Options;
use WakaLang\Language\LanguageRepository;
use WakaLang\Language\LanguageTag;
use WakaLang\Routing\UrlResolver;

defined( 'ABSPATH' ) || exit;

/**
 * Emits `<link rel="alternate" hreflang="…">` tags in wp_head for the current
 * page's language variants (URL-prefix model), plus an optional x-default.
 *
 * Output covers singular/front/taxonomy archive pages, post type/author/date
 * archives, and page 2+ of any of these listings (each paginated URL declares
 * its own alternates; the prefix swap keeps the page number). Search and 404
 * requests never declare alternates. Post type/author/date archives are already
 * language-scoped at the query level ({@see QueryLanguageFilter}), so their
 * targets resolve through the prefix swap alone. For accurate SEO the content
 * under each prefix must actually be translated; the
 * `wakalang_translate_post_url` filter / translation table refine the targets,
 * and `wakalang_hreflang_entries` can suppress output entirely (e.g. to avoid
 * double output with another SEO plugin).
 */
class HreflangRenderer {

	use HeadAlternatesScopeTrait;

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $repository;

	/**
	 * Request-context URL resolver.
	 *
	 * @var UrlResolver
	 */
	private $resolver;

	/**
	 * Options gateway.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Constructor.
	 *
	 * @param LanguageRepository $repository Language registry.
	 * @param UrlResolver        $resolver   Request-context URL resolver.
	 * @param Options            $options    Options gateway.
	 */
	public function __construct( LanguageRepository $repository, UrlResolver $resolver, Options $options ) {
		$this->repository = $repository;
		$this->resolver   = $resolver;
		$this->options    = $options;
	}

	/**
	 * Hook into wp_head.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'wp_head', array( $this, 'output' ) );
	}

	/**
	 * Build the hreflang entries for an explicit current URL (testable seam).
	 *
	 * The returned array passes through the `wakalang_hreflang_entries` filter,
	 * so it is untrusted (entries are re-validated in output()).
	 *
	 * @param string $current_url Absolute current URL.
	 * @return array<int,mixed>
	 */
	public function build_entries( $current_url ) {
		$entries      = array();
		$default_code = $this->repository->default_code();
		$default_href = '';
		$default_seen = false;

		foreach ( $this->repository->enabled() as $language ) {
			$href = $this->resolver->resolve_for_language( $current_url, $language->code() );

			if ( '' === $href ) {
				if ( '' !== $default_code && $language->code() === $default_code ) {
					$default_seen = true;
				}
				continue;
			}

			if ( '' !== $default_code && $language->code() === $default_code ) {
				$default_seen = true;
				$default_href = $href;
			}

			$entries[] = array(
				'hreflang' => LanguageTag::canonical( $language->code() ),
				'href'     => $href,
			);
		}

		$settings = $this->options->get_settings();
		if ( ! empty( $settings['enable_x_default'] ) ) {
			$x_default_url = (string) $settings['x_default_url'];

			if ( '' === $x_default_url ) {
				$x_default_url = $default_seen
					? $default_href
					: ( '' !== $default_code
						? (string) $this->resolver->resolve_for_language( $current_url, $default_code )
						: '' );
			}

			if ( '' !== $x_default_url ) {
				$entries[] = array(
					'hreflang' => 'x-default',
					'href'     => $x_default_url,
				);
			}
		}

		/**
		 * Filter the hreflang entries.
		 *
		 * Each entry is `['hreflang' => code, 'href' => url]`. Return an empty
		 * array to suppress all output (e.g. when another SEO plugin already
		 * emits hreflang). `$object_id` is the queried object id, or 0 on
		 * non-singular requests. Malformed entries are skipped at output time.
		 *
		 * @since 0.1.0
		 *
		 * @param array<int,array<string,string>> $entries   hreflang entries.
		 * @param int                             $object_id Queried object id, or 0.
		 */
		return (array) apply_filters( 'wakalang_hreflang_entries', $entries, $this->resolver->queried_object_id() );
	}

	/**
	 * Whether hreflang should be emitted for the current request.
	 *
	 * Shared with {@see OpenGraphLocaleRenderer} via {@see HeadAlternatesScopeTrait}
	 * (Issue #711) so hreflang and og:locale/og:locale:alternate agree on scope.
	 *
	 * @return bool
	 */
	public function should_output() {
		return $this->head_alternates_apply();
	}

	/**
	 * Emit the hreflang link tags.
	 *
	 * @return void
	 */
	public function output() {
		if ( ! $this->should_output() ) {
			return;
		}

		foreach ( $this->build_entries( $this->resolver->current_url() ) as $entry ) {
			if ( ! is_array( $entry ) || empty( $entry['hreflang'] ) || empty( $entry['href'] ) ) {
				continue;
			}

			printf(
				'<link rel="alternate" hreflang="%s" href="%s" />' . "\n",
				esc_attr( $entry['hreflang'] ),
				esc_url( $entry['href'] )
			);
		}
	}
}
