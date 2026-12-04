<?php
/**
 * URL-driven current language text bindings.
 *
 * @package WakaLang
 */

namespace WakaLang\Blocks;

use WakaLang\Language\LanguageRepository;
use WakaLang\Language\TextDirection;
use WakaLang\Routing\UrlPrefixParser;

defined( 'ABSPATH' ) || exit;

/** Shares language labels between public blocks and the existing preview UI. */
class LanguageBinding {

	const SOURCE = 'wakalang/language';
	const FIELDS = array( 'name', 'native_name', 'code', 'direction' );

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $languages;

	/**
	 * URL language parser.
	 *
	 * @var UrlPrefixParser
	 */
	private $parser;

	/**
	 * Constructor.
	 *
	 * @param LanguageRepository $languages Language registry.
	 * @param UrlPrefixParser    $parser URL language parser.
	 */
	public function __construct( LanguageRepository $languages, UrlPrefixParser $parser ) {
		$this->languages = $languages;
		$this->parser    = $parser;
	}

	/**
	 * Feature-detect the server API; share the existing editor bundle.
	 *
	 * @return void
	 */
	public function register() {
		if ( ! function_exists( 'register_block_bindings_source' ) ) {
			return;
		}
		add_action( 'init', array( $this, 'register_source' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue' ), 11 );
	}

	/**
	 * Register the public resolver.
	 *
	 * @return void
	 */
	public function register_source() {
		register_block_bindings_source(
			self::SOURCE,
			array(
				'label'              => __( 'Current language', 'wakalang' ),
				'get_value_callback' => array( $this, 'get_value' ),
			)
		);
	}

	/**
	 * Resolve independently of post context, admin locale and cookies.
	 *
	 * @param array<string,mixed> $args Binding arguments.
	 * @param \WP_Block           $block Block instance.
	 * @param string              $attribute Target attribute.
	 * @return string|null
	 */
	public function get_value( $args, $block, $attribute ) {
		if ( ( SiteStringBinding::attributes()[ $block->name ] ?? null ) !== $attribute ) {
			return null;
		}
		$code = $this->parser->parse_from_request() ?? $this->languages->default_code();
		return $this->resolve( $code, $args['field'] ?? null );
	}

	/**
	 * Escaped rich-text value using the registry's existing label fallbacks.
	 *
	 * @param string $code Registered language code, preserving BCP47 subtags.
	 * @param mixed  $field Requested field.
	 * @return string
	 */
	public function resolve( $code, $field ) {
		$language = $this->languages->get( $code );
		if ( ! $language || ! $language->is_enabled() || ! in_array( $field, self::FIELDS, true ) ) {
			return '';
		}
		return 'direction' === $field ? TextDirection::resolve( $language ) : esc_html( $language->display_name( 'native_name' === $field ? 'native' : $field ) );
	}

	/**
	 * Provide public registry labels to the shared editor-only preview state.
	 *
	 * @return void
	 */
	public function enqueue() {
		if ( ! wp_script_is( SiteStringBinding::HANDLE, 'enqueued' ) ) {
			return;
		}
		$values = array();
		foreach ( $this->languages->enabled() as $language ) {
			foreach ( self::FIELDS as $field ) {
				$values[ $language->code() ][ $field ] = $this->resolve( $language->code(), $field );
			}
		}
		wp_localize_script( SiteStringBinding::HANDLE, 'wakalangLanguage', $values );
	}
}
