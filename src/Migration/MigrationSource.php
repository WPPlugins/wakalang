<?php
/**
 * A source of existing translation relationships to migrate into WakaLang.
 *
 * @package WakaLang
 */

namespace WakaLang\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the language registry and translation relationships of another
 * multilingual plugin (Polylang, WPML, …) into a WakaLang-neutral shape so the
 * {@see Migrator} can import them locally, with no external communication.
 *
 * An implementation backed by another plugin's data must degrade safely:
 * {@see is_available()} returns false when that plugin's data is not present, and
 * the importer never registers a surface for an unavailable source. An in-memory
 * implementation built from an already-normalised payload
 * ({@see ArrayMigrationSource}) is always available and is never registered as a
 * detected source.
 *
 * Normalised shapes:
 *
 * - {@see languages()} returns a list of language rows, each:
 *   `array{ code: string, locale: string, name: string, native_name: string, url_prefix: string, is_default: bool }`.
 * - {@see relationships()} returns a list of translation groups. Each group is a
 *   list of member links, each:
 *   `array{ object_type: string, object_subtype: string, object_id: int, language_code: string, source_language_code: string }`.
 *   `object_type` is `post` or `term`; `object_subtype` is the post type or
 *   taxonomy; a single-member group records a language assignment with no
 *   translation yet.
 */
interface MigrationSource {

	/**
	 * Stable identifier of the source (e.g. `polylang`, `wpml`).
	 *
	 * @return string
	 */
	public function id();

	/**
	 * Human-readable label of the source (e.g. `Polylang`).
	 *
	 * @return string
	 */
	public function label();

	/**
	 * Whether the source plugin's data is present on this site.
	 *
	 * @return bool
	 */
	public function is_available();

	/**
	 * The source's registered languages, in the normalised shape.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function languages();

	/**
	 * The source's translation groups, in the normalised shape.
	 *
	 * @return array<int,array<int,array<string,mixed>>>
	 */
	public function relationships();
}
