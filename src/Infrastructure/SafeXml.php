<?php
/**
 * XXE-safe XML parsing shared by every WakaLang XML reader.
 *
 * @package WakaLang
 */

namespace WakaLang\Infrastructure;

defined( 'ABSPATH' ) || exit;

/**
 * One place for the security-critical XML hardening the plugin depends on, so the
 * XXE defenses can never drift between readers. Both the free `wpml-config.xml`
 * content-schema adapter and the Pro XLIFF codec parse untrusted files through
 * this helper (Pro may depend on free).
 *
 * The two guards:
 * - {@see self::has_doctype()} — reject any `<!DOCTYPE` outright (the only way a
 *   well-formed XML document declares an entity), so callers can refuse the file
 *   before parsing with their own error idiom.
 * - {@see self::load_string()} — parse with entity loading disabled and
 *   `LIBXML_NONET`, so no external entity or network fetch is ever possible.
 */
class SafeXml {

	/**
	 * Whether the document declares a DOCTYPE (and therefore possibly an entity).
	 *
	 * @param string $content XML document contents.
	 * @return bool
	 */
	public static function has_doctype( $content ) {
		return false !== stripos( (string) $content, '<!doctype' );
	}

	/**
	 * Parse XML with entity loading and network access disabled.
	 *
	 * `libxml_disable_entity_loader()` is deprecated (and a no-op — external
	 * entity loading is always off) from PHP 8.0 on, so it is only called below
	 * that; `LIBXML_NONET` alone still guards network access on every supported
	 * PHP version.
	 *
	 * @param string $content XML content.
	 * @return \SimpleXMLElement|false
	 */
	public static function load_string( $content ) {
		$loader_backup = null;
		if ( PHP_VERSION_ID < 80000 ) {
			// phpcs:ignore PHPCompatibility.FunctionUse.RemovedFunctions.libxml_disable_entity_loaderDeprecated -- guarded to PHP < 8.0 where it is still required.
			$loader_backup = libxml_disable_entity_loader( true );
		}

		$internal_errors = libxml_use_internal_errors( true );
		$xml             = simplexml_load_string( (string) $content, 'SimpleXMLElement', LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $internal_errors );

		if ( null !== $loader_backup ) {
			// phpcs:ignore PHPCompatibility.FunctionUse.RemovedFunctions.libxml_disable_entity_loaderDeprecated -- guarded to PHP < 8.0 where it is still required.
			libxml_disable_entity_loader( $loader_backup );
		}

		return $xml;
	}
}
