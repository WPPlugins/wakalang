<?php
/**
 * A migration source that can describe its language switcher.
 *
 * @package WakaLang
 */

namespace WakaLang\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Optional companion to {@see MigrationSource}: a source whose plugin stores a
 * language order and a language switcher look (W22, today WPML). The
 * {@see Migrator} carries both over, so the migrated site lists its languages
 * in the same order and its switcher looks as it did.
 *
 * Kept separate from {@see MigrationSource} so existing sources and third-party
 * implementations stay valid unchanged.
 */
interface SwitcherHintSource {

	/**
	 * The source's language order (language codes), or an empty array when it
	 * stores none.
	 *
	 * @return array<int,string>
	 */
	public function language_order_hint();

	/**
	 * The source's switcher look mapped onto WakaLang switcher arguments
	 * ({@see \WakaLang\Integrations\WpmlSwitcherSettings::from_wpml()}), or null.
	 *
	 * @return array<string,mixed>|null
	 */
	public function switcher_hint();
}
