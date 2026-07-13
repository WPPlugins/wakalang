<?php
/**
 * Renders a 301-redirect CSV from a cutover URL diff list.
 *
 * @package WakaLang
 */

namespace WakaLang\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Renders a 301-redirect CSV (`old_url,new_url,status`) from a
 * {@see UrlDiffBuilder} diff list, for import into whatever redirect mechanism
 * the site actually uses (server config, a redirect plugin, a WAF rule set).
 * Applying the redirects is explicitly out of scope for WakaLang (Issue #285
 * non-goal); this only produces the machine-readable export.
 */
class RedirectCsvBuilder {

	/**
	 * Build the CSV text for a URL diff list.
	 *
	 * Only rows whose URL actually changes are included — a diff whose old and
	 * new URL already match needs no redirect.
	 *
	 * @param array<int,array<string,mixed>> $url_diffs {@see UrlDiffBuilder::build()} output.
	 * @return string CSV text (trailing newline).
	 */
	public static function build( array $url_diffs ) {
		$lines = array( 'old_url,new_url,status' );

		foreach ( $url_diffs as $diff ) {
			if ( empty( $diff['changed'] ) ) {
				continue;
			}

			$lines[] = self::field( isset( $diff['old_url'] ) ? $diff['old_url'] : '' )
				. ',' . self::field( isset( $diff['new_url'] ) ? $diff['new_url'] : '' )
				. ',301';
		}

		return implode( "\n", $lines ) . "\n";
	}

	/**
	 * Quote a CSV field when it contains a comma, quote, or newline.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	private static function field( $value ) {
		$value = (string) $value;

		if ( false !== strpbrk( $value, ",\"\n" ) ) {
			return '"' . str_replace( '"', '""', $value ) . '"';
		}

		return $value;
	}
}
