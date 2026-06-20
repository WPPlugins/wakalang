<?php
/**
 * REST controller for the language registry (namespace wakalang/v1).
 *
 * @package WakaLang
 */

namespace WakaLang\Rest;

use WakaLang\Language\Language;
use WakaLang\Language\LanguageRepository;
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

	/**
	 * REST namespace.
	 */
	const REST_NAMESPACE = 'wakalang/v1';

	/**
	 * REST base (relative to the namespace).
	 */
	const REST_BASE = 'languages';

	/**
	 * RFC-ish language code shape (e.g. "ja", "en", "pt-BR", "fil").
	 */
	const CODE_PATTERN = '/^[a-z]{2,3}(-[a-zA-Z]{2,4})?$/';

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
			'code'        => array(
				'required'          => true,
				'type'              => 'string',
				'description'       => __( 'Language code (e.g. "ja", "en", "pt-BR").', 'wakalang' ),
				'sanitize_callback' => array( __CLASS__, 'sanitize_language_code' ),
				'validate_callback' => array( __CLASS__, 'validate_language_code' ),
			),
			'url_prefix'  => array(
				'required'          => true,
				'type'              => 'string',
				'description'       => __( 'URL prefix segment (e.g. "ja", "en").', 'wakalang' ),
				'sanitize_callback' => array( __CLASS__, 'sanitize_url_prefix' ),
				'validate_callback' => array( __CLASS__, 'validate_url_prefix' ),
			),
			'locale'      => array(
				'type'              => 'string',
				'description'       => __( 'WordPress locale (e.g. "ja", "en_US").', 'wakalang' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
			'name'        => array(
				'type'              => 'string',
				'description'       => __( 'English display name.', 'wakalang' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
			'native_name' => array(
				'type'              => 'string',
				'description'       => __( 'Native display name.', 'wakalang' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
			'is_default'  => array(
				'type'              => 'boolean',
				'default'           => false,
				'description'       => __( 'Whether this language becomes the site default.', 'wakalang' ),
				'sanitize_callback' => 'rest_sanitize_boolean',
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

		if ( ! current_user_can( 'manage_options' ) ) {
			return new WP_Error(
				'wakalang_rest_forbidden',
				__( 'You are not allowed to manage languages.', 'wakalang' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		return true;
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
		$code       = self::sanitize_language_code( $request->get_param( 'code' ) );
		$url_prefix = self::sanitize_url_prefix( $request->get_param( 'url_prefix' ) );

		$code_valid = self::validate_language_code( $code );
		if ( is_wp_error( $code_valid ) ) {
			return $code_valid;
		}

		$prefix_valid = self::validate_url_prefix( $url_prefix );
		if ( is_wp_error( $prefix_valid ) ) {
			return $prefix_valid;
		}

		if ( null !== $this->repository->get( $code ) ) {
			return new WP_Error(
				'wakalang_language_exists',
				__( 'A language with this code already exists.', 'wakalang' ),
				array( 'status' => 409 )
			);
		}

		if ( $this->repository->has_prefix( $url_prefix ) ) {
			return new WP_Error(
				'wakalang_prefix_exists',
				__( 'A language with this URL prefix already exists.', 'wakalang' ),
				array( 'status' => 409 )
			);
		}

		// The repository owns the registry invariants (one default, enabled
		// default, first-language-is-default) shared with the admin write path.
		$stored = $this->repository->add(
			array(
				'code'        => $code,
				'locale'      => sanitize_text_field( (string) $request->get_param( 'locale' ) ),
				'name'        => sanitize_text_field( (string) $request->get_param( 'name' ) ),
				'native_name' => sanitize_text_field( (string) $request->get_param( 'native_name' ) ),
				'url_prefix'  => $url_prefix,
				'enabled'     => true,
				'is_default'  => (bool) $request->get_param( 'is_default' ),
			)
		);

		return new WP_REST_Response( $this->prepare_public_item( Language::from_array( $stored ) ), 201 );
	}

	/**
	 * Validate a language code (validate_callback).
	 *
	 * @param mixed $value Candidate code.
	 * @return true|WP_Error
	 */
	public static function validate_language_code( $value ) {
		if ( is_string( $value ) && preg_match( self::CODE_PATTERN, $value ) ) {
			return true;
		}

		return new WP_Error(
			'wakalang_invalid_code',
			__( 'Language code must look like "ja", "en", or "pt-BR".', 'wakalang' ),
			array( 'status' => 400 )
		);
	}

	/**
	 * Validate a URL prefix (validate_callback).
	 *
	 * @param mixed $value Candidate prefix.
	 * @return true|WP_Error
	 */
	public static function validate_url_prefix( $value ) {
		if ( is_string( $value ) && '' !== self::sanitize_url_prefix( $value ) ) {
			return true;
		}

		return new WP_Error(
			'wakalang_invalid_prefix',
			__( 'URL prefix must be a non-empty URL-safe slug.', 'wakalang' ),
			array( 'status' => 400 )
		);
	}

	/**
	 * Sanitize a language code (sanitize_callback).
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function sanitize_language_code( $value ) {
		return sanitize_key( (string) $value );
	}

	/**
	 * Sanitize a URL prefix (sanitize_callback).
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function sanitize_url_prefix( $value ) {
		return sanitize_title( (string) $value );
	}

	/**
	 * Shape a language into its public REST payload.
	 *
	 * @param Language $language Language.
	 * @return array<string,mixed>
	 */
	private function prepare_public_item( Language $language ) {
		return array(
			'code'        => $language->code(),
			'locale'      => $language->locale(),
			'name'        => $language->name(),
			'native_name' => $language->native_name(),
			'url_prefix'  => $language->url_prefix(),
			'is_default'  => $language->is_default(),
		);
	}
}
