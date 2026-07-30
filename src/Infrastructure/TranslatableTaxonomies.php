<?php
/**
 * Translatable taxonomy selection.
 *
 * @package WakaLang
 */

namespace WakaLang\Infrastructure;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves the public, UI-visible taxonomies WakaLang exposes term-translation
 * fields on ({@see \WakaLang\Admin\TermTranslationFields}) and treats as a
 * valid term-search scope ({@see \WakaLang\Translation\TermCandidateFinder}).
 * Unlike {@see TranslatablePostTypes}, there is no settings-driven opt-in —
 * every public, UI-visible taxonomy is included, so this class holds no
 * Options dependency.
 */
class TranslatableTaxonomies {

	/**
	 * The full list of translatable taxonomies.
	 *
	 * @return string[]
	 */
	public function all() {
		if ( ! function_exists( 'get_taxonomies' ) ) {
			return array( 'category', 'post_tag' );
		}

		$taxonomies = get_taxonomies(
			array(
				'public'  => true,
				'show_ui' => true,
			),
			'names'
		);

		return array_values( array_map( 'strval', $taxonomies ) );
	}

	/**
	 * Whether a taxonomy should be treated as translatable.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return bool
	 */
	public function supports( $taxonomy ) {
		return '' !== (string) $taxonomy && in_array( (string) $taxonomy, $this->all(), true );
	}
}
