<?php
/**
 * Read-only planning for the Tools settings importer.
 *
 * @package WakaLang
 */

namespace WakaLang\Infrastructure;

use WakaLang\Language\LanguageValidator;
use WakaLang\Language\LanguagePrefix;

defined( 'ABSPATH' ) || exit;

/** Builds the effective target without changing the direct import contract. */
class SettingsImportPreview {

	/**
	 * Plan a pasted export with the same sanitizers as SettingsTransfer.
	 *
	 * @param string           $json Pasted JSON.
	 * @param SettingsTransfer $transfer Export service.
	 * @return array{before: array<string,mixed>, after: array<string,mixed>, errors: string[], notes: string[]}
	 */
	public function build( $json, SettingsTransfer $transfer ) {
		$before = $transfer->export();
		$after  = $before;
		$errors = array();
		$notes  = array();
		$data   = json_decode( $json, true );
		if ( ! is_array( $data ) || ( $data['format'] ?? '' ) !== SettingsTransfer::FORMAT ) {
			$errors[] = __( 'Paste a valid WakaLang settings export JSON object.', 'wakalang' );
			return compact( 'before', 'after', 'errors', 'notes' );
		}
		$options = new Options();
		foreach ( array_diff( array_keys( $data ), array( 'format', 'version', 'settings', 'languages' ) ) as $key ) {
			/* translators: %s: input section or field path. */
			$notes[] = sprintf( __( 'Ignored item: %s', 'wakalang' ), $key );
		}
		foreach ( array( 'settings', 'languages' ) as $section ) {
			if ( ! array_key_exists( $section, $data ) ) {
				continue;
			}
			if ( ! is_array( $data[ $section ] ) ) {
				/* translators: %s: input section or field path. */
				$errors[] = sprintf( __( '%s must be an object or array.', 'wakalang' ), $section );
				continue;
			}
			if ( ! $this->safe_shape( $section, $data[ $section ] ) ) {
				/* translators: %s: input section or field path. */
				$errors[] = sprintf( __( '%s contains invalid value types. Use an exported configuration.', 'wakalang' ), $section );
				continue;
			}
			$after[ $section ] = 'settings' === $section ? $options->sanitize_settings( $data[ $section ] ) : $options->sanitize_languages( $data[ $section ] );
			$this->describe_normalization( $section, $data[ $section ], $after[ $section ], $notes );
		}
		if ( isset( $data['settings'] ) && is_array( $data['settings'] ) ) {
			$notes[] = __( 'Settings replace the exported configuration: omitted settings use importer defaults. Omitted sections stay unchanged.', 'wakalang' );
		}
		$this->validate_languages( $after, $errors );
		return compact( 'before', 'after', 'errors', 'notes' );
	}

	/**
	 * Reject nested values before calling the legacy scalar sanitizers.
	 *
	 * @param string       $section Section name.
	 * @param array<mixed> $data Input section.
	 * @return bool
	 */
	private function safe_shape( $section, array $data ) {
		$definitions = SettingsSchema::definitions();
		foreach ( $data as $key => $value ) {
			if ( 'languages' === $section ) {
				if ( ! is_array( $value ) ) {
					return false;
				}
				foreach ( $value as $field ) {
					if ( ! is_scalar( $field ) && null !== $field ) {
						return false;
					}
				}
			} elseif ( isset( $definitions[ $key ] ) ) {
				if ( SettingsSchema::TYPE_LIST === $definitions[ $key ]['type'] && is_array( $value ) ) {
					foreach ( $value as $item ) {
						if ( ! is_scalar( $item ) ) {
							return false;
						}
					}
				} elseif ( ! is_scalar( $value ) && null !== $value ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * Explain ignored and normalized values using paths, never unescaped HTML.
	 *
	 * @param string       $path Section path.
	 * @param array<mixed> $raw Input.
	 * @param array<mixed> $clean Effective values.
	 * @param string[]     $notes Output messages.
	 * @return void
	 */
	private function describe_normalization( $path, array $raw, array $clean, array &$notes ) {
		foreach ( $raw as $key => $value ) {
			$name = $path . '.' . $key;
			if ( ! array_key_exists( $key, $clean ) ) {
				/* translators: %s: input section or field path. */
				$notes[] = sprintf( __( 'Ignored item: %s', 'wakalang' ), $name );
			} elseif ( is_array( $value ) && is_array( $clean[ $key ] ) ) {
				$this->describe_normalization( $name, $value, $clean[ $key ], $notes );
			} elseif ( $value !== $clean[ $key ] ) {
				/* translators: 1: input field path, 2: effective JSON value. */
				$notes[] = sprintf( __( 'Invalid or non-canonical value normalized: %1$s. Value to save: %2$s.', 'wakalang' ), $name, wp_json_encode( $clean[ $key ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
			}
		}
	}

	/**
	 * Block unusable or ambiguous registries on the admin confirmation surface.
	 *
	 * @param array<string,mixed> $target Effective export.
	 * @param string[]            $errors Output errors.
	 * @return void
	 */
	private function validate_languages( array $target, array &$errors ) {
		$codes    = array();
		$prefixes = array();
		$default  = false;
		foreach ( $target['languages'] as $row ) {
			$code   = $row['code'];
			$prefix = $row['url_prefix'];
			if ( true !== LanguageValidator::validate_code( $code ) || isset( $codes[ $code ] ) || ( $row['enabled'] && ( '' === $prefix || isset( $prefixes[ $prefix ] ) ) ) ) {
				$errors[] = __( 'Languages need valid unique codes and enabled languages need unique non-empty URL prefixes.', 'wakalang' );
				return;
			}
			$codes[ $code ] = true;
			if ( $row['enabled'] ) {
				foreach ( LanguagePrefix::routable( $prefix, $code ) as $routable ) {
					if ( isset( $prefixes[ $routable ] ) ) {
						$errors[] = __( 'Enabled language URL prefixes conflict after URL-prefix filters are applied.', 'wakalang' );
						return;
					}
					$prefixes[ $routable ] = true;
				}
				$default = $default || $code === $target['settings']['default_language'];
			}
		}
		if ( ! $default && ! empty( $target['languages'] ) ) {
			$errors[] = __( 'The default language must exist and be enabled in the resulting language registry.', 'wakalang' );
		}
	}
}
