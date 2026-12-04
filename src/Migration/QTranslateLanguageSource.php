<?php
/**
 * The qTranslate-XT language registry as a migration source (Issue #739).
 *
 * @package WakaLang
 */

namespace WakaLang\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Reads qTranslate-XT's language options so {@see Migrator} can register the
 * missing languages with its usual conflict handling.
 *
 * It carries no relationships: qTranslate-XT keeps every language inside one
 * post, so the groups only exist after {@see QTranslateImporter} splits the
 * posts. That is also why this source is not one of the generic migration
 * sources (`wp wakalang migrate <source>`, the Tools screen, cutover): a
 * relationship-only import would find nothing to link.
 *
 * Options read (all left untouched): `qtranslate_enabled_languages`,
 * `qtranslate_default_language`, `qtranslate_locales`,
 * `qtranslate_language_names`.
 */
class QTranslateLanguageSource implements MigrationSource {

	/**
	 * {@inheritDoc}
	 */
	public function id() {
		return 'qtranslate';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label() {
		return 'qTranslate-XT';
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_available() {
		return ! empty( $this->enabled_codes() );
	}

	/**
	 * {@inheritDoc}
	 */
	public function languages() {
		$default = $this->default_code();
		$locales = $this->option_map( 'qtranslate_locales' );
		$names   = $this->option_map( 'qtranslate_language_names' );
		$out     = array();

		foreach ( $this->enabled_codes() as $code ) {
			$name  = isset( $names[ $code ] ) && '' !== $names[ $code ] ? $names[ $code ] : $code;
			$out[] = array(
				'code'        => $code,
				'locale'      => isset( $locales[ $code ] ) ? $locales[ $code ] : '',
				'name'        => $name,
				'native_name' => $name,
				'url_prefix'  => $code,
				'is_default'  => $code === $default,
			);
		}

		return $out;
	}

	/**
	 * {@inheritDoc}
	 */
	public function relationships() {
		return array();
	}

	/**
	 * The enabled qTranslate-XT language codes, normalised and validated.
	 *
	 * @return string[]
	 */
	public function enabled_codes() {
		$raw   = get_option( 'qtranslate_enabled_languages', array() );
		$codes = array();

		foreach ( is_array( $raw ) ? $raw : array() as $code ) {
			$code = self::normalize_code( $code );
			if ( '' !== $code && ! in_array( $code, $codes, true ) ) {
				$codes[] = $code;
			}
		}

		return $codes;
	}

	/**
	 * The default qTranslate-XT language code ('' when unset or invalid).
	 *
	 * @return string
	 */
	public function default_code() {
		return self::normalize_code( get_option( 'qtranslate_default_language', '' ) );
	}

	/**
	 * A WakaLang-compatible language code, or '' when the value is not one.
	 *
	 * @param mixed $code Raw code.
	 * @return string
	 */
	public static function normalize_code( $code ) {
		$code = is_scalar( $code ) ? strtolower( trim( (string) $code ) ) : '';

		return 1 === preg_match( '/^[a-z]{2,3}$/', $code ) ? $code : '';
	}

	/**
	 * A code-keyed string map from an option.
	 *
	 * @param string $option Option name.
	 * @return array<string,string>
	 */
	private function option_map( $option ) {
		$raw = get_option( $option, array() );
		$out = array();

		foreach ( is_array( $raw ) ? $raw : array() as $code => $value ) {
			$code = self::normalize_code( $code );
			if ( '' !== $code && is_scalar( $value ) ) {
				$out[ $code ] = sanitize_text_field( (string) $value );
			}
		}

		return $out;
	}
}
