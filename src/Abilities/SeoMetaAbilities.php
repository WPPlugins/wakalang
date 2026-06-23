<?php
/**
 * SEO-meta abilities (get / set per-translation SEO title + description).
 *
 * @package WakaLang
 */

namespace WakaLang\Abilities;

use WakaLang\Seo\SeoMetaRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Registers `wakalang/get-seo-meta` and `wakalang/set-seo-meta`.
 *
 * Thin adapters over {@see SeoMetaRepository} (WakaLang-owned SEO title / meta
 * description for a translated post). Both are gated on the per-post `edit_post`
 * capability and never MCP-public.
 */
class SeoMetaAbilities {

	use AbilitySupport;

	/**
	 * SEO meta store.
	 *
	 * @var SeoMetaRepository
	 */
	private $seo;

	/**
	 * Constructor.
	 *
	 * @param SeoMetaRepository $seo SEO meta store.
	 */
	public function __construct( SeoMetaRepository $seo ) {
		$this->seo = $seo;
	}

	/**
	 * Register the SEO-meta abilities.
	 *
	 * @param callable $register Ability registrar (`wp_register_ability`-compatible).
	 * @return void
	 */
	public function register( callable $register ) {
		call_user_func( $register, 'wakalang/get-seo-meta', $this->get_ability() );
		call_user_func( $register, 'wakalang/set-seo-meta', $this->set_ability() );
	}

	/**
	 * Definition for `wakalang/get-seo-meta` (edit_post, read-only, not public).
	 *
	 * @return array<string,mixed>
	 */
	private function get_ability() {
		$seo = $this->seo;

		return array(
			'label'               => __( 'Get SEO meta', 'wakalang' ),
			'description'         => __( "Read a post's WakaLang SEO title and meta description.", 'wakalang' ),
			'category'            => AbilityRegistrar::CATEGORY,
			'permission_callback' => $this->require_capability_for( 'edit_post', 'post_id' ),
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'post_id' => array( 'type' => 'integer' ),
				),
				'required'             => array( 'post_id' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => self::meta_schema_properties(),
			),
			'execute_callback'    => static function ( $input = null ) use ( $seo ) {
				$input   = is_array( $input ) ? $input : array();
				$post_id = isset( $input['post_id'] ) ? (int) $input['post_id'] : 0;

				return array(
					'title'       => $seo->title( $post_id ),
					'description' => $seo->description( $post_id ),
				);
			},
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array( 'readonly' => true ),
			),
		);
	}

	/**
	 * Definition for `wakalang/set-seo-meta` (edit_post, write, not public).
	 *
	 * @return array<string,mixed>
	 */
	private function set_ability() {
		$seo = $this->seo;

		return array(
			'label'               => __( 'Set SEO meta', 'wakalang' ),
			'description'         => __( "Set a post's WakaLang SEO title and meta description.", 'wakalang' ),
			'category'            => AbilityRegistrar::CATEGORY,
			'permission_callback' => $this->require_capability_for( 'edit_post', 'post_id' ),
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'post_id'     => array( 'type' => 'integer' ),
					'title'       => array( 'type' => 'string' ),
					'description' => array( 'type' => 'string' ),
				),
				'required'             => array( 'post_id' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => self::meta_schema_properties(),
			),
			'execute_callback'    => static function ( $input = null ) use ( $seo ) {
				$input       = is_array( $input ) ? $input : array();
				$post_id     = isset( $input['post_id'] ) ? (int) $input['post_id'] : 0;
				$title       = isset( $input['title'] ) ? (string) $input['title'] : '';
				$description = isset( $input['description'] ) ? (string) $input['description'] : '';

				$seo->save( $post_id, $title, $description );

				// Re-read so the result reflects exactly what was stored (sanitised).
				return array(
					'title'       => $seo->title( $post_id ),
					'description' => $seo->description( $post_id ),
				);
			},
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array( 'readonly' => false ),
			),
		);
	}

	/**
	 * JSON-schema property map for the SEO-meta payload.
	 *
	 * @return array<string,array<string,string>>
	 */
	private static function meta_schema_properties() {
		return array(
			'title'       => array( 'type' => 'string' ),
			'description' => array( 'type' => 'string' ),
		);
	}
}
