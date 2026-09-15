<?php
/**
 * Language abilities (list / add) for the AI-native surface.
 *
 * @package WakaLang
 */

namespace WakaLang\Abilities;

use WakaLang\Language\Language;
use WakaLang\Language\LanguagePrefix;
use WakaLang\Language\LanguageRepository;
use WakaLang\Language\LanguageValidator;
use WakaLang\Language\TextDirection;

defined( 'ABSPATH' ) || exit;

/**
 * Registers `wakalang/list-languages` and `wakalang/add-language`.
 *
 * Thin adapters over {@see LanguageRepository}; `add-language` reuses the same
 * sanitisers/validators as the REST controller and the shared, conflict-checked
 * {@see LanguageRepository::create()} write path (DRY across every surface).
 */
class LanguageAbilities {

	use AbilitySupport;

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $languages;

	/**
	 * Constructor.
	 *
	 * @param LanguageRepository $languages Language registry.
	 */
	public function __construct( LanguageRepository $languages ) {
		$this->languages = $languages;
	}

	/**
	 * Register the language abilities.
	 *
	 * @param callable $register Ability registrar (`wp_register_ability`-compatible).
	 * @return void
	 */
	public function register( callable $register ) {
		call_user_func( $register, 'wakalang/list-languages', $this->list_ability() );
		call_user_func( $register, 'wakalang/add-language', $this->add_ability() );
	}

	/**
	 * Definition for `wakalang/list-languages` (public, read-only).
	 *
	 * @return array<string,mixed>
	 */
	private function list_ability() {
		$languages = $this->languages;

		return array(
			'label'               => __( 'List languages', 'wakalang' ),
			'description'         => __( 'List the site\'s enabled languages (code, locale, names, URL prefix, default).', 'wakalang' ),
			'category'            => AbilityRegistrar::CATEGORY,
			'permission_callback' => '__return_true',
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'languages' => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => $this->language_schema_properties(),
						),
					),
				),
			),
			'execute_callback'    => static function ( $input = null ) use ( $languages ) {
				unset( $input );

				$items = array();
				foreach ( $languages->enabled() as $language ) {
					$items[] = self::public_fields( $language );
				}

				return array( 'languages' => $items );
			},
			'meta'                => array(
				'show_in_rest' => true,
				'mcp'          => array( 'public' => true ),
				'annotations'  => array( 'readonly' => true ),
			),
		);
	}

	/**
	 * Definition for `wakalang/add-language` (manage_options, not public).
	 *
	 * @return array<string,mixed>
	 */
	private function add_ability() {
		$languages = $this->languages;

		return array(
			'label'               => __( 'Add a language', 'wakalang' ),
			'description'         => __( 'Register a new language with its URL prefix, locale and display names.', 'wakalang' ),
			'category'            => AbilityRegistrar::CATEGORY,
			'permission_callback' => $this->require_capability( 'manage_options' ),
			'input_schema'        => array(
				'type'                 => 'object',
				'properties'           => array(
					'code'           => array(
						'type'        => 'string',
						'description' => __( 'Language code (e.g. "ja", "en", "pt-br", "zh-hant-tw"). Always stored lowercase.', 'wakalang' ),
					),
					'url_prefix'     => array(
						'type'        => 'string',
						'description' => __( 'URL prefix segment (e.g. "ja", "en").', 'wakalang' ),
					),
					'locale'         => array( 'type' => 'string' ),
					'name'           => array( 'type' => 'string' ),
					'native_name'    => array( 'type' => 'string' ),
					'is_default'     => array( 'type' => 'boolean' ),
					'text_direction' => array(
						'type'        => 'string',
						'enum'        => array( 'ltr', 'rtl', 'auto' ),
						'description' => __( 'Text direction: "ltr", "rtl", or "auto" (default; derived from the code).', 'wakalang' ),
					),
				),
				'required'             => array( 'code', 'url_prefix' ),
				'additionalProperties' => false,
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => $this->language_schema_properties(),
			),
			'execute_callback'    => static function ( $input = null ) use ( $languages ) {
				$input = is_array( $input ) ? $input : array();

				// Re-sanitise defensively: the ability layer must not trust schema
				// validation to have run (parity with the REST create path).
				$code   = LanguageValidator::sanitize_code( isset( $input['code'] ) ? $input['code'] : '' );
				$prefix = LanguageValidator::sanitize_prefix( isset( $input['url_prefix'] ) ? $input['url_prefix'] : '' );

				$code_valid = LanguageValidator::validate_code( $code );
				if ( is_wp_error( $code_valid ) ) {
					return $code_valid;
				}

				$prefix_valid = LanguageValidator::validate_prefix( $prefix );
				if ( is_wp_error( $prefix_valid ) ) {
					return $prefix_valid;
				}

				$stored = $languages->create(
					array(
						'code'           => $code,
						'locale'         => isset( $input['locale'] ) ? sanitize_text_field( (string) $input['locale'] ) : '',
						'name'           => isset( $input['name'] ) ? sanitize_text_field( (string) $input['name'] ) : '',
						'native_name'    => isset( $input['native_name'] ) ? sanitize_text_field( (string) $input['native_name'] ) : '',
						'url_prefix'     => $prefix,
						'enabled'        => true,
						'is_default'     => ! empty( $input['is_default'] ),
						'text_direction' => isset( $input['text_direction'] ) ? LanguageValidator::sanitize_text_direction( $input['text_direction'] ) : '',
					)
				);

				if ( is_wp_error( $stored ) ) {
					return $stored;
				}

				return self::public_fields( Language::from_array( $stored ) );
			},
			'meta'                => array(
				'show_in_rest' => true,
				'annotations'  => array( 'readonly' => false ),
			),
		);
	}

	/**
	 * The shared JSON-schema property map for a public language object.
	 *
	 * @return array<string,array<string,string>>
	 */
	private function language_schema_properties() {
		return array(
			'code'                    => array( 'type' => 'string' ),
			'locale'                  => array( 'type' => 'string' ),
			'name'                    => array( 'type' => 'string' ),
			'native_name'             => array( 'type' => 'string' ),
			'url_prefix'              => array( 'type' => 'string' ),
			'is_default'              => array( 'type' => 'boolean' ),
			'text_direction'          => array( 'type' => 'string' ),
			'resolved_text_direction' => array( 'type' => 'string' ),
		);
	}

	/**
	 * Shape a language into its leak-free public fields (no `enabled` flag).
	 *
	 * @param Language $language Language.
	 * @return array<string,mixed>
	 */
	private static function public_fields( Language $language ) {
		return array(
			'code'                    => $language->code(),
			'locale'                  => $language->locale(),
			'name'                    => $language->name(),
			'native_name'             => $language->native_name(),
			'url_prefix'              => LanguagePrefix::for_language( $language ),
			'is_default'              => $language->is_default(),
			'text_direction'          => $language->text_direction(),
			'resolved_text_direction' => TextDirection::resolve( $language ),
		);
	}
}
