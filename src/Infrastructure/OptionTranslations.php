<?php
/**
 * Per-language values for theme/plugin option strings migrated from WPML.
 *
 * @package WakaLang
 */

namespace WakaLang\Infrastructure;

defined( 'ABSPATH' ) || exit;

/**
 * Stores language-specific replacements for leaf strings inside theme/plugin
 * options, imported from WPML "admin texts" by `wp wakalang migrate-strings
 * wpml` (PRODUCT_SPEC §2.6 migration exception, §5.2
 * "wakalang_option_translations").
 *
 * Shape: `['<lang>' => ['<option>' => [['path' => ['k1', 'k2'], 'value' => '...'], ...]]]`.
 * An empty path means the option itself is a scalar string. The default
 * language is never stored. Migration-only: there is no editing UI, and the
 * store is kept separate from {@see StringTranslations} so that the core
 * "site face" store keeps its fixed field list.
 */
class OptionTranslations {

	const OPTION = 'wakalang_option_translations';

	/**
	 * Options this store must never override: WakaLang's own options, URL
	 * options, and fields already owned by {@see StringTranslations}.
	 */
	const RESERVED_OPTIONS = array( 'siteurl', 'home', 'blogname', 'blogdescription' );

	/**
	 * Whether an option name may be stored and filtered.
	 *
	 * @param string $option Option name.
	 * @return bool
	 */
	public static function is_allowed_option( $option ) {
		$option = (string) $option;

		if ( '' === $option || strlen( $option ) > 191 || ! preg_match( '/^[A-Za-z0-9_\-]+$/', $option ) ) {
			return false;
		}

		if ( 0 === strpos( strtolower( $option ), 'wakalang' ) ) {
			return false;
		}

		return ! in_array( $option, self::RESERVED_OPTIONS, true );
	}

	/**
	 * Read the stored map (shape documented on the class; read defensively).
	 *
	 * @return array<string,mixed>
	 */
	public function get_all() {
		$saved = get_option( self::OPTION, array() );

		return is_array( $saved ) ? $saved : array();
	}

	/**
	 * Whether a map is stored, answered from the autoloaded options.
	 *
	 * {@see update()} always stores the map autoloaded, so a map that is not
	 * among the autoloaded options is not stored at all. The boot path asks
	 * this first: get_option() on a missing option queries the database on
	 * every request, while the autoloaded options are already loaded
	 * (Issue #1083).
	 *
	 * @return bool
	 */
	public function is_autoloaded() {
		$all = wp_load_alloptions();

		return array_key_exists( self::OPTION, $all );
	}

	/**
	 * Every option name with at least one stored translation.
	 *
	 * @return array<int,string>
	 */
	public function option_names() {
		$names = array();

		foreach ( $this->get_all() as $options ) {
			if ( ! is_array( $options ) ) {
				continue;
			}
			foreach ( array_keys( $options ) as $option ) {
				if ( self::is_allowed_option( $option ) ) {
					$names[ (string) $option ] = true;
				}
			}
		}

		return array_keys( $names );
	}

	/**
	 * Entries for one language and option.
	 *
	 * @param string $language_code Language code.
	 * @param string $option        Option name.
	 * @return array<mixed> `{path, value}` entries (validate before use).
	 */
	public function entries( $language_code, $option ) {
		$all = $this->get_all();

		if ( ! isset( $all[ $language_code ][ $option ] ) || ! is_array( $all[ $language_code ][ $option ] ) ) {
			return array();
		}

		return $all[ $language_code ][ $option ];
	}

	/**
	 * Whether a non-empty value is stored for a language, option and path.
	 *
	 * @param array<string,mixed> $map           Map in the stored shape.
	 * @param string              $language_code Language code.
	 * @param string              $option        Option name.
	 * @param array<int,string>   $path          Key path.
	 * @return bool
	 */
	public static function has_entry( array $map, $language_code, $option, array $path ) {
		if ( ! isset( $map[ $language_code ][ $option ] ) || ! is_array( $map[ $language_code ][ $option ] ) ) {
			return false;
		}

		foreach ( $map[ $language_code ][ $option ] as $entry ) {
			if ( is_array( $entry ) && isset( $entry['path'], $entry['value'] ) && $entry['path'] === $path && '' !== $entry['value'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Persist the map after sanitising.
	 *
	 * @param array<string,mixed> $raw           Untrusted map.
	 * @param array<int,string>   $allowed_codes Language codes that may be stored.
	 * @return void
	 */
	public function update( array $raw, array $allowed_codes ) {
		// Autoloaded: read on every front-end request to register the filters.
		update_option( self::OPTION, $this->sanitize( $raw, $allowed_codes ), true );
	}

	/**
	 * Sanitise an untrusted map: known languages, allowed option names, string
	 * path segments and `wp_kses_post()`-filtered non-empty values only.
	 *
	 * @param array<string,mixed> $raw           Untrusted map.
	 * @param array<int,string>   $allowed_codes Language codes that may be stored.
	 * @return array<string,array<string,array<int,array{path:array<int,string>,value:string}>>>
	 */
	public function sanitize( array $raw, array $allowed_codes ) {
		$allowed = array();
		foreach ( $allowed_codes as $code ) {
			$allowed[ sanitize_key( $code ) ] = true;
		}

		$clean = array();

		foreach ( $raw as $code => $options ) {
			$code = sanitize_key( $code );

			if ( '' === $code || ! isset( $allowed[ $code ] ) || ! is_array( $options ) ) {
				continue;
			}

			foreach ( $options as $option => $entries ) {
				$option = (string) $option;

				if ( ! self::is_allowed_option( $option ) || ! is_array( $entries ) ) {
					continue;
				}

				foreach ( $entries as $entry ) {
					$clean_entry = $this->sanitize_entry( $entry );

					if ( null !== $clean_entry ) {
						$clean[ $code ][ $option ][] = $clean_entry;
					}
				}
			}
		}

		return $clean;
	}

	/**
	 * Sanitise one `{path, value}` entry, or null when invalid.
	 *
	 * @param mixed $entry Untrusted entry.
	 * @return array{path:array<int,string>,value:string}|null
	 */
	private function sanitize_entry( $entry ) {
		if ( ! is_array( $entry ) || ! isset( $entry['path'], $entry['value'] ) || ! is_array( $entry['path'] ) || ! is_scalar( $entry['value'] ) ) {
			return null;
		}

		$path = array();
		foreach ( $entry['path'] as $segment ) {
			if ( ! is_scalar( $segment ) || '' === (string) $segment ) {
				return null;
			}
			$path[] = (string) $segment;
		}

		$value = trim( wp_kses_post( (string) $entry['value'] ) );

		if ( '' === $value ) {
			return null;
		}

		return array(
			'path'  => $path,
			'value' => $value,
		);
	}
}
