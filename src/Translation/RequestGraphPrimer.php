<?php
/**
 * Primes translation links for the current front-end request graph.
 *
 * @package WakaLang
 */

namespace WakaLang\Translation;

defined( 'ABSPATH' ) || exit;

/**
 * Warms the queried object and main-loop translation graph before rendering.
 */
class RequestGraphPrimer {

	/**
	 * Shared translation resolver.
	 *
	 * @var TranslationResolver
	 */
	private $resolver;

	/**
	 * Constructor.
	 *
	 * @param TranslationResolver $resolver Shared resolver.
	 */
	public function __construct( TranslationResolver $resolver ) {
		$this->resolver = $resolver;
	}

	/**
	 * Register after LanguageContext::boot() on wp:10.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'parse_request', array( $this, 'prime_cache' ), 20 );
		add_action( 'wp', array( $this, 'prime' ), 20 );
	}

	/**
	 * Hydrate the translation map before the main WP_Query runs.
	 *
	 * @return void
	 */
	public function prime_cache() {
		if ( ! $this->is_non_front_request() ) {
			$this->resolver->prime_request_cache();
		}
	}

	/**
	 * Prime the queried object and posts already selected by the main query.
	 *
	 * @return void
	 */
	public function prime() {
		if ( $this->is_non_front_request() ) {
			return;
		}

		$this->resolver->prime_request_cache();

		$post_ids = array();
		$term_ids = array();
		$queried  = function_exists( 'get_queried_object' ) ? get_queried_object() : null;

		if ( is_object( $queried ) && isset( $queried->term_id ) && (int) $queried->term_id > 0 ) {
			$term_ids[] = (int) $queried->term_id;
		} elseif ( is_object( $queried ) && isset( $queried->ID ) && (int) $queried->ID > 0 ) {
			$post_ids[] = (int) $queried->ID;
		}

		global $wp_query;
		if ( is_object( $wp_query ) && isset( $wp_query->posts ) && is_array( $wp_query->posts ) ) {
			foreach ( $wp_query->posts as $post ) {
				if ( is_object( $post ) && isset( $post->ID ) && (int) $post->ID > 0 ) {
					$post_ids[] = (int) $post->ID;
				}
			}
		}

		if ( ! empty( $post_ids ) ) {
			$this->resolver->prime_post_links( array_values( array_unique( $post_ids ) ) );
		}
		if ( ! empty( $term_ids ) ) {
			$this->resolver->prime_term_links( array_values( array_unique( $term_ids ) ) );
		}
	}

	/**
	 * Whether the current request is outside the public front end.
	 *
	 * @return bool
	 */
	private function is_non_front_request() {
		return ( function_exists( 'is_admin' ) && is_admin() )
			|| ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() )
			|| ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() )
			|| ( function_exists( 'wp_is_json_request' ) && wp_is_json_request() );
	}
}
