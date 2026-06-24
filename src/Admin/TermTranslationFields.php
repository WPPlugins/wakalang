<?php
/**
 * Term add/edit fields for linking taxonomy terms to translation groups.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

use WakaLang\Language\LanguageRepository;
use WakaLang\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Adds Free/manual multilingual metadata to term screens.
 */
class TermTranslationFields {

	const NONCE  = 'wakalang_term_translation';
	const COLUMN = 'wakalang_term_translations';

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
	 * HTML rendering for the term fields and list column.
	 *
	 * @var TermTranslationFieldsRenderer
	 */
	private $renderer;

	/**
	 * Constructor.
	 *
	 * @param TranslationRepository              $translations Translation links repository.
	 * @param LanguageRepository                 $languages    Language registry.
	 * @param TermTranslationFieldsRenderer|null $renderer     Field/column renderer;
	 *                                                          defaults to a new instance
	 *                                                          over the same repositories
	 *                                                          (injectable for testing).
	 */
	public function __construct( TranslationRepository $translations, LanguageRepository $languages, TermTranslationFieldsRenderer $renderer = null ) {
		$this->translations = $translations;
		$this->languages    = $languages;
		$this->renderer     = null !== $renderer ? $renderer : new TermTranslationFieldsRenderer( $translations, $languages );
	}

	/**
	 * Hook every public, UI-backed taxonomy term screen.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'created_term', array( $this, 'save' ), 10, 3 );
		add_action( 'edited_term', array( $this, 'save' ), 10, 3 );
		add_filter( 'term_name', array( $this, 'filter_term_name' ), 10, 2 );
		add_filter( 'get_terms_args', array( $this, 'filter_get_terms_args' ), 10, 2 );

		foreach ( $this->taxonomies() as $taxonomy ) {
			add_action( $taxonomy . '_add_form_fields', array( $this, 'render_add_fields' ) );
			add_action( $taxonomy . '_edit_form_fields', array( $this, 'render_edit_fields' ), 10, 2 );
			add_filter( 'manage_edit-' . $taxonomy . '_columns', array( $this, 'filter_list_columns' ) );
			add_filter( 'manage_' . $taxonomy . '_custom_column', array( $this, 'render_list_column' ), 10, 3 );
		}
	}

	/**
	 * Render fields on the term creation screen (delegates to the renderer).
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return void
	 */
	public function render_add_fields( $taxonomy ) {
		$this->renderer->render_add_fields( $taxonomy );
	}

	/**
	 * Render fields on the term edit screen (delegates to the renderer).
	 *
	 * @param \WP_Term|object $term     Current term.
	 * @param string          $taxonomy Taxonomy name.
	 * @return void
	 */
	public function render_edit_fields( $term, $taxonomy ) {
		$this->renderer->render_edit_fields( $term, $taxonomy );
	}

	/**
	 * Add the translation status column to taxonomy list tables.
	 *
	 * @param array<string,string> $columns Existing columns.
	 * @return array<string,string>
	 */
	public function filter_list_columns( array $columns ) {
		if ( empty( $this->languages->enabled() ) ) {
			return $columns;
		}

		$filtered = array();
		foreach ( $columns as $key => $label ) {
			$filtered[ $key ] = $label;

			if ( 'name' === $key ) {
				$filtered[ self::COLUMN ] = __( 'Translations', 'wakalang' );
			}
		}

		if ( ! isset( $filtered[ self::COLUMN ] ) ) {
			$filtered[ self::COLUMN ] = __( 'Translations', 'wakalang' );
		}

		return $filtered;
	}

	/**
	 * Render linked-language status on taxonomy list tables.
	 *
	 * @param string $output  Existing cell output.
	 * @param string $column  Column name.
	 * @param int    $term_id Term id.
	 * @return string
	 */
	public function render_list_column( $output, $column, $term_id ) {
		return $this->renderer->render_list_column( $output, $column, $term_id );
	}

	/**
	 * Replace translated term names in the list table with the main-language name.
	 *
	 * The `term_name` filter is overloaded by WordPress core: the taxonomy list
	 * table passes a WP_Term object, while sanitize_term_field()'s display path
	 * passes the term id as an int. This method only acts on the WP_Term case.
	 *
	 * @param string       $name Term name as prepared by WordPress.
	 * @param \WP_Term|int $term Term object (list table) or term id (sanitize path).
	 * @return string
	 */
	public function filter_term_name( $name, $term ) {
		if ( ! is_admin() ) {
			return $name;
		}

		// The `term_name` filter is fired with the term id (int) instead of a
		// WP_Term in some contexts, e.g. sanitize_term_field()'s display path
		// (wp-includes/taxonomy.php: apply_filters( "term_{$field}", $value, $term_id, ... ))
		// which backs the category/tag columns of the posts list table. This
		// feature targets the taxonomy list table (where WP_Term is passed), so
		// non-object input (int / null / string) is left untouched.
		if ( ! is_object( $term ) ) {
			return $name;
		}

		$link = $this->translations->find_for_object( 'term', (int) $term->term_id );
		if ( null === $link ) {
			return $name;
		}

		$main_code = $this->main_language_code();
		if ( $link->language_code() === $main_code ) {
			return $name;
		}

		$main = $this->translations->find_in_group_by_language( $link->group_id(), 'term', $main_code );
		if ( null === $main ) {
			return $name;
		}

		$main_term = get_term( $main->object_id(), (string) $main->object_subtype() );
		if ( is_wp_error( $main_term ) ) {
			return $name;
		}

		return $main_term->name;
	}

