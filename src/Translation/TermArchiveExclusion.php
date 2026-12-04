<?php
/**
 * Explicit, local term archive retirement policy.
 *
 * @package WakaLang
 */

namespace WakaLang\Translation;

defined( 'ABSPATH' ) || exit;

/**
 * Shared by archive queries and translation URL resolution.
 */
final class TermArchiveExclusion {

	/**
	 * Administrator-controlled term meta key.
	 *
	 * @var string
	 */
	const META_KEY = '_wakalang_archive_excluded';

	/**
	 * Whether a term archive was explicitly retired.
	 *
	 * @param int $term_id Term id, not term_taxonomy_id.
	 * @return bool
	 */
	public static function is_excluded( $term_id ) {
		return '1' === get_term_meta( (int) $term_id, self::META_KEY, true );
	}
}
