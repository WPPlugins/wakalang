<?php
/**
 * Front-end SEO meta output and SEO-plugin filters.
 *
 * @package WakaLang
 */

namespace WakaLang\Seo;

use WakaLang\Infrastructure\Options;
use WakaLang\Infrastructure\TranslatablePostTypes;
use WakaLang\Language\LanguageContext;

defined( 'ABSPATH' ) || exit;

/**
 * Feeds WakaLang SEO metadata into WordPress core, Yoast SEO and Rank Math.
 */
class SeoMetaRenderer {

	/**
	 * Metadata repository.
	 *
	 * @var SeoMetaRepository
	 */
	private $repository;

	/**
	 * Translatable post types.
	 *
	 * @var TranslatablePostTypes
	 */
	private $translatable_post_types;

	/**
	 * Current-language context, or null when per-language values are not used.
	 *
	 * @var LanguageContext|null
	 */
	private $context;

	/**
	 * Constructor.
	 *
	 * @param SeoMetaRepository          $repository Metadata repository.
	 * @param TranslatablePostTypes|null $translatable_post_types Supported post types.
	 * @param LanguageContext|null       $context    Current-language context; enables the
	 *                                               per-language values of a post that
	 *                                               serves several languages (Issue #1094).
	 */
	public function __construct( SeoMetaRepository $repository, ?TranslatablePostTypes $translatable_post_types = null, ?LanguageContext $context = null ) {
		$this->repository              = $repository;
		$this->translatable_post_types = $translatable_post_types ? $translatable_post_types : new TranslatablePostTypes( new Options() );
		$this->context                 = $context;
	}

	/**
	 * Register front-end hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_filter( 'pre_get_document_title', array( $this, 'filter_title' ) );
		add_action( 'wp_head', array( $this, 'output_meta_description' ), 2 );

		add_filter( 'wpseo_title', array( $this, 'filter_title' ) );
		add_filter( 'wpseo_metadesc', array( $this, 'filter_description' ) );
		add_filter( 'rank_math/frontend/title', array( $this, 'filter_title' ) );
		add_filter( 'rank_math/frontend/description', array( $this, 'filter_description' ) );
	}

	/**
	 * Filter a title value when WakaLang has one for the queried post.
	 *
	 * @param string $title Existing title.
	 * @return string
	 */
	public function filter_title( $title ) {
		$post_id = $this->queried_post_id();
		if ( 0 === $post_id ) {
			return (string) $title;
		}

		$value = $this->resolve( $post_id, 'title' );

		return '' === $value ? (string) $title : $value;
	}

	/**
	 * Filter a meta description value when WakaLang has one for the queried post.
	 *
	 * @param string $description Existing description.
	 * @return string
	 */
	public function filter_description( $description ) {
		$post_id = $this->queried_post_id();
		if ( 0 === $post_id ) {
			return (string) $description;
		}

		$value = $this->resolve( $post_id, 'description' );

		return '' === $value ? (string) $description : $value;
	}

	/**
	 * Output a fallback meta description when no known SEO plugin owns it.
	 *
	 * @return void
	 */
	public function output_meta_description() {
		if ( $this->has_known_seo_plugin() ) {
			return;
		}

		$post_id = $this->queried_post_id();
		if ( 0 === $post_id ) {
			return;
		}

		$description = $this->resolve( $post_id, 'description' );
		if ( '' === $description ) {
			return;
		}

		printf( '<meta name="description" content="%s" />' . "\n", esc_attr( $description ) );
	}

	/**
	 * The WakaLang value of a field for the queried post in the current language.
	 *
	 * A post that serves the current language itself (it is listed by
	 * `wakalang_seo_meta_language_variants`, e.g. a GFMR self-translating post
	 * under `/en/`) uses only its per-language value. The default-language value
	 * is not reused there, because it would be in the wrong language; an empty
	 * result leaves the SEO plugin's (or core's) own value in place.
	 *
	 * @param int    $post_id Post id.
	 * @param string $field   `title` or `description`.
	 * @return string
	 */
	private function resolve( $post_id, $field ) {
		$language = $this->per_language_code( $post_id );
		if ( '' !== $language ) {
			return 'title' === $field
				? $this->repository->title_for_language( $post_id, $language )
				: $this->repository->description_for_language( $post_id, $language );
		}

		return 'title' === $field
			? $this->repository->title( $post_id )
			: $this->repository->description( $post_id );
	}

	/**
	 * The current language when the post serves it with per-language SEO
	 * fields, otherwise ''.
	 *
	 * @param int $post_id Post id.
	 * @return string
	 */
	private function per_language_code( $post_id ) {
		if ( null === $this->context ) {
			return '';
		}

		$current = strtolower( (string) $this->context->get_current_language() );
		if ( '' === $current ) {
			return '';
		}

		return in_array( $current, $this->repository->language_variants( $post_id ), true ) ? $current : '';
	}

	/**
	 * Queried post id for singular post/page requests only.
	 *
	 * @return int
	 */
	private function queried_post_id() {
		if ( ! function_exists( 'is_singular' ) || ! is_singular( $this->translatable_post_types->all() ) ) {
			return 0;
		}

		return function_exists( 'get_queried_object_id' ) ? (int) get_queried_object_id() : 0;
	}

	/**
	 * Whether a known SEO plugin should own direct meta-description output.
	 *
	 * @return bool
	 */
	private function has_known_seo_plugin() {
		if ( defined( 'WPSEO_VERSION' ) || defined( 'RANK_MATH_VERSION' ) ) {
			return true;
		}

		return class_exists( 'WPSEO_Frontend', false )
			|| class_exists( 'YoastSEO', false )
			|| class_exists( 'RankMath', false )
			|| class_exists( '\RankMath', false );
	}
}
