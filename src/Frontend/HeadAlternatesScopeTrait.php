<?php
/**
 * Shared "is this request in scope for per-language <head> alternates" rule.
 *
 * @package WakaLang
 */

namespace WakaLang\Frontend;

defined( 'ABSPATH' ) || exit;

/**
 * Shared by {@see HreflangRenderer} and {@see OpenGraphLocaleRenderer} (Issue
 * #711) so both `<link rel="alternate" hreflang="…">` and `og:locale` /
 * `og:locale:alternate` agree on which requests carry per-language alternates:
 * singular / front page / term archive, plus post type / author / date
 * archives (query-scoped at §5.3), each including page 2+. Search and 404
 * requests never qualify. Requires at least two enabled languages.
 *
 * Using classes must expose a `LanguageRepository` on `$this->repository`.
 */
trait HeadAlternatesScopeTrait {

	/**
	 * Whether the current request is in scope for per-language head alternates.
	 *
	 * @return bool
	 */
	private function head_alternates_apply() {
		if ( get_query_var( SourceFallback::QUERY_VAR ) || count( $this->repository->enabled() ) < 2 ) {
			return false;
		}

		$is_singular = function_exists( 'is_singular' ) && is_singular();
		$is_front    = function_exists( 'is_front_page' ) && is_front_page();
		$is_term     = ( function_exists( 'is_category' ) && is_category() )
			|| ( function_exists( 'is_tag' ) && is_tag() )
			|| ( function_exists( 'is_tax' ) && is_tax() )
			|| $this->head_alternates_queried_object_is_term();
		// Archive kinds without a translation relationship: the per-language
		// target is the prefix-swapped current URL (already language-scoped at
		// the query level). Paged requests are included on purpose — each
		// paginated URL declares its own alternates with the page number kept.
		$is_archive = ( function_exists( 'is_post_type_archive' ) && is_post_type_archive() )
			|| ( function_exists( 'is_author' ) && is_author() )
			|| ( function_exists( 'is_date' ) && is_date() );

		return $is_singular || $is_front || $is_term || $is_archive;
	}

	/**
	 * Whether the queried object looks like a WP_Term.
	 *
	 * @return bool
	 */
	private function head_alternates_queried_object_is_term() {
		if ( ! function_exists( 'get_queried_object' ) ) {
			return false;
		}

		$object = get_queried_object();

		return is_object( $object ) && isset( $object->term_id );
	}
}
