<?php
/**
 * Current-language context service.
 *
 * @package WakaLang
 */

namespace WakaLang\Language;

use WakaLang\Infrastructure\RewriteRules;
use WakaLang\Routing\UrlPrefixParser;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves and caches the language for the current request.
 *
 * The URL prefix is authoritative. On a fully booted WordPress request the
 * rewrite query var (populated from the prefix) is used; otherwise the request
 * URI is parsed directly so the context is available early.
 */
class LanguageContext {

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $repository;

	/**
	 * URL prefix parser.
	 *
	 * @var UrlPrefixParser
	 */
	private $parser;

	/**
	 * Resolved current language code (null until first resolution).
	 *
	 * @var string|null
	 */
	private $current = null;

	/**
	 * Constructor.
	 *
	 * @param LanguageRepository $repository Language registry.
	 * @param UrlPrefixParser    $parser     URL prefix parser.
	 */
	public function __construct( LanguageRepository $repository, UrlPrefixParser $parser ) {
		$this->repository = $repository;
		$this->parser     = $parser;
	}

	/**
	 * The current language code (falls back to the default language).
	 *
	 * @return string
	 */
	public function get_current_language() {
		if ( null !== $this->current ) {
			return $this->current;
		}

		$detected      = $this->parser->parse_from_request();
		$this->current = ( null !== $detected ) ? $detected : $this->repository->default_code();

		return $this->current;
	}

	/**
	 * Override the current language (e.g. from the rewrite query var).
	 *
	 * @param string $code Language code.
	 * @return void
	 */
	public function set_current_language( $code ) {
		$this->current = (string) $code;
	}

	/**
	 * Whether the current request is on the default language.
	 *
	 * @return bool
	 */
	public function is_default() {
		return $this->get_current_language() === $this->repository->default_code();
	}

	/**
	 * Finalise the current language on a booted request and announce switches.
	 *
	 * @return void
	 */
	public function boot() {
		// Reset the cache so each request resolves the language afresh from the
		// URL and/or query var. Stale values from a previous request (e.g. in
		// WP integration tests where the same process serves multiple go_to()
		// calls) would otherwise bleed into subsequent requests.
		$this->current = null;

		if ( function_exists( 'get_query_var' ) ) {
			$from_query = (string) get_query_var( RewriteRules::QUERY_VAR );

			if ( '' !== $from_query && $this->repository->is_valid_code( $from_query ) ) {
				$this->current = $from_query;
			}
		}

		$current = $this->get_current_language();
		$default = $this->repository->default_code();

		if ( '' !== $current && $current !== $default ) {
			/**
			 * Fires when a request resolves to a non-default language.
			 *
			 * @since 0.1.0
			 *
			 * @param string $current Resolved language code.
			 * @param string $default Default language code.
			 */
			do_action( 'wakalang_language_switched', $current, $default );
		}
	}
}
