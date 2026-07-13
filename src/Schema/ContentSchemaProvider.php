<?php
/**
 * Contract for anything that can yield a resolved content schema.
 *
 * @package WakaLang
 */

namespace WakaLang\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * A provider hands back the resolved {@see ContentSchema} on demand.
 *
 * The seam lets consumers (e.g. {@see \WakaLang\Application\TranslationDraftService})
 * accept either a pre-built schema — a {@see ContentSchema} is its own provider —
 * or a {@see ContentSchemaRegistry} that builds lazily, so the
 * `wakalang_content_schema` filter is read only when the schema is first needed
 * (well after every add-on has registered), never eagerly at plugin-boot time.
 */
interface ContentSchemaProvider {

	/**
	 * The resolved content schema.
	 *
	 * @return ContentSchema
	 */
	public function content_schema();
}
