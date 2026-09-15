<?php
/**
 * Term translation request handling (issue #722).
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

use WakaLang\Application\TermTranslationDraftService;
use WakaLang\Infrastructure\TranslatableTaxonomies;
use WakaLang\Language\LanguageRepository;
use WakaLang\Language\LanguageValidator;
use WakaLang\Translation\LanguageQueryClauses;
use WakaLang\Translation\TranslationGroupResolver;
use WakaLang\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Non-rendering admin actions for term translation screens.
 */
class TermTranslationController {

	/**
	 * Internal helper.
	 *
	 * @var TranslationRepository
	 */
	private $translations;

	/**
	 * Internal helper.
	 *
	 * @var LanguageRepository
	 */
	private $languages;

	/**
	 * Internal helper.
	 *
	 * @var LanguageQueryClauses
	 */
	private $clauses;

	/**
	 * Internal helper.
	 *
	 * @var TermTranslationDraftService
	 */
	private $draft_service;

	/**
	 * Internal helper.
	 *
	 * @var TranslatableTaxonomies
	 */
	private $taxonomy_registry;

	/**
	 * Internal helper.
	 *
	 * @var string
	 */
	private $filter_language = '';

	/**
	 * Internal helper.
	 *
	 * @param TranslationRepository       $translations      Translation repository.
	 * @param LanguageRepository          $languages         Language registry.
	 * @param LanguageQueryClauses        $clauses           Language SQL builder.
	 * @param TermTranslationDraftService $draft_service    Draft creator.
	 * @param TranslatableTaxonomies      $taxonomy_registry Taxonomy resolver.
	 */
	public function __construct( TranslationRepository $translations, LanguageRepository $languages, LanguageQueryClauses $clauses, TermTranslationDraftService $draft_service, TranslatableTaxonomies $taxonomy_registry ) {
		$this->translations      = $translations;
		$this->languages         = $languages;
		$this->clauses           = $clauses;
		$this->draft_service     = $draft_service;
		$this->taxonomy_registry = $taxonomy_registry;
	}

	/**
	 * Internal helper.
	 *
	 * @return void
	 */
	public function handle_create_translation() {
		check_admin_referer( TermTranslationFields::CREATE_NONCE );

		$source_id = isset( $_GET['source_term'] ) ? (int) $_GET['source_term'] : 0;
		$target    = isset( $_GET['target_language'] ) ? sanitize_key( wp_unslash( $_GET['target_language'] ) ) : '';

		if ( ! current_user_can( 'edit_term', $source_id ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'wakalang' ) );
		}

		$source_term = get_term( $source_id );
		$taxonomy    = ( ! is_wp_error( $source_term ) && $source_term ) ? (string) $source_term->taxonomy : '';

		$result = $this->draft_service->create_draft( $source_id, $target );

