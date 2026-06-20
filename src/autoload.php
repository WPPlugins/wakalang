<?php
/**
 * Lightweight PSR-4 autoloader for the WakaLang\ namespace.
 *
 * The distributed plugin must run on installs that do not have the Composer
 * vendor/ directory, so runtime class loading is handled here rather than via
 * vendor/autoload.php (which is reserved for development and CI tooling).
 *
 * @package WakaLang
 */

defined( 'ABSPATH' ) || exit;

spl_autoload_register(
	static function ( $class_name ) {
		$prefix = 'WakaLang\\';
		$length = strlen( $prefix );

		if ( 0 !== strncmp( $prefix, $class_name, $length ) ) {
			return;
		}

		$relative = substr( $class_name, $length );
		$file     = __DIR__ . '/' . str_replace( '\\', '/', $relative ) . '.php';

		if ( is_readable( $file ) ) {
			require $file;
		}
	}
);
