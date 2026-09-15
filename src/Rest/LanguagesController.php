<?php
/**
 * REST controller for the language registry (namespace wakalang/v1).
 *
 * @package WakaLang
 */

namespace WakaLang\Rest;

use WakaLang\Language\Language;
use WakaLang\Language\LanguagePrefix;
use WakaLang\Language\LanguageRepository;
use WakaLang\Language\LanguageValidator;
use WakaLang\Language\TextDirection;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Exposes a minimal, read-mostly REST surface over the language registry.
 *
 * `GET  /wakalang/v1/languages` is public and lists enabled languages with a
 * minimal, leak-free payload. `POST /wakalang/v1/languages` registers a new
 * language and is gated on `manage_options` with full validation/sanitization.
 */
class LanguagesController {

	use ManageOptionsPermission;

	/**
	 * REST namespace.
	 */
	const REST_NAMESPACE = 'wakalang/v1';

	/**
	 * REST base (relative to the namespace).
	 */
	const REST_BASE = 'languages';

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $repository;

	/**
	 * Constructor.
	 *
	 * @param LanguageRepository $repository Language registry.
	 */
	public function __construct( LanguageRepository $repository ) {
		$this->repository = $repository;
	}

	/**
	 * Hook route registration into the REST API.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register the languages routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			self::REST_NAMESPACE,
			'/' . self::REST_BASE,
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => '__return_true',
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'create_item_permissions_check' ),
					'args'                => self::create_item_args(),
				),
			)
		);
	}

	/**
	 * Argument schema for the create (POST) endpoint.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function create_item_args() {
		return array(
			'code'           => array(
				'required'          => true,
				'type'              => 'string',
				'description'       => __( 'Language code (e.g. "ja", "en", "pt-br", "zh-hant-tw"). Always stored lowercase.', 'wakalang' ),
				'sanitize_callback' => array( LanguageValidator::class, 'sanitize_code' ),
				'validate_callback' => array( LanguageValidator::class, 'validate_code' ),
			),
			'url_prefix'     => array(
				'required'          => true,
				'type'              => 'string',
				'description'       => __( 'URL prefix segment (e.g. "ja", "en").', 'wakalang' ),
				'sanitize_callback' => array( LanguageValidator::class, 'sanitize_prefix' ),
				'validate_callback' => array( LanguageValidator::class, 'validate_prefix' ),
			),
			'locale'         => array(
				'type'              => 'string',
				'description'       => __( 'WordPress locale (e.g. "ja", "en_US").', 'wakalang' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
			'name'           => array(
				'type'              => 'string',
				'description'       => __( 'English display name.', 'wakalang' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
			'native_name'    => array(
				'type'              => 'string',
				'description'       => __( 'Native display name.', 'wakalang' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
			'is_default'     => array(
				'type'              => 'boolean',
				'default'           => false,
				'description'       => __( 'Whether this language becomes the site default.', 'wakalang' ),
				'sanitize_callback' => 'rest_sanitize_boolean',
			),
			'text_direction' => array(
				'type'              => 'string',
				'enum'              => array( 'ltr', 'rtl', 'auto' ),
				'description'       => __( 'Text direction: "ltr", "rtl", or "auto" (derived from the code/locale). Omit to derive from the code.', 'wakalang' ),
				'sanitize_callback' => array( LanguageValidator::class, 'sanitize_text_direction' ),
			),
		);
	}

	/**
	 * Permission check for creating a language.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function create_item_permissions_check( $request ) {
		unset( $request );

		return $this->manage_options_or_error( __( 'You are not allowed to manage languages.', 'wakalang' ) );
	}

	/**
	 * GET: list enabled languages (public, minimal payload).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_items( $request ) {
		unset( $request );

		$items = array();

		foreach ( $this->repository->enabled() as $language ) {
			$items[] = $this->prepare_public_item( $language );
		}

		return new WP_REST_Response( $items, 200 );
	}

	/**
	 * POST: register a new language.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		// Sanitize defensively; the route's sanitize_callbacks run first in real
		// WP, but the controller must not trust that to have happened.
		$code       = LanguageValidator::sanitize_code( $request->get_param( 'code' ) );
		$url_prefix = LanguageValidator::sanitize_prefix( $request->get_param( 'url_prefix' ) );

		$code_valid = LanguageValidator::validate_code( $code );
		if ( is_wp_error( $code_valid ) ) {
			return $code_valid;
		}

		$prefix_valid = LanguageValidator::validate_prefix( $url_prefix );
		if ( is_wp_error( $prefix_valid ) ) {
			return $prefix_valid;
		}

		// A null/omitted text_direction is left '' so LanguageRepository::add()
		// derives the default from LanguagePresets/TextDirection itself, rather
		// than this controller forcing it to 'auto' upstream.
		$text_direction = $request->get_param( 'text_direction' );

		// The repository owns conflict detection (duplicate code / prefix) and the
		// registry invariants (one default, enabled default, first-is-default), so the
		// abilities and WP-CLI write paths share the exact same checks (DRY).
		$stored = $this->repository->create(
			array(
				'code'           => $code,
				'locale'         => sanitize_text_field( (string) $request->get_param( 'locale' ) ),
				'name'           => sanitize_text_field( (string) $request->get_param( 'name' ) ),
				'native_name'    => sanitize_text_field( (string) $request->get_param( 'native_name' ) ),
				'url_prefix'     => $url_prefix,
				'enabled'        => true,
				'is_default'     => (bool) $request->get_param( 'is_default' ),
				'text_direction' => null !== $text_direction ? LanguageValidator::sanitize_text_direction( $text_direction ) : '',
			)
		);

		if ( is_wp_error( $stored ) ) {
			return $stored;
		}

		return new WP_REST_Response( $this->prepare_public_item( Language::from_array( $stored ) ), 201 );
	}

	/**
	 * Shape a language into its public REST payload.
	 *
	 * @param Language $language Language.
	 * @return array<string,mixed>
	 */
	private function prepare_public_item( Language $language ) {
		return array(
			'code'                    => $language->code(),
			'locale'                  => $language->locale(),
			'name'                    => $language->name(),
			'native_name'             => $language->native_name(),
			'url_prefix'              => LanguagePrefix::for_language( $language ),
			'is_default'              => $language->is_default(),
			// The raw stored preference ('ltr'/'rtl'/'auto') alongside the
			// resolved effective value TextDirection::resolve() renders with
			// (always 'ltr'/'rtl') — a consumer that only wants to know which
			// direction to render (a headless frontend, the WPGraphQL adapter,
			// an agent) should read the latter, not re-derive it from 'auto'.
			'text_direction'          => $language->text_direction(),
			'resolved_text_direction' => TextDirection::resolve( $language ),
		);
	}
}