		$redirect = admin_url();
		if ( '' !== $taxonomy ) {
			$edit_link_id = is_wp_error( $result ) ? $source_id : (int) $result;
			$edit_link    = get_edit_term_link( $edit_link_id, $taxonomy );
			$redirect     = $edit_link ? $edit_link : admin_url();
		}

		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Internal helper.
	 *
	 * @param int    $term_id  Term id.
	 * @param int    $tt_id    Term-taxonomy id.
	 * @param string $taxonomy Taxonomy name.
	 * @return void
	 */
	public function save( $term_id, $tt_id, $taxonomy ) {
		unset( $tt_id );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified inside should_save().
		if ( ! $this->should_save( (int) $term_id, (string) $taxonomy, wp_unslash( $_POST ) ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified inside should_save().
		if ( ! empty( $_POST['wakalang_unlink_term'] ) ) {
			$this->translations->unlink( 'term', (int) $term_id );
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verified inside should_save(); LanguageValidator::sanitize_code() runs on wp_unslash().
		$language = isset( $_POST['wakalang_term_language'] ) ? LanguageValidator::sanitize_code( wp_unslash( $_POST['wakalang_term_language'] ) ) : '';
		if ( ! $this->languages->is_valid_code( $language ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verified inside should_save(); TranslationGroupResolver::sanitize_group_id() runs on wp_unslash().
		$raw_group = isset( $_POST['wakalang_term_group_id'] ) ? TranslationGroupResolver::sanitize_group_id( wp_unslash( $_POST['wakalang_term_group_id'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified inside should_save().
		$link_term = isset( $_POST['wakalang_link_term'] ) ? (int) $_POST['wakalang_link_term'] : 0;

		$group_id = $this->target_group_for( $raw_group, $link_term, (int) $term_id );

		$source_language = TranslationGroupResolver::resolve_source_language(
			$this->translations,
			'term',
			$group_id,
			$this->languages->default_code(),
			$language,
			(int) $term_id
		);

		$this->translations->link( 'term', (int) $term_id, $language, $group_id, (string) $taxonomy, $source_language );
	}

	/**
	 * Internal helper.
	 *
	 * @param string $raw_group       Hidden group-id field value.
	 * @param int    $link_term       Link-existing field value.
	 * @param int    $current_term_id Term being saved.
	 * @return string|null
	 */
	public function target_group_for( $raw_group, $link_term, $current_term_id ) {
		return TranslationGroupResolver::resolve_target_group( $this->translations, 'term', $raw_group, $link_term, $current_term_id );
	}

	/**
	 * Internal helper.
	 *
	 * @param int                 $term_id   Term id.
	 * @param string              $taxonomy  Taxonomy name.
	 * @param array<string,mixed> $post_data Unslashed post data.
	 * @return bool
	 */
	public function should_save( $term_id, $taxonomy, array $post_data ) {
		if ( ! in_array( (string) $taxonomy, $this->taxonomies(), true ) ) {
			return false;
		}

		if ( empty( $post_data[ TermTranslationFields::NONCE ] ) || ! wp_verify_nonce( sanitize_text_field( $post_data[ TermTranslationFields::NONCE ] ), TermTranslationFields::NONCE ) ) {
			return false;
		}

		if ( ! current_user_can( 'manage_categories' ) && ! current_user_can( 'edit_term', $term_id ) ) {
			return false;
		}

		return ! empty( $post_data['wakalang_term_language'] ) || ! empty( $post_data['wakalang_unlink_term'] );
	}

	/**
	 * Internal helper.
	 *
	 * @param array<string,mixed> $args       Terms query args.
	 * @param string|string[]     $taxonomies Taxonomy names.
	 * @return array<string,mixed>
	 */
	public function filter_get_terms_args( array $args, $taxonomies ) {
		if ( ! $this->should_filter_term_list() ) {
			return $args;
		}

		if ( isset( $args['get'] ) && 'all' === $args['get'] ) {
			return $args;
		}

		$taxonomies = array_values(
			array_filter(
				array_map( 'strval', (array) $taxonomies )
			)
		);

		$supported = array_values( array_intersect( $taxonomies, $this->taxonomies() ) );
		if ( empty( $supported ) || empty( $this->languages->enabled() ) ) {
			return $args;
		}

		$selected = $this->selected_language();
		if ( '' !== $selected ) {
			$this->filter_language = $selected;
			add_filter( 'terms_clauses', array( $this, 'filter_clauses' ) );
			return $args;
		}

		$exclude = isset( $args['exclude'] ) ? array_map( 'intval', (array) $args['exclude'] ) : array();
		$exclude = array_merge( $exclude, $this->exclude_non_main_language_terms( $supported ) );
		$exclude = array_values( array_unique( array_filter( $exclude ) ) );

		if ( empty( $exclude ) ) {
			return $args;
		}

		$args['exclude'] = $exclude;

		return $args;
	}

	/**
	 * Internal helper.
	 *
	 * @param array<string,string> $clauses SQL clause fragments.
	 * @return array<string,string>
	 */
	public function filter_clauses( $clauses ) {
		remove_filter( 'terms_clauses', array( $this, 'filter_clauses' ), 10 );

		return $this->clauses->apply_to_term_clauses( $clauses, $this->filter_language, LanguageQueryClauses::POLICY_SHOW_EVERYWHERE );
	}

	/**
	 * Internal helper.
	 *
	 * @return string
	 */
	public function selected_language() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list-table filter.
		if ( ! isset( $_GET[ TermTranslationFields::FILTER_VAR ] ) ) {
			return '';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see note above.
		$code     = sanitize_text_field( wp_unslash( $_GET[ TermTranslationFields::FILTER_VAR ] ) );
		$language = $this->languages->get( $code );

		if ( ! $language || ! $language->is_enabled() ) {
			return '';
		}

		return $language->code();
	}

	/**
	 * Internal helper.
	 *
	 * @return string
	 */
	public function main_language_code() {
		return $this->languages->main_code();
	}

	/**
	 * Internal helper.
	 *
	 * @return bool
	 */
	public function should_filter_term_list() {
		if ( ! is_admin() ) {
			return false;
		}

		$pagenow = isset( $GLOBALS['pagenow'] ) ? (string) $GLOBALS['pagenow'] : '';

		return 'edit-tags.php' === $pagenow;
	}

	/**
	 * Internal helper.
	 *
	 * @param string[] $taxonomies Taxonomy names.
	 * @return int[]
	 */
	private function exclude_non_main_language_terms( array $taxonomies ) {
		$main_code = $this->main_language_code();
		$groups    = array();

		foreach ( $this->translations->all_links() as $link ) {
			if ( 'term' !== $link->object_type() ) {
				continue;
			}

			if ( ! in_array( $link->object_subtype(), $taxonomies, true ) ) {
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
				if ( $language_code === $main_code ) {
					continue;
				}

				$exclude[] = (int) $object_id;
			}
		}

		return array_values( array_unique( $exclude ) );
	}

	/**
	 * Internal helper.
	 *
	 * @return string[]
	 */
	private function taxonomies() {
		return $this->taxonomy_registry->all();
	}
}
