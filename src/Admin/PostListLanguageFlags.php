<?php
/**
 * Translation status flag column for the post/page list tables.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

use WakaLang\Application\DefaultLanguageAssignmentService;
use WakaLang\Language\Flag;
use WakaLang\Language\Language;
use WakaLang\Language\LanguageContext;
use WakaLang\Language\LanguageRepository;
use WakaLang\Infrastructure\TranslatablePostTypes;
use WakaLang\Translation\LanguageQueryClauses;
use WakaLang\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Adds a WPML-style translations column to `edit.php` for posts and pages, plus
 * a language drop-down in the list-table filter bar.
 *
 * The column is only exposed when the free plugin is active with at least one
 * enabled language. List-table rows are primed in batches for the current main
 * admin query so the column renderer does not create an N+1 pattern.
 *
 * The drop-down (PRODUCT_SPEC §9.3) narrows the list to a single language. When a
 * language is picked it scopes the query with the shared {@see LanguageQueryClauses}
 * SQL (the same JOIN/WHERE the front end uses) and supersedes the default
 * "show only the main-language member of each group" exclusion. Unlike the
 * front-end filter this runs in admin, so it cannot reuse FrontRequestGuard (which
 * rejects admin requests); the list-table context is detected directly.
 *
 * Untranslated cells also render a "create translation" link, and the list
 * table gains a bulk action to assign a language to several posts at once
 * (#438) — the one place this otherwise read-only column renderer writes.
 * The assignment itself is delegated to {@see DefaultLanguageAssignmentService}
 * (shared with the Tools screen's single-language sweep) rather than
 * reimplemented here; this class keeps only the admin boundary (capability
 * and in-scope-post-type checks). Unlike Translation Hub — a dedicated,
 * paginated, filterable content x language matrix — this column is a
 * page-local, unfiltered glance view; see {@see TranslationHubPage} for the
 * full one.
 */
class PostListLanguageFlags {

	const COLUMN = 'wakalang_language';

	/**
	 * Request var carrying the picked language code for the list-table filter.
	 */
	const FILTER_VAR = 'wakalang_lang';

	/**
	 * Bulk-action slug prefix; the language code is appended (#438).
	 */
	const BULK_ACTION_PREFIX = 'wakalang_assign_language_';

	/**
	 * Redirect query vars carrying the bulk-assignment result to the notice.
	 */
	const BULK_ASSIGNED_VAR = 'wakalang_bulk_assigned';
	const BULK_SKIPPED_VAR  = 'wakalang_bulk_skipped';
	const BULK_LANGUAGE_VAR = 'wakalang_bulk_language';

	/**
	 * List tables the column, drop-down and language scoping apply to.
	 */
	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $languages;

	/**
	 * Current-language context.
	 *
	 * @var LanguageContext
	 */
	private $context;

	/**
	 * Translation links repository.
	 *
	 * @var TranslationRepository
	 */
	private $translations;

	/**
	 * Shared language-scoping SQL builder (#A1).
	 *
	 * @var LanguageQueryClauses
	 */
	private $clauses;

	/**
	 * Translatable post types.
	 *
	 * @var TranslatablePostTypes
	 */
	private $translatable_post_types;

	/**
	 * Language code carried from {@see filter_list_query()} to the one-shot
	 * {@see filter_clauses()} injector for the active list-table filter.
	 *
	 * @var string
	 */
	private $filter_language = '';

	/**
	 * Primed translation links for the current list-table query.
	 *
	 * @var array<int,\WakaLang\Translation\TranslationLink>
	 */
	private $links = array();

	/**
	 * Primed translation-group members, keyed by group id then language code.
	 *
	 * @var array<string,array<string,int>>
	 */
	private $group_members = array();

	/**
	 * Primed freshness markers, keyed by post id.
	 *
	 * @var array<int,bool>
	 */
	private $needs_update = array();