	/**
	 * Remove translated term rows from taxonomy list tables so only the main
	 * language term remains visible for each group.
	 *
	 * @param array<string,mixed> $args      Terms query args.
	 * @param string|string[]     $taxonomies Taxonomy names.
	 * @return array<string,mixed>
	 */
	public function filter_get_terms_args( array $args, $taxonomies ) {
		if ( ! $this->should_filter_term_list() ) {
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
	 * Persist term language/group metadata.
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

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified inside should_save().
		$language = isset( $_POST['wakalang_term_language'] ) ? sanitize_key( wp_unslash( $_POST['wakalang_term_language'] ) ) : '';
		if ( ! $this->languages->is_valid_code( $language ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified inside should_save().
		$raw_group = isset( $_POST['wakalang_term_group_id'] ) ? sanitize_text_field( wp_unslash( $_POST['wakalang_term_group_id'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified inside should_save().
		$link_term = isset( $_POST['wakalang_link_term'] ) ? (int) $_POST['wakalang_link_term'] : 0;

		$group_id = $this->target_group_for( $raw_group, $link_term, (int) $term_id );

		$this->translations->link( 'term', (int) $term_id, $language, $group_id, (string) $taxonomy );
	}

	/**
	 * Resolve the group a term should join.
	 *
	 * @param string $raw_group       Hidden group-id field value.
	 * @param int    $link_term       "Link existing term" field value.
	 * @param int    $current_term_id Term being saved.
	 * @return string|null
	 */
	public function target_group_for( $raw_group, $link_term, $current_term_id ) {
		$link_term = $this->valid_link_term( $link_term, (int) $current_term_id );

		if ( $link_term > 0 ) {
			$target = $this->translations->find_for_object( 'term', $link_term );
			if ( null !== $target ) {
				return $target->group_id();
			}
		}

		return $this->valid_group_id( (string) $raw_group );
	}

	/**
	 * Whether save() should persist.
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

		if ( empty( $post_data[ self::NONCE ] ) || ! wp_verify_nonce( sanitize_text_field( $post_data[ self::NONCE ] ), self::NONCE ) ) {
			return false;
		}

		if ( ! current_user_can( 'manage_categories' ) && ! current_user_can( 'edit_term', $term_id ) ) {
			return false;
		}

		return ! empty( $post_data['wakalang_term_language'] ) || ! empty( $post_data['wakalang_unlink_term'] );
	}

	/**
	 * The WakaLang language matching the WordPress site locale.
	 *
	 * Falls back to the configured WakaLang default when the site locale is not
	 * represented in the enabled language registry.
	 *
	 * @return string
	 */
	public function main_language_code() {
		return $this->languages->main_code();
	}

	/**
	 * Term ids that should be hidden from taxonomy list tables.
	 *
	 * Only translated terms that are not the current site's main-language member
	 * of their group are removed. If a group does not have a main-language member
	 * yet, the existing term remains visible.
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
	 * Whether the current admin request is the taxonomy list table.
	 *
	 * @return bool
	 */
	private function should_filter_term_list() {
		if ( ! is_admin() ) {
			return false;
		}

		$pagenow = isset( $GLOBALS['pagenow'] ) ? (string) $GLOBALS['pagenow'] : '';
		return 'edit-tags.php' === $pagenow;
	}

	/**
	 * Taxonomies that expose manual term translation fields.
	 *
	 * @return string[]
	 */
	private function taxonomies() {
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
	 * A positive "link existing term" id that is not the current term.
	 *
	 * @param int $value           Raw id.
	 * @param int $current_term_id Term being saved.
	 * @return int
	 */
	private function valid_link_term( $value, $current_term_id ) {
		$id = (int) $value;

		return ( $id > 0 && $id !== (int) $current_term_id ) ? $id : 0;
	}

	/**
	 * Validate a UUID v4 group id, returning it or null.
	 *
	 * @param string $value Candidate group id.
	 * @return string|null
	 */
	private function valid_group_id( $value ) {
		$value = (string) $value;

		return preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value )
			? $value
			: null;
	}
}
