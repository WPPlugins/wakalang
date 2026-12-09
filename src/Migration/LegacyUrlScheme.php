<?php
/**
 * How a migration source's plugin formatted its language URLs.
 *
 * @package WakaLang
 */

namespace WakaLang\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Describes how the plugin being migrated away from put the language into its
 * public URLs, so the cutover's URL diff can rebuild each object's *old* URL
 * from the source plugin's own settings instead of trusting whatever
 * `get_permalink()` happens to return at preflight time (which depends on
 * whether that plugin, or WakaLang's own link filters, are active — W8).
 *
 * Three formats, matching WPML's `language_negotiation_type`:
 *
 * - `directory` (1): `/{code}/slug/`; the default language is unprefixed unless
 *   `prefix_default` is set (WPML's "Use directory for default language").
 * - `domain` (2): the default language on the site's own host, every other
 *   language on its configured host.
 * - `parameter` (3): `/slug/?lang={code}`; the default language carries no
 *   parameter.
 *
 * Pure data: the URL arithmetic lives in {@see UrlDiffBuilder}.
 */
class LegacyUrlScheme {

	const DIRECTORY = 'directory';
	const DOMAIN    = 'domain';
	const PARAMETER = 'parameter';

	/**
	 * Query parameter of the `parameter` format.
	 */
	const QUERY_VAR = 'lang';

	/**
	 * Format (one of the class constants).
	 *
	 * @var string
	 */
	private $mode;

	/**
	 * Default language code of the source.
	 *
	 * @var string
	 */
	private $default_code;

	/**
	 * Source language codes (the `directory` format uses the code as directory).
	 *
	 * @var string[]
	 */
	private $codes;

	/**
	 * Whether the default language is also prefixed (`directory` format).
	 *
	 * @var bool
	 */
	private $prefix_default;

	/**
	 * Language code => host (`domain` format; may carry a `:port`).
	 *
	 * @var array<string,string>
	 */
	private $domains;

	/**
	 * Constructor.
	 *
	 * @param string               $mode           Format (class constant); unknown values fall back to `directory`.
	 * @param string               $default_code   Default language code.
	 * @param string[]             $codes          Source language codes.
	 * @param bool                 $prefix_default Whether the default language is prefixed too.
	 * @param array<string,string> $domains        Language code => host.
	 */
	public function __construct( $mode, $default_code, array $codes, $prefix_default = false, array $domains = array() ) {
		$mode = (string) $mode;

		$this->mode           = in_array( $mode, array( self::DIRECTORY, self::DOMAIN, self::PARAMETER ), true ) ? $mode : self::DIRECTORY;
		$this->default_code   = (string) $default_code;
		$this->codes          = array_values(
			array_filter(
				array_map( 'strval', $codes ),
				static function ( $code ) {
					return '' !== $code;
				}
			)
		);
		$this->prefix_default = (bool) $prefix_default;
		$this->domains        = array();

		foreach ( $domains as $code => $host ) {
			$host = self::normalize_host( $host );

			if ( '' !== $host ) {
				$this->domains[ (string) $code ] = $host;
			}
		}
	}

	/**
	 * Build the scheme from WPML's `icl_sitepress_settings` option value.
	 *
	 * Missing or unreadable settings fall back to WPML's own default: directory
	 * format with the default language unprefixed.
	 *
	 * @param mixed    $settings `icl_sitepress_settings` value.
	 * @param string[] $codes    WPML language codes.
	 * @return self
	 */
	public static function from_wpml_settings( $settings, array $codes ) {
		$settings = is_array( $settings ) ? $settings : array();
		$types    = array(
			WpmlReader::NEGOTIATION_DIRECTORY => self::DIRECTORY,
			WpmlReader::NEGOTIATION_DOMAIN    => self::DOMAIN,
			WpmlReader::NEGOTIATION_PARAMETER => self::PARAMETER,
		);
		$type     = isset( $settings['language_negotiation_type'] ) ? (int) $settings['language_negotiation_type'] : WpmlReader::NEGOTIATION_DIRECTORY;
		$urls     = isset( $settings['urls'] ) && is_array( $settings['urls'] ) ? $settings['urls'] : array();
		$domains  = isset( $settings['language_domains'] ) && is_array( $settings['language_domains'] ) ? $settings['language_domains'] : array();

		return new self(
			isset( $types[ $type ] ) ? $types[ $type ] : self::DIRECTORY,
			isset( $settings['default_language'] ) ? (string) $settings['default_language'] : '',
			$codes,
			! empty( $urls['directory_for_default_language'] ),
			$domains
		);
	}

	/**
	 * Format (one of the class constants).
	 *
	 * @return string
	 */
	public function mode() {
		return $this->mode;
	}

	/**
	 * Whether a language is the source's default language.
	 *
	 * @param string $code Language code.
	 * @return bool
	 */
	public function is_default( $code ) {
		return '' !== $this->default_code && (string) $code === $this->default_code;
	}

	/**
	 * Source language codes (directory segments a permalink may already carry).
	 *
	 * @return string[]
	 */
	public function codes() {
		return $this->codes;
	}

	/**
	 * Whether the default language is prefixed too (`directory` format).
	 *
	 * @return bool
	 */
	public function prefixes_default() {
		return $this->prefix_default;
	}

	/**
	 * The host (with optional `:port`) of a language in the `domain` format, or
	 * null when none is configured.
	 *
	 * @param string $code Language code.
	 * @return string|null
	 */
	public function domain( $code ) {
		return isset( $this->domains[ (string) $code ] ) ? $this->domains[ (string) $code ] : null;
	}

	/**
	 * Reduce a configured domain (`en.example.com`, `https://en.example.com/`)
	 * to `host[:port]`.
	 *
	 * @param mixed $value Configured value.
	 * @return string
	 */
	private static function normalize_host( $value ) {
		$value = trim( (string) $value );

		if ( '' === $value ) {
			return '';
		}

		$parts = wp_parse_url( false === strpos( $value, '://' ) ? 'http://' . $value : $value );

		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}

		return strtolower( (string) $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
	}
}
