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
		 * Filter the hreflang entries. (Provisional — the signature may change
		 * before 1.0.) Return an empty array to suppress all output (e.g. when
		 * another SEO plugin already emits hreflang). $object_id is the queried
		 * object id, or 0 on non-singular requests.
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
	 * @return bool
	 */
	public function should_output() {
		if ( count( $this->repository->enabled() ) < 2 ) {
			return false;
		}

		$is_singular = function_exists( 'is_singular' ) && is_singular();
		$is_front    = function_exists( 'is_front_page' ) && is_front_page();
		$is_term     = ( function_exists( 'is_category' ) && is_category() )
			|| ( function_exists( 'is_tag' ) && is_tag() )
			|| ( function_exists( 'is_tax' ) && is_tax() )
			|| $this->queried_object_is_term();
		// Archive kinds without a translation relationship: the per-language
		// target is the prefix-swapped current URL (already language-scoped at
		// the query level). Paged requests are included on purpose — each
		// paginated URL declares its own alternates with the page number kept.
		$is_archive = ( function_exists( 'is_post_type_archive' ) && is_post_type_archive() )
			|| ( function_exists( 'is_author' ) && is_author() )
			|| ( function_exists( 'is_date' ) && is_date() );

		return $is_singular || $is_front || $is_term || $is_archive;
	}

	/**
	 * Whether the queried object looks like a WP_Term.
	 *
	 * @return bool
	 */
	private function queried_object_is_term() {
		if ( ! function_exists( 'get_queried_object' ) ) {
			return false;
		}

		$object = get_queried_object();

		return is_object( $object ) && isset( $object->term_id );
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
