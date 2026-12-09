<?php
/**
 * A migration source that can describe its URL format.
 *
 * @package WakaLang
 */

namespace WakaLang\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Optional companion to {@see MigrationSource}: a source whose plugin stores a
 * URL format that maps onto WakaLang's `url_mode` (Issue W9). The
 * {@see Migrator} reads the hint so a migrated site keeps the URL shape it had
 * (e.g. WPML directories with an unprefixed default language become
 * `hide_default_prefix`) without extra configuration.
 *
 * Kept separate from {@see MigrationSource} so existing sources and third-party
 * implementations stay valid unchanged.
 */
interface UrlModeHintSource {

	/**
	 * The source's URL format mapped onto WakaLang's url_mode, or null when the
	 * source has no readable URL settings.
	 *
	 * `mode` is `prefix_all`, `hide_default_prefix`, or '' when the source uses a
	 * format WakaLang cannot reproduce (`reason` says which).
	 * `default_language` is the source's default language code ('' if unknown).
	 *
	 * @return array{mode:string,reason:string,default_language:string}|null
	 */
	public function url_mode_hint();
}
