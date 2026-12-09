<?php
/**
 * Optional migration-source capability: its plugin's URL format.
 *
 * @package WakaLang
 */

namespace WakaLang\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Implemented by a {@see MigrationSource} that can describe how its plugin put
 * the language into public URLs. The cutover's URL diff then rebuilds the old
 * URL from that format; a source without it keeps reporting the current
 * `get_permalink()` as the old URL. Kept separate from {@see MigrationSource}
 * so existing implementations of that interface are not broken.
 */
interface LegacyUrlSchemeSource {

	/**
	 * The source plugin's URL format, or null when unknown.
	 *
	 * @return LegacyUrlScheme|null
	 */
	public function legacy_url_scheme();
}
