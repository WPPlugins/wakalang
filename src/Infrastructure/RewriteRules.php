<?php
/**
 * URL-prefix rewrite rules for language routing.
 *
 * @package WakaLang
 */

namespace WakaLang\Infrastructure;

use WakaLang\Language\LanguagePrefix;
use WakaLang\Language\LanguageRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Mirrors every core rewrite rule behind a language prefix (/ja/…, /en/…),
 * capturing the language into a query var. This is the "prefix_all" URL mode.
 */
class RewriteRules {

	const QUERY_VAR = 'wakalang_lang';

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
	 * Register the rewrite filters.
	 *
	 * @return void
	 */
	public function register() {
		add_filter( 'query_vars', array( $this, 'register_query_var' ) );
		add_filter( 'rewrite_rules_array', array( $this, 'add_prefix_rules' ) );
	}

	/**
	 * Expose the language query var.
	 *
	 * @param string[] $vars Registered query vars.
	 * @return string[]
	 */
	public function register_query_var( $vars ) {
		$vars   = (array) $vars;
		$vars[] = self::QUERY_VAR;

		return $vars;
	}

	/**
	 * Prepend language-prefixed variants of every existing rewrite rule.
	 *
	 * @param array<string,string> $rules Existing rewrite rules.
	 * @return array<string,string>
	 */
	public function add_prefix_rules( $rules ) {
		$rules = (array) $rules;

		$prefixes = $this->enabled_prefixes_for_mode();

		if ( empty( $prefixes ) ) {
			return $rules;
		}

		$alternation = implode( '|', array_map( 'preg_quote', $prefixes ) );
		$prefixed    = array();

		foreach ( $rules as $pattern => $query ) {
			// Shift every $matches[n] reference by one because the language
			// capture group is inserted as group 1.
			$shifted = preg_replace_callback(
				'/\$matches\[(\d+)\]/',
				static function ( $matches ) {
					return '$matches[' . ( (int) $matches[1] + 1 ) . ']';
				},
				$query
			);

			$pattern                  = $this->strip_leading_anchor( $pattern );
			$new_pattern              = '(' . $alternation . ')/' . $pattern;
			$prefixed[ $new_pattern ] = $shifted . '&' . self::QUERY_VAR . '=$matches[1]';
		}

		// Prefixed rules first so they take precedence over their bare variants.
		return $prefixed + $rules;
	}

	/**
	 * Enabled URL prefixes that should be routable in the current URL mode.
	 *
	 * @return string[]
	 */
	private function enabled_prefixes_for_mode() {
		$default  = $this->repository->default_code();
		$hide     = $this->options->hides_default_prefix();
		$prefixes = array();

		foreach ( $this->repository->enabled() as $language ) {
			if ( $hide && $language->code() === $default ) {
				continue;
			}

			foreach ( LanguagePrefix::routable( $language->url_prefix(), $language->code() ) as $prefix ) {
				$prefixes[] = $prefix;
			}
		}

		return array_values( array_unique( $prefixes ) );
	}

	/**
	 * Remove a leading regex start anchor before composing a prefixed rule.
	 *
	 * @param string $pattern Rewrite regex.
	 * @return string
	 */
	private function strip_leading_anchor( $pattern ) {
		return ( '^' === substr( (string) $pattern, 0, 1 ) ) ? substr( (string) $pattern, 1 ) : (string) $pattern;
	}
}
