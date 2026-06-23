<?php
/**
 * Hide non-main-language grouped category terms from editor pickers.
 *
 * @package WakaLang
 */

namespace WakaLang\Translation;

use WakaLang\Language\LanguageRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps category selectors (the classic post editor and the block editor's REST
 * category queries) showing only the main-language term of each translation
 * group, so editors pick one canonical category and {@see PostTermSync} mirrors
 * it onto the translations.
 *
 * Split out of {@see PostTermSync}: the picker-hiding concern (which term ids to
 * exclude) is independent of the term-mirroring domain logic. The non-main term
 * id query is shared with {@see RestCategorySync}, which also hides those terms
 * from the `/wp/v2/categories` collection response.
 */
class CategoryPickerFilter {

	/**
	 * Translation links repository.
	 *
	 * @var TranslationRepository
	 */
	private $translations;

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $languages;

	/**
	 * Constructor.
	 *
	 * @param TranslationRepository $translations Translation links repository.
	 * @param LanguageRepository    $languages    Language registry.
	 */
	public function __construct( TranslationRepository $translations, LanguageRepository $languages ) {
		$this->translations = $translations;
		$this->languages    = $languages;
	}

	/**
	 * Hook into the category picker term queries.
	 *
	 * @return void
	 */
	public function register() {
		add_filter( 'get_terms_args', array( $this, 'filter_category_terms_args' ), 10, 2 );
		add_filter( 'rest_category_query', array( $this, 'filter_rest_category_query' ), 10, 2 );
		add_filter( 'rest_categories_query', array( $this, 'filter_rest_category_query' ), 10, 2 );
	}

	/**
	 * Hide translated category rows from post-editor category selectors.
	 *
	 * @param array<string,mixed> $args       Terms query args.
	 * @param string|string[]     $taxonomies Taxonomy names.
	 * @return array<string,mixed>
	 */
	public function filter_category_terms_args( array $args, $taxonomies ) {
		if ( ! $this->should_filter_category_picker() || ! in_array( 'category', array_map( 'strval', (array) $taxonomies ), true ) ) {
			return $args;
		}

		return $this->with_non_main_category_excluded( $args );
	}

	/**
	 * Hide translated category rows from the block editor's REST category query.
	 *
	 * @param array<string,mixed> $args    Terms query args.
	 * @param mixed               $request REST request.
	 * @return array<string,mixed>
	 */
	public function filter_rest_category_query( array $args, $request ) {
		unset( $request );

		return $this->with_non_main_category_excluded( $args );
	}

	/**
	 * Non-main term ids that should be hidden from category pickers.
	 *
	 * @internal Shared with {@see RestCategorySync}; not a public extension point.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return int[]
	 */
	public function non_main_language_term_ids( $taxonomy ) {
		$main_code = $this->languages->main_code();
		$groups    = array();

		foreach ( $this->translations->all_links() as $link ) {
			if ( 'term' !== $link->object_type() || $link->object_subtype() !== (string) $taxonomy ) {
				continue;
			}

			$groups[ $link->group_id() ][ $link->language_code() ] = $link->object_id();
		}

		$exclude = array();
		foreach ( $groups as $members ) {
			if ( ! isset( $members[ $main_code ] ) ) {
				continue;
			}

			foreach ( $members as $language_code => $object_id ) {
				if ( $language_code !== $main_code ) {
					$exclude[] = (int) $object_id;
				}
			}
		}

		return array_values( array_unique( $exclude ) );
	}

	/**
	 * Add non-main grouped categories to a term query exclude list.
	 *
	 * @param array<string,mixed> $args Terms query args.
	 * @return array<string,mixed>
	 */
	private function with_non_main_category_excluded( array $args ) {
		$exclude = isset( $args['exclude'] ) ? array_map( 'intval', (array) $args['exclude'] ) : array();
		$exclude = array_merge( $exclude, $this->non_main_language_term_ids( 'category' ) );
		$exclude = array_values( array_unique( array_filter( $exclude ) ) );

		if ( ! empty( $exclude ) ) {
			$args['exclude'] = $exclude;
		}

		return $args;
	}

	/**
	 * Whether a category query belongs to an editor category picker.
	 *
	 * @return bool
	 */
	private function should_filter_category_picker() {
		$pagenow = isset( $GLOBALS['pagenow'] ) ? (string) $GLOBALS['pagenow'] : '';
		if ( is_admin() && in_array( $pagenow, array( 'post.php', 'post-new.php' ), true ) ) {
			return true;
		}

		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return true;
		}

		return function_exists( 'wp_is_json_request' ) && wp_is_json_request();
	}
}
