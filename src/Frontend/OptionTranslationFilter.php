<?php
/**
 * Serves migrated per-language theme/plugin option strings on the front end.
 *
 * @package WakaLang
 */

namespace WakaLang\Frontend;

use WakaLang\Infrastructure\OptionTranslations;
use WakaLang\Language\LanguageRepository;
use WakaLang\Routing\UrlPrefixParser;

defined( 'ABSPATH' ) || exit;

/**
 * Applies the option-string translations imported from WPML admin texts
 * ({@see OptionTranslations}) when the visitor browses a non-default language
 * (URL prefix is the source of truth, PRODUCT_SPEC §2.1).
 *
 * Hooks `option_{name}` only for options that have stored translations, so a
 * site that never imported anything adds no filters. Only a leaf that exists in
 * the current option value and is a string is replaced: the option's structure
 * and types never change, and a key the theme/plugin has since removed is left
 * alone. Admin, AJAX, cron and REST requests ({@see FrontRequestGuard}) and the
 * default language pass the original through.
 */
class OptionTranslationFilter {

	use FrontRequestGuard;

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
	 * Translation store.
	 *
	 * @var OptionTranslations
	 */
	private $store;

	/**
	 * Memoised target language (null = pass through).
	 *
	 * @var string|null
	 */
	private $target_code;

	/**
	 * Whether the target language has been resolved.
	 *
	 * @var bool
	 */
	private $resolved = false;

	/**
	 * Constructor.
	 *
	 * @param LanguageRepository $repository Language registry.
	 * @param UrlPrefixParser    $parser     URL prefix parser.
	 * @param OptionTranslations $store      Translation store.
	 */
	public function __construct( LanguageRepository $repository, UrlPrefixParser $parser, OptionTranslations $store ) {
		$this->repository = $repository;
		$this->parser     = $parser;
		$this->store      = $store;
	}

	/**
	 * Hook `option_{name}` for every option with stored translations.
	 *
	 * Runs on every request, so it reads the map only when the autoloaded
	 * options hold it ({@see OptionTranslations::is_autoloaded()}).
	 *
	 * @return void
	 */
	public function register() {
		// A site that imported no option strings has no stored map: skip the
		// lookup, which would query the database on every request (#1083).
		if ( ! $this->store->is_autoloaded() ) {
			return;
		}

		foreach ( $this->store->option_names() as $option ) {
			add_filter( 'option_' . $option, array( $this, 'filter_option' ), 10, 2 );
		}
	}

	/**
	 * Replace translated leaves of an option for the current language.
	 *
	 * @param mixed  $value  Option value (already unserialised).
	 * @param string $option Option name.
	 * @return mixed
	 */
	public function filter_option( $value, $option = '' ) {
		$code = $this->current_code();

		if ( null === $code || ! OptionTranslations::is_allowed_option( (string) $option ) ) {
			return $value;
		}

		foreach ( $this->store->entries( $code, (string) $option ) as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['path'], $entry['value'] ) || ! is_array( $entry['path'] ) ) {
				continue;
			}
			$value = self::replace_leaf( $value, array_values( $entry['path'] ), (string) $entry['value'] );
		}

		return $value;
	}

	/**
	 * Replace the string at a key path; any other shape is returned unchanged.
	 *
	 * @param mixed             $value       Current (sub)value.
	 * @param array<int,string> $path        Remaining key path.
	 * @param string            $replacement Translation.
	 * @return mixed
	 */
	public static function replace_leaf( $value, array $path, $replacement ) {
		if ( empty( $path ) ) {
			return is_string( $value ) ? $replacement : $value;
		}

		$key  = array_shift( $path );
		$rest = $path;

		if ( is_array( $value ) ) {
			if ( array_key_exists( $key, $value ) ) {
				$value[ $key ] = self::replace_leaf( $value[ $key ], $rest, $replacement );
			}
			return $value;
		}

		if ( is_object( $value ) && property_exists( $value, $key ) ) {
			$value       = clone $value;
			$value->$key = self::replace_leaf( $value->$key, $rest, $replacement );
		}

		return $value;
	}

	/**
	 * The non-default language to translate into, or null.
	 *
	 * @return string|null
	 */
	private function current_code() {
		if ( $this->resolved ) {
			return $this->target_code;
		}

		$this->resolved = true;

		if ( ! $this->is_front_request() ) {
			return null;
		}

		$code = $this->parser->parse_from_request();

		if ( null === $code || $code === $this->repository->default_code() ) {
			return null;
		}

		$language = $this->repository->get( $code );
		if ( ! $language || ! $language->is_enabled() ) {
			return null;
		}

		$this->target_code = $code;

		return $code;
	}
}
