<?php
/**
 * Language value object.
 *
 * @package WakaLang
 */

namespace WakaLang\Language;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable representation of a single configured language.
 */
class Language {

	/**
	 * Language code (e.g. "ja", "en").
	 *
	 * @var string
	 */
	private $code;

	/**
	 * WordPress locale (e.g. "ja", "en_US").
	 *
	 * @var string
	 */
	private $locale;

	/**
	 * English display name.
	 *
	 * @var string
	 */
	private $name;

	/**
	 * Native display name.
	 *
	 * @var string
	 */
	private $native_name;

	/**
	 * URL prefix segment (e.g. "ja", "en").
	 *
	 * @var string
	 */
	private $url_prefix;

	/**
	 * Whether the language is enabled.
	 *
	 * @var bool
	 */
	private $enabled;

	/**
	 * Whether the language is the site default.
	 *
	 * @var bool
	 */
	private $is_default;

	/**
	 * Configured text direction: 'ltr', 'rtl', or 'auto' (derive from the code/
	 * locale via {@see TextDirection}). Issue #707.
	 *
	 * @var string
	 */
	private $text_direction;

	/**
	 * Constructor.
	 *
	 * @param string $code           Language code.
	 * @param string $locale         WordPress locale.
	 * @param string $name           English display name.
	 * @param string $native_name    Native display name.
	 * @param string $url_prefix     URL prefix segment.
	 * @param bool   $enabled        Whether enabled.
	 * @param bool   $is_default     Whether the site default.
	 * @param string $text_direction 'ltr', 'rtl', or 'auto' (default).
	 */
	public function __construct( $code, $locale, $name, $native_name, $url_prefix, $enabled, $is_default, $text_direction = 'auto' ) {
		$this->code           = (string) $code;
		$this->locale         = (string) $locale;
		$this->name           = (string) $name;
		$this->native_name    = (string) $native_name;
		$this->url_prefix     = (string) $url_prefix;
		$this->enabled        = (bool) $enabled;
		$this->is_default     = (bool) $is_default;
		$this->text_direction = in_array( (string) $text_direction, array( 'ltr', 'rtl', 'auto' ), true ) ? (string) $text_direction : 'auto';
	}

	/**
	 * Build a Language from a stored registry row.
	 *
	 * @param array<string,mixed> $data Registry row.
	 * @return self
	 */
	public static function from_array( array $data ) {
		return new self(
			isset( $data['code'] ) ? $data['code'] : '',
			isset( $data['locale'] ) ? $data['locale'] : '',
			isset( $data['name'] ) ? $data['name'] : '',
			isset( $data['native_name'] ) ? $data['native_name'] : '',
			isset( $data['url_prefix'] ) ? $data['url_prefix'] : '',
			! empty( $data['enabled'] ),
			! empty( $data['is_default'] ),
			isset( $data['text_direction'] ) ? $data['text_direction'] : 'auto'
		);
	}

	/**
	 * Export to a registry row.
	 *
	 * @return array<string,mixed>
	 */
	public function to_array() {
		return array(
			'code'           => $this->code,
			'locale'         => $this->locale,
			'name'           => $this->name,
			'native_name'    => $this->native_name,
			'url_prefix'     => $this->url_prefix,
			'enabled'        => $this->enabled,
			'is_default'     => $this->is_default,
			'text_direction' => $this->text_direction,
		);
	}

	/**
	 * Language code.
	 *
	 * @return string
	 */
	public function code() {
		return $this->code;
	}

	/**
	 * WordPress locale.
	 *
	 * @return string
	 */
	public function locale() {
		return $this->locale;
	}

	/**
	 * English display name.
	 *
	 * @return string
	 */
	public function name() {
		return $this->name;
	}

	/**
	 * Native display name.
	 *
	 * @return string
	 */
	public function native_name() {
		return $this->native_name;
	}

	/**
	 * A human label for the language, falling back through empty values.
	 *
	 * @param string $mode 'native' (default), 'name', or 'code'.
	 * @return string
	 */
	public function display_name( $mode = 'native' ) {
		if ( 'code' === $mode ) {
			return $this->code;
		}

		if ( 'name' === $mode ) {
			return $this->name ? $this->name : $this->code;
		}

		return $this->native_name ? $this->native_name : ( $this->name ? $this->name : $this->code );
	}

	/**
	 * URL prefix segment.
	 *
	 * @return string
	 */
	public function url_prefix() {
		return $this->url_prefix;
	}

	/**
	 * Whether the language is enabled.
	 *
	 * @return bool
	 */
	public function is_enabled() {
		return $this->enabled;
	}

	/**
	 * Whether the language is the site default.
	 *
	 * @return bool
	 */
	public function is_default() {
		return $this->is_default;
	}

	/**
	 * Configured text direction preference: 'ltr', 'rtl', or 'auto'.
	 *
	 * 'auto' means the effective direction is derived from the code/locale at
	 * render time — see {@see TextDirection::resolve()}. This accessor returns
	 * the raw stored preference, not the resolved 'ltr'/'rtl' value.
	 *
	 * @return string
	 */
	public function text_direction() {
		return $this->text_direction;
	}
}
