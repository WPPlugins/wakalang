<?php
/**
 * Term add/edit fields for linking taxonomy terms to translation groups.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

use WakaLang\Application\TermTranslationDraftService;
use WakaLang\Infrastructure\TranslatableTaxonomies;
use WakaLang\Language\LanguageRepository;
use WakaLang\Language\LanguageValidator;
use WakaLang\Translation\LanguageQueryClauses;
use WakaLang\Translation\TermCandidateFinder;
use WakaLang\Translation\TranslationGroupResolver;
use WakaLang\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Adds Free/manual multilingual metadata to term screens.
 */
class TermTranslationFields {

	const NONCE                = 'wakalang_term_translation';
	const COLUMN               = 'wakalang_term_translations';
	const CREATE_NONCE         = 'wakalang_create_term_translation';
	const CREATE_ACTION        = 'wakalang_create_term_translation';
	const SEARCH_SCRIPT_HANDLE = 'wakalang-term-translation-search';

	/**
	 * Request var carrying the picked language code for the list-table filter
	 * (issue #637). Same value as {@see \WakaLang\Admin\PostListLanguageFlags::FILTER_VAR}
	 * for URL consistency between the post and term list tables; each screen has
	 * its own query string, so there is no collision.
	 */
	const FILTER_VAR = 'wakalang_lang';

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
	 * Shared draft-creation logic (no transport concerns).
	 *
	 * @var TermTranslationDraftService
	 */
	private $draft_service;

	/**
	 * The term-editor translation-candidate search AJAX endpoint (issue #442).
	 *
	 * @var TermTranslationCandidateSearchController
	 */
	private $search_controller;

	/**
	 * Translatable taxonomy resolver.
	 *
	 * @var TranslatableTaxonomies
	 */
	private $taxonomy_registry;

	/**
	 * Shared language-scoping SQL builder (issue #637, same builder
	 * {@see \WakaLang\Admin\PostListLanguageFlags} uses for posts).
	 *
	 * @var LanguageQueryClauses
	 */
	private $clauses;

	/**
	 * Language code carried from {@see filter_get_terms_args()} to the one-shot
	 * {@see filter_clauses()} injector for the active list-table filter.
	 *
	 * @var string
	 */
	private $filter_language = '';

	/**
	 * Constructor.
	 *
	 * @param TranslationRepository                         $translations      Translation links repository.
	 * @param LanguageRepository                            $languages         Language registry.
	 * @param LanguageQueryClauses                          $clauses           Shared language-scoping SQL builder.
	 * @param TermTranslationFieldsRenderer|null            $renderer          Field/column renderer;
	 *                                                                          defaults to a new instance
	 *                                                                          over the same repositories
	 *                                                                          (injectable for testing).
	 * @param TermTranslationDraftService|null              $draft_service     Shared draft-creation logic;
	 *                                                                          defaults to a new instance over
	 *                                                                          the same repositories (injectable
	 *                                                                          for testing).
	 * @param TermTranslationCandidateSearchController|null $search_controller Search AJAX endpoint; defaults to
	 *                                                                         a new instance over the same
	 *                                                                         repositories (injectable for testing).
	 * @param TranslatableTaxonomies|null                   $taxonomies        Translatable taxonomy resolver;
	 *                                                                         defaults to a new instance
	 *                                                                         (injectable for testing / shared
	 *                                                                         wiring).
	 */
	public function __construct(
		TranslationRepository $translations,
		LanguageRepository $languages,
		LanguageQueryClauses $clauses,
		?TermTranslationFieldsRenderer $renderer = null,
		?TermTranslationDraftService $draft_service = null,
		?TermTranslationCandidateSearchController $search_controller = null,
		?TranslatableTaxonomies $taxonomies = null
	) {
		$this->translations      = $translations;
		$this->languages         = $languages;
		$this->clauses           = $clauses;
		$this->renderer          = null !== $renderer ? $renderer : new TermTranslationFieldsRenderer( $translations, $languages );
		$this->draft_service     = null !== $draft_service ? $draft_service : new TermTranslationDraftService( $translations, $languages );
		$this->taxonomy_registry = null !== $taxonomies ? $taxonomies : new TranslatableTaxonomies();
		$this->search_controller = null !== $search_controller ? $search_controller : new TermTranslationCandidateSearchController( new TermCandidateFinder( $translations, $languages, $this->taxonomy_registry ) );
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
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_post_' . self::CREATE_ACTION, array( $this, 'handle_create_translation' ) );

		foreach ( $this->taxonomies() as $taxonomy ) {
			add_action( $taxonomy . '_add_form_fields', array( $this, 'render_add_fields' ) );
			add_action( $taxonomy . '_edit_form_fields', array( $this, 'render_edit_fields' ), 10, 2 );
			add_filter( 'manage_edit-' . $taxonomy . '_columns', array( $this, 'filter_list_columns' ) );
			add_filter( 'manage_' . $taxonomy . '_custom_column', array( $this, 'render_list_column' ), 10, 3 );

			// Language filter drop-down (issue #637). Term list tables have no
			// `restrict_manage_posts` equivalent (`WP_Terms_List_Table` never
			// overrides `extra_tablenav()`), so the screen's `edit-{$taxonomy}`
			// views row — the one hook WordPress core fires with markup a plugin
			// can extend on this screen — carries it instead. See filter_views().
			add_filter( 'views_edit-' . $taxonomy, array( $this, 'filter_views' ) );
		}

		$this->search_controller->register();
	}

