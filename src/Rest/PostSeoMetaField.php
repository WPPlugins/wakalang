<?php
/**
 * Public SEO meta REST field (Issue #740).
 *
 * @package WakaLang
 */

namespace WakaLang\Rest;

use WakaLang\Infrastructure\TranslatablePostTypes;
use WakaLang\Seo\SeoMetaRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Projects WakaLang's own SEO title / meta description onto the core post REST
 * responses as a read-only `wakalang_seo` object, so a headless front end can
 * print the same `<title>` / `<meta name="description">` WakaLang feeds into the
 * page head.
 *
 * The field is registered on the same post types as {@see PostTranslationsField}
 * (translatable and `show_in_rest`). It only ever appears on a post response the
 * REST controller already decided to return, so it adds no visibility of its
 * own: a draft's values are as private as the draft. Values come from
 * {@see SeoMetaRepository}, so the public `wakalang_seo_meta_title` /
 * `wakalang_seo_meta_description` filters apply exactly as on the front end. An
 * unset value is an empty string. The meta keys are protected (`_` prefix) and
 * never registered with `show_in_rest`, so this field is the only REST path and
 * it is read-only.
 *
 * The WPGraphQL adapter exposes the same values as `seoTitle` /
 * `seoMetaDescription` (null when empty).
 */
class PostSeoMetaField {

	/**
	 * REST field name (stable contract).
	 */
	const FIELD = 'wakalang_seo';

	/**
	 * Translatable post-type resolver.
	 *
	 * @var TranslatablePostTypes
	 */
	private $post_types;

	/**
	 * SEO meta storage.
	 *
	 * @var SeoMetaRepository
	 */
	private $seo;

	/**
	 * Constructor.
	 *
	 * @param TranslatablePostTypes  $post_types Translatable post-type resolver.
	 * @param SeoMetaRepository|null $seo        SEO meta storage; null builds the default.
	 */
	public function __construct( TranslatablePostTypes $post_types, ?SeoMetaRepository $seo = null ) {
		$this->post_types = $post_types;
		$this->seo        = null !== $seo ? $seo : new SeoMetaRepository();
	}

	/**
	 * Hook field registration into the REST API.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'register_fields' ) );
	}

	/**
	 * Register the read-only field on every eligible post type.
	 *
	 * @return void
	 */
	public function register_fields() {
		foreach ( $this->registered_post_types() as $post_type ) {
			register_rest_field(
				$post_type,
				self::FIELD,
				array(
					'get_callback' => array( $this, 'get_field' ),
					'schema'       => self::schema(),
				)
			);
		}
	}

	/**
	 * The post types the field is registered on: translatable AND REST-exposed.
	 *
	 * @return string[]
	 */
	public function registered_post_types() {
		$eligible = array();

		foreach ( $this->post_types->all() as $post_type ) {
			$object = get_post_type_object( $post_type );
			if ( is_object( $object ) && ! empty( $object->show_in_rest ) ) {
				$eligible[] = $post_type;
			}
		}

		return $eligible;
	}

	/**
	 * REST `get_callback` for the field.
	 *
	 * @param mixed $response The prepared post response (array from core).
	 * @return array<string,string>
	 */
	public function get_field( $response ) {
		$post_id = is_array( $response ) && isset( $response['id'] ) ? (int) $response['id'] : 0;

		return $this->build( $post_id );
	}

	/**
	 * The SEO meta payload for a post.
	 *
	 * @param int $post_id Post id.
	 * @return array<string,string>
	 */
	public function build( $post_id ) {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 ) {
			return array(
				'title'       => '',
				'description' => '',
			);
		}

		return array(
			'title'       => $this->seo->title( $post_id ),
			'description' => $this->seo->description( $post_id ),
		);
	}

	/**
	 * The stable JSON schema published in the REST index for this field.
	 *
	 * @return array<string,mixed>
	 */
	public static function schema() {
		return array(
			'description' => __( 'WakaLang SEO title and meta description for this content.', 'wakalang' ),
			'type'        => 'object',
			'context'     => array( 'view', 'edit', 'embed' ),
			'readonly'    => true,
			'properties'  => array(
				'title'       => array(
					'description' => __( 'SEO title (empty when not set).', 'wakalang' ),
					'type'        => 'string',
				),
				'description' => array(
					'description' => __( 'Meta description (empty when not set).', 'wakalang' ),
					'type'        => 'string',
				),
			),
		);
	}
}
