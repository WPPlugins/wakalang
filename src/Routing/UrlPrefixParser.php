<?php
/**
 * Resolves the language implied by a URL's prefix segment.
 *
 * @package WakaLang
 */

namespace WakaLang\Routing;

use WakaLang\Infrastructure\Options;
use WakaLang\Language\LanguageRepository;

defined( 'ABSPATH' ) || exit;

/**
 * The URL prefix is the source of truth for the current language.
 */
class UrlPrefixParser {

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $repository;

	/**
	 * Options gateway.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Constructor.
	 *
	 * @param LanguageRepository $repository Language registry.
	 * @param Options|null       $options    Options gateway.
	 */
	public function __construct( LanguageRepository $repository, ?Options $options = null ) {
		$this->repository = $repository;
		$this->options    = $options ? $options : new Options();
	}

	/**
	 * Parse the language code from a URL or path.
	 *
	 * @param string $path URL or path (absolute or relative).
	 * @return string|null Language code, or null when no known prefix is present.
	 */
	public function parse( $path ) {
		$segment = $this->first_segment( (string) $path );

		if ( '' === $segment ) {
			return null;
		}

		$language = $this->repository->get_by_prefix( $segment );

		if ( ! $language ) {
			return null;
		}

		if ( $this->options->hides_default_prefix() && $language->code() === $this->repository->default_code() ) {
			return null;
		}

		return $language->code();
	}

	/**
	 * Parse the language code from the current request URI.
	 *
	 * @return string|null Language code, or null when no known prefix is present.
	 */
	public function parse_from_request() {
		$uri = isset( $_SERVER['REQUEST_URI'] )
			? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) )
			: '';

		return $this->parse( $uri );
	}

	/**
	 * Extract the first path segment, ignoring scheme/host/query.
	 *
	 * @param string $path URL or path.
	 * @return string
	 */
	private function first_segment( $path ) {
		$only_path = wp_parse_url( $path, PHP_URL_PATH );

		if ( ! is_string( $only_path ) ) {
			return '';
		}

		$trimmed = trim( $only_path, '/' );

		if ( '' === $trimmed ) {
			return '';
		}

		$parts = explode( '/', $trimmed );

		return $parts[0];
	}
}