	/**
	 * Enqueue the translation-candidate search script on the taxonomy term screens.
	 *
	 * The script (assets/admin/term-translation-search.js) drives the search
	 * widget rendered by the renderer; it self-guards on that widget's
	 * [data-wakalang-translation-search] container, so gating on the taxonomy
	 * screen hooks here is enough.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue_assets( $hook_suffix ) {
		if ( ! in_array( (string) $hook_suffix, array( 'edit-tags.php', 'term.php' ), true ) ) {
			return;
		}

		wp_enqueue_script(
			self::SEARCH_SCRIPT_HANDLE,
			plugins_url( 'assets/admin/term-translation-search.js', WAKALANG_PLUGIN_FILE ),
			array(),
			defined( 'WAKALANG_VERSION' ) ? WAKALANG_VERSION : false,
			true
		);
	}

	/**
	 * The nonce-protected "create translation" admin-post.php URL — the single
	 * source for this URL shape, shared with {@see TermTranslationFieldsRenderer}.
	 *
	 * @param int    $term_id Source term id.
	 * @param string $code    Target language code.
	 * @return string
	 */
	public static function create_translation_url( $term_id, $code ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'          => self::CREATE_ACTION,
					'source_term'     => (int) $term_id,
					'target_language' => $code,
				),
				admin_url( 'admin-post.php' )
			),
			self::CREATE_NONCE
		);
	}

	/**
	 * Create a term translation in the source term's group and redirect back to it.
	 *
	 * @return void
	 */
	public function handle_create_translation() {
		check_admin_referer( self::CREATE_NONCE );

		$source_id = isset( $_GET['source_term'] ) ? (int) $_GET['source_term'] : 0;
		$target    = isset( $_GET['target_language'] ) ? sanitize_key( wp_unslash( $_GET['target_language'] ) ) : '';

		if ( ! current_user_can( 'edit_term', $source_id ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'wakalang' ) );
		}

		$source_term = get_term( $source_id );
		$taxonomy    = ( ! is_wp_error( $source_term ) && $source_term ) ? (string) $source_term->taxonomy : '';

		$result = $this->draft_service->create_draft( $source_id, $target );

		// A term.php edit link is meaningless without a taxonomy (unlike posts,
		// which resolve purely by id); fall back to the admin root when the
		// source term itself could not be resolved.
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

		// The list-table language filter (issue #637) can surface a non-main
		// row on its own terms — relabeling it to the main-language sibling's
		// name here would defeat the point of picking that language.
		if ( $this->should_filter_term_list() && $this->selected_language() === $link->language_code() ) {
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
	 * language term remains visible for each group — unless a specific language
	 * was picked from the list-table filter (issue #637, see filter_views()), in
	 * which case that pick supersedes this default exclusion and scopes the list
	 * to that language (plus unassigned terms) via {@see filter_clauses()}
	 * instead.
	 *
	 * @param array<string,mixed> $args      Terms query args.
	 * @param string|string[]     $taxonomies Taxonomy names.
	 * @return array<string,mixed>
	 */
	public function filter_get_terms_args( array $args, $taxonomies ) {
		if ( ! $this->should_filter_term_list() ) {
			return $args;
		}

		// `get_terms_args`/`terms_clauses` fire for every get_terms() call that
		// happens during an edit-tags.php request, not just the list table's own
		// row/count query — e.g. `_get_term_hierarchy()` rebuilds and persists
		// `{$taxonomy}_children` via `get_terms( array( 'get' => 'all', ... ) )`
		// whenever a term is saved/deleted on this screen (wp-includes/taxonomy.php).
		// Scoping such a call to one language would bake an incomplete hierarchy
		// into that site-wide option, so `get => 'all'` — a request only an
		// internal "give me literally everything" caller makes — is left alone.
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
	 * Inject the language JOIN/WHERE into the taxonomy list-table's SQL clauses
	 * for a picked language (issue #637). Removes itself immediately (like
	 * {@see \WakaLang\Admin\PostListLanguageFlags::filter_clauses()}) so it never
	 * leaks into a later terms query reusing the same request.
	 *
	 * Uses POLICY_SHOW_EVERYWHERE (not the POLICY_HIDE the default exclusion
	 * above effectively produces) so an as-yet-unassigned term is never hidden
	 * by picking a language — the acceptance criterion for issue #637.
	 *
	 * @param array<string,string> $clauses The terms SQL clause fragments.
	 * @return array<string,string>
	 */
	public function filter_clauses( $clauses ) {
		remove_filter( 'terms_clauses', array( $this, 'filter_clauses' ), 10 );

		return $this->clauses->apply_to_term_clauses( $clauses, $this->filter_language, LanguageQueryClauses::POLICY_SHOW_EVERYWHERE );
	}

	/**
	 * Add the language filter drop-down to the taxonomy list-table's views row.
	 *
	 * Term list tables have no `restrict_manage_posts` equivalent — unlike
	 * `WP_Posts_List_Table`, `WP_Terms_List_Table` never overrides
	 * `extra_tablenav()`, so there is no hook firing inside the top tablenav
	 * actions bar. The `views_edit-{$taxonomy}` filter (fired by
	 * `WP_List_Table::views()`, called just before the list table itself) is the
	 * hook WordPress core actually provides for extending this screen's filter
	 * row, so the drop-down is rendered there as its own small GET form — a
	 * `<select>` picking the target language, mirroring
	 * {@see \WakaLang\Admin\PostListLanguageFlags::render_language_dropdown()} —
	 * rather than inside the (POST) form the list table itself renders into.
	 *
	 * @param array<string,string> $views Existing list-table views.
	 * @return array<string,string>
	 */
	public function filter_views( array $views ) {
		$languages = $this->languages->enabled();
		if ( empty( $languages ) ) {
			return $views;
		}

		$screen    = get_current_screen();
		$taxonomy  = $screen ? (string) $screen->taxonomy : '';
		$post_type = $screen ? (string) $screen->post_type : '';
		$selected  = $this->selected_language();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only, carried into a GET form field below so an active search survives picking a language; no state change.
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';

		$options = '<option value="">' . esc_html__( 'All languages', 'wakalang' ) . '</option>';
		foreach ( $languages as $language ) {
			$options .= sprintf(
				'<option value="%1$s"%2$s>%3$s</option>',
				esc_attr( $language->code() ),
				selected( $selected, $language->code(), false ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- selected() returns a fixed, safe attribute string.
				esc_html( $language->display_name() )
			);
		}

		ob_start();
		submit_button( __( 'Filter', 'wakalang' ), '', '', false );
		$submit = (string) ob_get_clean();

		$markup  = '<form method="get" class="wakalang-admin-term-language-filter">';
		$markup .= '<input type="hidden" name="taxonomy" value="' . esc_attr( $taxonomy ) . '" />';
		$markup .= '<input type="hidden" name="post_type" value="' . esc_attr( $post_type ) . '" />';
		if ( '' !== $search ) {
			// Preserves an active search across a language pick — the post list's
			// equivalent dropdown lives inside the same form as its search box, so
			// it never loses this; this standalone form otherwise would.
			$markup .= '<input type="hidden" name="s" value="' . esc_attr( $search ) . '" />';
		}
		$markup .= '<label class="screen-reader-text" for="' . esc_attr( self::FILTER_VAR ) . '">' . esc_html__( 'Filter by language', 'wakalang' ) . '</label>';
		$markup .= '<select name="' . esc_attr( self::FILTER_VAR ) . '" id="' . esc_attr( self::FILTER_VAR ) . '">' . $options . '</select>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $options built from esc_attr()/esc_html()-escaped fragments above.
		$markup .= $submit; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- submit_button() output is a fixed, safe markup fragment.
		$markup .= '</form>';

		$views['wakalang-language-filter'] = $markup;

		return $views;
	}

	/**
	 * The enabled language picked in the list-table filter, or '' for "all".
	 *
	 * Read-only GET filter (like core's own list-table drop-downs), so no
	 * nonce; the value is validated against the enabled-language registry and
	 * drives no state change.
	 *
	 * @return string
	 */
	private function selected_language() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list-table filter; value validated against the registry below, no state change.
		if ( ! isset( $_GET[ self::FILTER_VAR ] ) ) {
			return '';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see note above.
		$code     = sanitize_text_field( wp_unslash( $_GET[ self::FILTER_VAR ] ) );
		$language = $this->languages->get( $code );

		if ( ! $language || ! $language->is_enabled() ) {
			return '';
		}

		return $language->code();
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
		$language = isset( $_POST['wakalang_term_language'] ) ? LanguageValidator::sanitize_code( wp_unslash( $_POST['wakalang_term_language'] ) ) : '';
		if ( ! $this->languages->is_valid_code( $language ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified inside should_save().
		$raw_group = isset( $_POST['wakalang_term_group_id'] ) ? TranslationGroupResolver::sanitize_group_id( wp_unslash( $_POST['wakalang_term_group_id'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified inside should_save().
		$link_term = isset( $_POST['wakalang_link_term'] ) ? (int) $_POST['wakalang_link_term'] : 0;

		$group_id = $this->target_group_for( $raw_group, $link_term, (int) $term_id );

		// See PostTranslationMetaBox::save() for why this is recomputed on every
		// save rather than only recorded once (issue #725).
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
	 * Resolve the group a term should join.
	 *
	 * @param string $raw_group       Hidden group-id field value.
	 * @param int    $link_term       "Link existing term" field value.
	 * @param int    $current_term_id Term being saved.
	 * @return string|null
	 */
	public function target_group_for( $raw_group, $link_term, $current_term_id ) {
		return TranslationGroupResolver::resolve_target_group( $this->translations, 'term', $raw_group, $link_term, $current_term_id );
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
		return $this->taxonomy_registry->all();
	}
}