	/**
	 * Shared "assign one language to a set of post ids" logic (#438's bulk
	 * action reuses the Tools screen's single-language sweep instead of
	 * reimplementing the assign/skip loop).
	 *
	 * @var DefaultLanguageAssignmentService
	 */
	private $assignment;

	/**
	 * Constructor.
	 *
	 * @param LanguageRepository                    $languages    Language registry.
	 * @param LanguageContext                       $context      Current-language context.
	 * @param TranslationRepository                 $translations Translation links repository.
	 * @param LanguageQueryClauses                  $clauses      Shared language-scoping SQL builder.
	 * @param TranslatablePostTypes|null            $translatable_post_types Supported post types.
	 * @param DefaultLanguageAssignmentService|null $assignment   Shared bulk-assignment logic; defaults to a
	 *                                                            new instance over the same repositories.
	 */
	public function __construct( LanguageRepository $languages, LanguageContext $context, TranslationRepository $translations, LanguageQueryClauses $clauses, ?TranslatablePostTypes $translatable_post_types = null, ?DefaultLanguageAssignmentService $assignment = null ) {
		$this->languages               = $languages;
		$this->context                 = $context;
		$this->translations            = $translations;
		$this->clauses                 = $clauses;
		$this->translatable_post_types = $translatable_post_types ? $translatable_post_types : new TranslatablePostTypes( new \WakaLang\Infrastructure\Options() );
		$this->assignment              = $assignment ? $assignment : new DefaultLanguageAssignmentService( $translations, $languages );
	}

	/**
	 * Hook into the admin list tables.
	 *
	 * @return void
	 */
	public function register() {
		foreach ( $this->translatable_post_types->all() as $post_type ) {
			if ( 'post' === $post_type ) {
				add_filter( 'manage_posts_columns', array( $this, 'filter_columns' ) );
				add_action( 'manage_posts_custom_column', array( $this, 'render_column' ), 10, 2 );
			} elseif ( 'page' === $post_type ) {
				add_filter( 'manage_pages_columns', array( $this, 'filter_columns' ) );
				add_action( 'manage_pages_custom_column', array( $this, 'render_column' ), 10, 2 );
			} else {
				add_filter( 'manage_' . $post_type . '_posts_columns', array( $this, 'filter_columns' ) );
				add_action( 'manage_' . $post_type . '_posts_custom_column', array( $this, 'render_column' ), 10, 2 );
			}

			// The edit.php list-table screen id is 'edit-{$post_type}' for every
			// post type (post/page included) — unlike the column hooks above, WP
			// core never special-cases post/page here, so one branch covers all.
			$screen_id = 'edit-' . $post_type;
			add_filter( 'bulk_actions-' . $screen_id, array( $this, 'filter_bulk_actions' ) );
			add_filter( 'handle_bulk_actions-' . $screen_id, array( $this, 'handle_bulk_actions' ), 10, 3 );
		}
		add_action( 'restrict_manage_posts', array( $this, 'render_language_dropdown' ) );
		add_action( 'pre_get_posts', array( $this, 'filter_list_query' ) );
		add_filter( 'the_posts', array( $this, 'prime_list_table_rows' ), 10, 2 );
		add_action( 'admin_notices', array( $this, 'render_bulk_action_notice' ) );
	}

	/**
	 * Inject the language column into the list-table columns.
	 *
	 * @param array<string,string> $columns Existing columns.
	 * @return array<string,string>
	 */
	public function filter_columns( array $columns ) {
		if ( empty( $this->languages->enabled() ) ) {
			return $columns;
		}

		$filtered = array();

		foreach ( $columns as $key => $label ) {
			$filtered[ $key ] = $label;

			if ( 'title' === $key ) {
				$filtered[ self::COLUMN ] = __( 'Translations', 'wakalang' );
			}
		}

		if ( ! isset( $filtered[ self::COLUMN ] ) ) {
			$filtered[ self::COLUMN ] = __( 'Translations', 'wakalang' );
		}

		return $filtered;
	}

