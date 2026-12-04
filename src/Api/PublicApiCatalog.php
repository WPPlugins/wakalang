<?php
/**
 * Machine-readable catalogue of the frozen public API.
 *
 * @package WakaLang
 */

namespace WakaLang\Api;

defined( 'ABSPATH' ) || exit;

/**
 * Signatures Track A pins in `tests/Fixtures/public-api-snapshot.json`
 * ({@see docs/COMPATIBILITY_POLICY.md}). Internal PHP classes are not listed.
 */
class PublicApiCatalog {

	/**
	 * Stable hook signatures (name => type + argument names, excluding the
	 * filtered value for filters).
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function stable_hooks() {
		return array(
			'wakalang_loaded'                           => array(
				'type' => 'action',
				'args' => array( 'version' ),
			),
			'wakalang_language_switched'                => array(
				'type' => 'action',
				'args' => array( 'current', 'default' ),
			),
			'wakalang_post_translation_metabox_after_linking' => array(
				'type' => 'action',
				'args' => array( 'post', 'current', 'group_id' ),
			),
			'wakalang_post_translation_metabox_externally_managed' => array(
				'type' => 'action',
				'args' => array( 'post', 'object_id' ),
			),
			'wakalang_term_sync_failed'                 => array(
				'type' => 'action',
				'args' => array( 'error', 'post_id', 'taxonomy' ),
			),
			'wakalang_translation_unlinked'             => array(
				'type' => 'action',
				'args' => array( 'object_type', 'object_id', 'group_id', 'language_code' ),
			),
			'wakalang_register_abilities'               => array(
				'type' => 'action',
				'args' => array( 'register' ),
			),
			'wakalang_available_features'               => array(
				'type' => 'filter',
				'args' => array(),
			),
			'wakalang_supported_languages'              => array(
				'type' => 'filter',
				'args' => array(),
			),
			'wakalang_registered_addons'                => array(
				'type' => 'filter',
				'args' => array(),
			),
			'wakalang_is_pro_active'                    => array(
				'type' => 'filter',
				'args' => array(),
			),
			'wakalang_localized_block_types'            => array(
				'type' => 'filter',
				'args' => array(),
			),
			'wakalang_content_schema'                   => array(
				'type' => 'filter',
				'args' => array(),
			),
			'wakalang_content_schema_wpml_config_paths' => array(
				'type' => 'filter',
				'args' => array(),
			),
			'wakalang_seo_meta_title'                   => array(
				'type' => 'filter',
				'args' => array( 'post_id' ),
			),
			'wakalang_seo_meta_description'             => array(
				'type' => 'filter',
				'args' => array( 'post_id' ),
			),
			'wakalang_translatable_post_types'          => array(
				'type' => 'filter',
				'args' => array( 'settings' ),
			),
			'wakalang_state_reset_handlers'             => array(
				'type' => 'filter',
				'args' => array(),
			),
			'wakalang_canonical_url'                    => array(
				'type' => 'filter',
				'args' => array( 'object_id', 'language_code' ),
			),
			'wakalang_hreflang_entries'                 => array(
				'type' => 'filter',
				'args' => array( 'object_id' ),
			),
			'wakalang_root_language_detected'           => array(
				'type' => 'filter',
				'args' => array( 'source' ),
			),
			'wakalang_language_url_prefix'              => array(
				'type' => 'filter',
				'args' => array( 'language_code' ),
			),
			'wakalang_language_switcher_items'          => array(
				'type' => 'filter',
				'args' => array( 'args', 'current_language' ),
			),
			'wakalang_settings_schema'                  => array(
				'type' => 'filter',
				'args' => array(),
			),
		);
	}

	/**
	 * Frozen WPGraphQL object-type fields.
	 *
	 * @return array<string,string[]>
	 */
	public static function graphql_types() {
		return array(
			'WakaLangLanguage'        => array( 'code', 'locale', 'name', 'nativeName', 'urlPrefix', 'isDefault', 'homeUrl' ),
			'WakaLangTranslation'     => array( 'language', 'postId', 'url' ),
			'WakaLangTermTranslation' => array( 'language', 'termId', 'url' ),
			'WakaLangAlternate'       => array( 'hreflang', 'language', 'url' ),
		);
	}

	/**
	 * Frozen WPGraphQL root fields.
	 *
	 * @return string[]
	 */
	public static function graphql_root_fields() {
		return array( 'wakalangLanguages' );
	}

	/**
	 * Frozen per-node WPGraphQL fields (on translatable, GraphQL-exposed types).
	 *
	 * @return string[]
	 */
	public static function graphql_node_fields() {
		return array( 'language', 'translationGroupId', 'translations', 'alternates', 'xDefaultUrl' );
	}

	/**
	 * Frozen WPGraphQL fields on translatable, GraphQL-exposed post types only
	 * (not terms).
	 *
	 * @return string[]
	 */
	public static function graphql_post_node_fields() {
		return array( 'seoTitle', 'seoMetaDescription' );
	}

	/**
	 * Frozen arguments added to WPGraphQL root connection `where` inputs.
	 *
	 * @return string[]
	 */
	public static function graphql_connection_where_args() {
		return array( 'language' );
	}

	/**
	 * Ability name patterns that are public as a family, not a fixed id.
	 *
	 * @return string[]
	 */
	public static function ability_patterns() {
		return array( 'wakalang/import-from-<source>' );
	}
}
