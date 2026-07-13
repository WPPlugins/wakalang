<?php
/**
 * Read-only adapter for the safe subset of a `wpml-config.xml` document.
 *
 * @package WakaLang
 */

namespace WakaLang\Schema;

use WakaLang\Infrastructure\SafeXml;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Reads only the `<custom-fields>` section of a `wpml-config.xml` — the one part
 * that maps cleanly onto WakaLang's post-meta copy policy — and returns it in the
 * same raw shape the `wakalang_content_schema` filter uses. Every other section
 * (`<custom-types>`, `<taxonomies>`, `<admin-texts>`, …) is ignored: the adapter
 * reuses existing ecosystem configuration, it never executes instructions.
 *
 * XML is parsed through {@see SafeXml}: any `<!DOCTYPE` is rejected outright — the
 * only way well-formed XML declares an entity — and parsing runs with entity
 * loading disabled and `LIBXML_NONET` so no external entity or network fetch is
 * possible (XXE-safe).
 */
class WpmlConfigReader {

	/**
	 * WPML `custom-field` action tokens mapped to WakaLang actions. Anything not
	 * listed is passed through verbatim so the registry can flag it as unknown.
	 *
	 * @var array<string,string>
	 */
	const ACTION_MAP = array(
		'copy'      => FieldRule::ACTION_COPY,
		'copy-once' => FieldRule::ACTION_COPY,
		'translate' => FieldRule::ACTION_TRANSLATE,
		'ignore'    => FieldRule::ACTION_IGNORE,
	);

	/**
	 * Parse a `wpml-config.xml` document into raw content-schema declarations.
	 *
	 * @param string $content XML document contents.
	 * @return array<string,mixed>|WP_Error `array( 'post_meta' => array( key => action ) )`, or a WP_Error.
	 */
	public function read( $content ) {
		$content = (string) $content;

		if ( '' === trim( $content ) ) {
			return new WP_Error( 'wakalang_content_schema_empty_xml', __( 'The wpml-config document is empty.', 'wakalang' ) );
		}

		if ( SafeXml::has_doctype( $content ) ) {
			return new WP_Error( 'wakalang_content_schema_unsafe_xml', __( 'DOCTYPE declarations are not allowed in a wpml-config document.', 'wakalang' ) );
		}

		$xml = SafeXml::load_string( $content );
		if ( false === $xml ) {
			return new WP_Error( 'wakalang_content_schema_invalid_xml', __( 'The wpml-config document is not valid XML.', 'wakalang' ) );
		}

		$meta = array();
		if ( isset( $xml->{'custom-fields'} ) ) {
			foreach ( $xml->{'custom-fields'}->{'custom-field'} as $field ) {
				$key = trim( (string) $field );
				if ( '' === $key ) {
					continue;
				}

				$raw_action = isset( $field['action'] ) ? (string) $field['action'] : '';
				if ( '' === $raw_action ) {
					continue;
				}

				$meta[ $key ] = isset( self::ACTION_MAP[ $raw_action ] ) ? self::ACTION_MAP[ $raw_action ] : $raw_action;
			}
		}

		return array( 'post_meta' => $meta );
	}
}
