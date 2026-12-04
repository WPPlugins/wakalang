<?php
/**
 * Gives core post REST responses a `link` in the post's own language.
 *
 * @package WakaLang
 */

namespace WakaLang\Rest;

use WakaLang\Frontend\HomeUrlFilter;
use WakaLang\Frontend\LinkFilter;
use WakaLang\Infrastructure\TranslatablePostTypes;
use WakaLang\Routing\UrlBuilder;
use WakaLang\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * A REST request URL (`/wp-json/...`) carries no language prefix, so the request
 * language is always the default one and WakaLang's front-end permalink filters
 * (which also stand down for JSON requests) never localize `link` or
 * `permalink_template`. An English post would therefore advertise its
 * un-prefixed URL to every headless / external client (Issue #921).
 *
 * This filter localizes both fields by the **post's own language**, never the
 * request's, using the same {@see UrlBuilder} prefix swap the switcher and
 * hreflang rely on. A post without a language record is left untouched, as is a
 * non-pretty URL (`?p=123`), which cannot carry a prefix.
 */
class PostLinkLanguageFilter {

	/**
	 * Translatable post-type resolver.
	 *
	 * @var TranslatablePostTypes
	 */
	private $post_types;

	/**
	 * Translation links repository.
	 *
	 * @var TranslationRepository
	 */
	private $translations;

	/**
	 * URL builder (prefix swapper).
	 *
	 * @var UrlBuilder
	 */
	private $builder;

	/**
	 * Constructor.
	 *
	 * @param TranslatablePostTypes $post_types   Translatable post-type resolver.
	 * @param TranslationRepository $translations Translation links repository.
	 * @param UrlBuilder            $builder      URL builder.
	 */
	public function __construct( TranslatablePostTypes $post_types, TranslationRepository $translations, UrlBuilder $builder ) {
		$this->post_types   = $post_types;
		$this->translations = $translations;
		$this->builder      = $builder;
	}

	/**
	 * Hook into the REST API.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'register_filters' ) );
	}

	/**
	 * Attach `rest_prepare_{post_type}` for every translatable post type.
	 *
	 * @return void
	 */
	public function register_filters() {
		foreach ( $this->post_types->all() as $post_type ) {
			add_filter( 'rest_prepare_' . $post_type, array( $this, 'localize_response' ), 10, 2 );
		}
	}

	/**
	 * Localize `link` and `permalink_template` to the post's own language.
	 *
	 * @param mixed $response REST response.
	 * @param mixed $post     Post being prepared.
	 * @return mixed
	 */
	public function localize_response( $response, $post ) {
		if ( ! $response instanceof \WP_REST_Response || ! is_object( $post ) || empty( $post->ID ) ) {
			return $response;
		}

		$data = $response->get_data();
		if ( ! is_array( $data ) || ( ! isset( $data['link'] ) && ! isset( $data['permalink_template'] ) ) ) {
			return $response;
		}

		$link = $this->translations->find_for_object( 'post', (int) $post->ID );
		if ( null === $link ) {
			return $response;
		}

		$code = $link->language_code();
		foreach ( array( 'link', 'permalink_template' ) as $key ) {
			if ( ! isset( $data[ $key ] ) || ! is_string( $data[ $key ] ) || '' === $data[ $key ] ) {
				continue;
			}

			// Recompute without WakaLang's front-end link filters. They can run
			// on a REST request served without `Accept: application/json` and
			// would then re-point the URL at the request language's translation;
			// the prefix must be applied to this post's own raw permalink only.
			$url = $this->raw_url( $key, (int) $post->ID );
			if ( '' === $url || false !== strpos( $url, '?' ) ) {
				continue;
			}

			$data[ $key ] = $this->builder->build( $url, $code );
		}

		$response->set_data( $data );

		return $response;
	}

	/**
	 * The post's permalink or sample permalink with WakaLang's link filters off.
	 *
	 * @param string $key     `link` or `permalink_template`.
	 * @param int    $post_id Post id.
	 * @return string
	 */
	private function raw_url( $key, $post_id ) {
		return (string) LinkFilter::without(
			static function () use ( $key, $post_id ) {
				return HomeUrlFilter::without(
					static function () use ( $key, $post_id ) {
						if ( 'link' === $key ) {
							return get_permalink( $post_id );
						}

						list( $template ) = get_sample_permalink( $post_id );

						return $template;
					}
				);
			}
		);
	}
}