	/**
	 * Render the language filter drop-down in the list-table filter bar.
	 *
	 * Fires on `restrict_manage_posts` for the post/page list tables only. The
	 * picked code becomes a `wakalang_lang` GET param consumed by
	 * {@see filter_list_query()}.
	 *
	 * @param string $post_type Post type the current list table renders.
	 * @return void
	 */
	public function render_language_dropdown( $post_type ) {
		if ( ! $this->is_supported_post_type( $post_type ) ) {
			return;
		}

		$languages = $this->languages->enabled();
		if ( empty( $languages ) ) {
			return;
		}

		$selected = $this->selected_language();

		echo '<label class="screen-reader-text" for="' . esc_attr( self::FILTER_VAR ) . '">'
			. esc_html__( 'Filter by language', 'wakalang' ) . '</label>';
		echo '<select name="' . esc_attr( self::FILTER_VAR ) . '" id="' . esc_attr( self::FILTER_VAR ) . '">';
		echo '<option value="">' . esc_html__( 'All languages', 'wakalang' ) . '</option>';

		foreach ( $languages as $language ) {
			printf(
				'<option value="%1$s"%2$s>%3$s</option>',
				esc_attr( $language->code() ),
				selected( $selected, $language->code(), false ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- selected() returns a fixed, safe attribute string.
				esc_html( $language->display_name() )
			);
		}

		echo '</select>';
	}

	/**
	 * Scope post/page list tables to one language, else hide non-main rows.
	 *
	 * @param object $query Query object.
	 * @return void
	 */
	public function filter_list_query( $query ) {
		if ( ! $this->should_filter_list_query( $query ) ) {
			return;
		}

		$post_type = $this->query_post_type( $query );
		if ( ! $this->is_supported_post_type( $post_type ) ) {
			return;
		}

		// An explicit pick from the drop-down scopes the list to that language with
		// the shared #A1 SQL and supersedes the default main-language exclusion.
		$selected = $this->selected_language();
		if ( '' !== $selected ) {
			$this->filter_language = $selected;
			add_filter( 'posts_clauses', array( $this, 'filter_clauses' ) );
			return;
		}

		$exclude = array();
		if ( method_exists( $query, 'get' ) ) {
			$exclude = array_map( 'intval', (array) $query->get( 'post__not_in' ) );
		}

		$exclude = array_merge( $exclude, $this->exclude_non_main_language_posts( $post_type ) );
		$exclude = array_values( array_unique( array_filter( $exclude ) ) );

		if ( empty( $exclude ) || ! method_exists( $query, 'set' ) ) {
			return;
		}

		$query->set( 'post__not_in', $exclude );
	}

	/**
	 * Inject the language JOIN/WHERE into the list-table query's SQL clauses.
	 *
	 * Removes itself immediately (so it never leaks into a later query reusing the
	 * same get_posts() path), then defers to the shared #A1 splice. POLICY_HIDE
	 * limits the list to posts actually assigned to the picked language.
	 *
	 * @param array<string,string> $clauses The SQL clause fragments.
	 * @return array<string,string>
	 */
	public function filter_clauses( $clauses ) {
		remove_filter( 'posts_clauses', array( $this, 'filter_clauses' ), 10 );

		return $this->clauses->apply_to_clauses( $clauses, $this->filter_language, LanguageQueryClauses::POLICY_HIDE );
	}

	/**
	 * Prime translation links for the current main admin query.
	 *
	 * @param array<int,mixed> $posts Posts returned by the query.
	 * @param object           $query Query object.
	 * @return array<int,mixed>
	 */
	public function prime_list_table_rows( array $posts, $query ) {
		$this->links         = array();
		$this->group_members = array();
		$this->needs_update  = array();

		if ( ! $this->should_prime( $query, $posts ) ) {
			return $posts;
		}

		$ids = array();
		foreach ( $posts as $post ) {
			if ( is_object( $post ) && isset( $post->ID ) ) {
				$ids[] = (int) $post->ID;
			}
		}

		if ( empty( $ids ) ) {
			return $posts;
		}

		$this->links = $this->translations->find_for_objects( 'post', $ids );
		$this->prime_group_members( $this->links );

		return $posts;
	}

	/**
	 * Render the current row's language flag.
	 *
	 * @param string $column  Column name.
	 * @param int    $post_id Row post id.
	 * @return void
	 */
	public function render_column( $column, $post_id ) {
		if ( self::COLUMN !== (string) $column ) {
			return;
		}

		$members = $this->members_for_post( (int) $post_id );

		// Every enabled language gets a cell item: an existing member renders as
		// a flag/edit link, a missing one as a "create translation" link (#438)
		// so the column doubles as a translation coverage grid. Zero enabled
		// languages falls straight through to the empty-items placeholder below.
		// A language whose locale can't resolve to a flag emoji still gets an
		// item — Flag::for_language_or_label() falls back to its display name
		// (#441) rather than vanishing, unifying with PostTranslationMetaBox.
		$items = array();
		foreach ( $this->languages->enabled() as $language ) {
			$flag    = Flag::for_language_or_label( $language );
			$code    = $language->code();
			$items[] = isset( $members[ $code ] )
				? $this->render_language_item( $language, $flag, (int) $members[ $code ] )
				: $this->render_create_link_item( $language, $flag, (int) $post_id );
		}

		if ( empty( $items ) ) {
			echo '<span class="wakalang-admin-language-flag wakalang-admin-language-flag--empty" aria-hidden="true">&mdash;</span>';
			return;
		}

		echo '<div class="wakalang-admin-language-flags">' . implode( ' ', $items ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- items are escaped by render_language_item()/render_create_link_item().
	}

	/**
	 * Add one "Assign language: X" bulk action per enabled language to the
	 * post/page (and opted-in CPT) list-table bulk-actions drop-down (#438).
	 *
	 * @param array<string,string> $actions Existing bulk actions.
	 * @return array<string,string>
	 */
	public function filter_bulk_actions( array $actions ) {
		// One action per language, not one action plus a language picker: core's
		// bulk-actions drop-down has no built-in slot for a follow-up control, and
		// WakaLang targets a small/medium multilingual site (PRODUCT_SPEC §2.2/§2.5),
		// so a handful of extra entries stays readable.
		foreach ( $this->languages->enabled() as $language ) {
			$actions[ self::BULK_ACTION_PREFIX . $language->code() ] = sprintf(
				/* translators: %s: language name. */
				__( 'Assign language: %s', 'wakalang' ),
				$language->display_name()
			);
		}

		return $actions;
	}

	/**
	 * Link every selected post with no translation group of its own to a fresh
	 * group in the picked language; a post that already belongs to a group is
	 * left untouched and counted as skipped (#438).
	 *
	 * WordPress core verifies the bulk-action nonce and resolves `$post_ids`
	 * before this filter fires (see `wp-admin/edit.php`), but it does not check
	 * per-post edit capability for a third-party bulk action, so that is
	 * checked here.
	 *
	 * @param string $redirect_to Redirect URL core will send the browser to.
	 * @param string $doaction    The submitted bulk-action slug.
	 * @param int[]  $post_ids    Selected post ids.
	 * @return string
	 */
	public function handle_bulk_actions( $redirect_to, $doaction, $post_ids ) {
		$code = self::language_code_from_bulk_action( (string) $doaction );
		if ( '' === $code ) {
			return $redirect_to;
		}

		$language = $this->languages->get( $code );
		if ( ! $language || ! $language->is_enabled() ) {
			return $redirect_to;
		}

		// This class's own admin boundary: only ids the current user may edit and
		// whose post type is in scope for this list table go on to the shared
		// assignment logic. The actual assign/skip/count loop is not
		// reimplemented here — {@see DefaultLanguageAssignmentService::assign_ids()}
		// is the same logic the Tools screen's single-language sweep uses.
		$eligible_ids = array();
		foreach ( (array) $post_ids as $post_id ) {
			$post_id   = (int) $post_id;
			$post_type = get_post_type( $post_id );

			if ( current_user_can( 'edit_post', $post_id ) && $post_type && $this->is_supported_post_type( $post_type ) ) {
				$eligible_ids[] = $post_id;
			}
		}

		$result = $this->assignment->assign_ids( $eligible_ids, $code );

		return add_query_arg(
			array(
				self::BULK_ASSIGNED_VAR => $result['assigned'],
				self::BULK_SKIPPED_VAR  => $result['skipped'],
				self::BULK_LANGUAGE_VAR => $code,
			),
			$redirect_to
		);
	}

	/**
	 * Render the bulk-assignment result notice from the redirect's query args.
	 *
	 * Read-only summary of an action WordPress core already nonce-verified
	 * before redirecting here (see {@see handle_bulk_actions()}); no state
	 * change, so no nonce is re-checked (same rationale as
	 * {@see selected_language()}).
	 *
	 * @return void
	 */
	public function render_bulk_action_notice() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only summary of an already-verified bulk action redirect; no state change.
		if ( ! isset( $_GET[ self::BULK_ASSIGNED_VAR ] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see note above.
		$assigned = (int) $_GET[ self::BULK_ASSIGNED_VAR ];
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see note above.
		$skipped = isset( $_GET[ self::BULK_SKIPPED_VAR ] ) ? (int) $_GET[ self::BULK_SKIPPED_VAR ] : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see note above.
		$code = isset( $_GET[ self::BULK_LANGUAGE_VAR ] ) ? sanitize_key( wp_unslash( $_GET[ self::BULK_LANGUAGE_VAR ] ) ) : '';

		$language = $this->languages->get( $code );
		if ( ! $language ) {
			return;
		}

		printf(
			'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: 1: language name, 2: number of posts assigned, 3: number of posts skipped because they already had a language. */
					__( 'Language assigned: %1$s — assigned %2$d, skipped %3$d.', 'wakalang' ),
					$language->display_name(),
					$assigned,
					$skipped
				)
			)
		);
	}

	/**
	 * Whether the list-table rows should be primed for this query.
	 *
	 * @param object           $query Query object.
	 * @param array<int,mixed> $posts Posts from the query.
	 * @return bool
	 */
	private function should_prime( $query, array $posts ) {
		if ( ! is_admin() || empty( $posts ) ) {
			return false;
		}

		if ( ! method_exists( $query, 'is_main_query' ) || ! $query->is_main_query() ) {
			return false;
		}

		$post_type = $this->query_post_type( $query );
		return $this->is_supported_post_type( $post_type );
	}

	/**
	 * Translation members to display for a row, keyed by language code.
	 *
	 * Linked rows show their whole translation group. Unlinked rows fall back to
	 * the current request language, provided that language is enabled.
	 *
	 * @param int $post_id Post id.
	 * @return array<string,int>
	 */
	private function members_for_post( $post_id ) {
		$link = isset( $this->links[ $post_id ] ) ? $this->links[ $post_id ] : $this->translations->find_for_object( 'post', $post_id );

		if ( $link ) {
			return isset( $this->group_members[ $link->group_id() ] )
				? $this->group_members[ $link->group_id() ]
				: $this->group_members( $link->group_id() );
		}

		$current = $this->languages->get( $this->context->get_current_language() );
		if ( $current && $current->is_enabled() ) {
			return array( $current->code() => (int) $post_id );
		}

		return array();
	}

	/**
	 * Prime group memberships for the current list-table rows.
	 *
	 * Fetches every distinct group discovered in `$links` with a single
	 * {@see TranslationRepository::find_for_groups()} call, so a page of N rows
	 * spanning M distinct translation groups costs one query regardless of M
	 * (issue #433) instead of one `translations_in_group()` query per group.
	 *
	 * @param array<int,\WakaLang\Translation\TranslationLink> $links Row links.
	 * @return void
	 */
	private function prime_group_members( array $links ) {
		$group_ids = array();
		foreach ( $links as $link ) {
			$group_ids[ $link->group_id() ] = true;
		}

		if ( empty( $group_ids ) ) {
			return;
		}

		$links_by_group = $this->translations->find_for_groups( array_keys( $group_ids ) );

		foreach ( array_keys( $group_ids ) as $group_id ) {
			$this->group_members[ $group_id ] = $this->members_from_links(
				isset( $links_by_group[ $group_id ] ) ? $links_by_group[ $group_id ] : array()
			);
		}
	}

	/**
	 * Translation-group post members by language code, for a group not already
	 * primed by {@see prime_group_members()} (e.g. a row outside the current
	 * main query).
	 *
	 * @param string $group_id Translation group id.
	 * @return array<string,int>
	 */
	private function group_members( $group_id ) {
		return $this->members_from_links( $this->translations->translations_in_group( $group_id ) );
	}

	/**
	 * Reduce a group's links to post members by language code (enabled
	 * languages only), priming {@see $needs_update} for each member along the
	 * way.
	 *
	 * @param \WakaLang\Translation\TranslationLink[] $links Group's links.
	 * @return array<string,int>
	 */
	private function members_from_links( array $links ) {
		$members = array();
		foreach ( $links as $member ) {
			if ( 'post' !== $member->object_type() ) {
				continue;
			}

			$language = $this->languages->get( $member->language_code() );
			if ( ! $language || ! $language->is_enabled() ) {
				continue;
			}

			$members[ $member->language_code() ]        = $member->object_id();
			$this->needs_update[ $member->object_id() ] = $member->needs_update();
		}

		return $members;
	}

	/**
	 * Render one list-table language status item.
	 *
	 * @param Language $language Language.
	 * @param string   $flag     Language's resolved flag emoji, or its display name when unresolvable.
	 * @param int      $post_id  Target post id.
	 * @return string
	 */
	private function render_language_item( Language $language, $flag, $post_id ) {
		$needs_update = $this->post_needs_update( $post_id );
		$label        = $this->language_item_label( $language, $needs_update );
		$edit         = get_edit_post_link( (int) $post_id, 'url' );

		if ( $edit ) {
			return sprintf(
				'<a class="wakalang-admin-language-flag%4$s" href="%1$s" aria-label="%2$s" title="%2$s">%3$s</a>',
				esc_url( $edit ),
				esc_attr( $label ),
				esc_html( $flag ),
				$needs_update ? ' wakalang-admin-language-flag--needs-update' : ''
			);
		}

		return sprintf(
			'<span class="wakalang-admin-language-flag%3$s" aria-label="%1$s" title="%1$s">%2$s</span>',
			esc_attr( $label ),
			esc_html( $flag ),
			$needs_update ? ' wakalang-admin-language-flag--needs-update' : ''
		);
	}

	/**
	 * Render a "create translation" link for a language the row has no member
	 * in yet, reusing the same nonce-protected admin-post URL the post-editor
	 * meta box and Translation Hub already link to (#438).
	 *
	 * @param Language $language Missing language.
	 * @param string   $flag     Language's resolved flag emoji, or its display name when unresolvable.
	 * @param int      $post_id  Source post id.
	 * @return string
	 */
	private function render_create_link_item( Language $language, $flag, $post_id ) {
		$label = sprintf(
			/* translators: %s: language name. */
			__( 'Create %s version', 'wakalang' ),
			$language->display_name()
		);

		return sprintf(
			'<a class="wakalang-admin-language-flag wakalang-admin-language-flag--create" href="%1$s" aria-label="%2$s" title="%2$s">%3$s<span class="wakalang-admin-language-flag__plus" aria-hidden="true">+</span></a>',
			esc_url( PostTranslationMetaBox::create_translation_url( $post_id, $language->code() ) ),
			esc_attr( $label ),
			esc_html( $flag )
		);
	}

	/**
	 * Accessible label for a language item, including freshness state.
	 *
	 * @param Language $language     Language.
	 * @param bool     $needs_update Whether the translation needs update.
	 * @return string
	 */
	private function language_item_label( Language $language, $needs_update ) {
		if ( ! $needs_update ) {
			return $language->display_name();
		}

		return sprintf(
			/* translators: %s: language name. */
			__( '%s needs update', 'wakalang' ),
			$language->display_name()
		);
	}

	/**
	 * Whether a post's translation row is marked stale.
	 *
	 * @param int $post_id Post id.
	 * @return bool
	 */
	private function post_needs_update( $post_id ) {
		$post_id = (int) $post_id;
		if ( array_key_exists( $post_id, $this->needs_update ) ) {
			return $this->needs_update[ $post_id ];
		}

		$link                           = $this->translations->find_for_object( 'post', (int) $post_id );
		$this->needs_update[ $post_id ] = $link ? $link->needs_update() : false;

		return $this->needs_update[ $post_id ];
	}

	/**
	 * Post ids that should be hidden from post/page list tables.
	 *
	 * Only translated posts that are not the current site's main-language member
	 * of their group are removed. If a group does not have a main-language member
	 * yet, the existing posts remain visible.
	 *
	 * @param string $post_type Post type.
	 * @return int[]
	 */
	private function exclude_non_main_language_posts( $post_type ) {
		$main_code = $this->languages->main_code();
		$groups    = array();

		foreach ( $this->translations->all_links() as $link ) {
			if ( 'post' !== $link->object_type() || $post_type !== $link->object_subtype() ) {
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
	 * The enabled language picked in the list-table filter, or '' for "all".
	 *
	 * Read-only GET filter (like core's category/date list-table drop-downs), so
	 * no nonce; the value is validated against the enabled-language registry and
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
	 * Whether the current admin request is a post/page list table query.
	 *
	 * @param object $query Query object.
	 * @return bool
	 */
	private function should_filter_list_query( $query ) {
		if ( ! is_admin() || empty( $this->languages->enabled() ) ) {
			return false;
		}

		$pagenow = isset( $GLOBALS['pagenow'] ) ? (string) $GLOBALS['pagenow'] : '';
		if ( 'edit.php' !== $pagenow ) {
			return false;
		}

		return method_exists( $query, 'is_main_query' ) && $query->is_main_query();
	}

	/**
	 * The post type represented by a list-table query.
	 *
	 * @param object $query Query object.
	 * @return string
	 */
	private function query_post_type( $query ) {
		if ( ! method_exists( $query, 'get' ) ) {
			return '';
		}

		$post_type = $query->get( 'post_type' );
		if ( is_array( $post_type ) ) {
			$post_type = reset( $post_type );
		}

		return '' === (string) $post_type ? 'post' : (string) $post_type;
	}

	/**
	 * Whether a post type is in scope for the language column / filter.
	 *
	 * @param string $post_type Post type slug.
	 * @return bool
	 */
	private function is_supported_post_type( $post_type ) {
		return $this->translatable_post_types->supports( $post_type );
	}

	/**
	 * Recover the language code from a bulk-action slug, or '' if the slug
	 * belongs to a different (e.g. core) bulk action.
	 *
	 * @param string $doaction Bulk-action slug.
	 * @return string
	 */
	private static function language_code_from_bulk_action( $doaction ) {
		if ( 0 !== strpos( $doaction, self::BULK_ACTION_PREFIX ) ) {
			return '';
		}

		return substr( $doaction, strlen( self::BULK_ACTION_PREFIX ) );
	}
}
