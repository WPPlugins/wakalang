<?php
/**
 * Translation status flag column for the post/page list tables.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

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
 */
class PostListLanguageFlags {

	const COLUMN = 'wakalang_language';

	/**
	 * Request var carrying the picked language code for the list-table filter.
	 */
	const FILTER_VAR = 'wakalang_lang';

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
	 * Constructor.
	 *
	 * @param LanguageRepository         $languages    Language registry.
	 * @param LanguageContext            $context      Current-language context.
	 * @param TranslationRepository      $translations Translation links repository.
	 * @param LanguageQueryClauses       $clauses      Shared language-scoping SQL builder.
	 * @param TranslatablePostTypes|null $translatable_post_types Supported post types.
	 */
	public function __construct( LanguageRepository $languages, LanguageContext $context, TranslationRepository $translations, LanguageQueryClauses $clauses, TranslatablePostTypes $translatable_post_types = null ) {
		$this->languages               = $languages;
		$this->context                 = $context;
		$this->translations            = $translations;
		$this->clauses                 = $clauses;
		$this->translatable_post_types = $translatable_post_types ? $translatable_post_types : new TranslatablePostTypes( new \WakaLang\Infrastructure\Options() );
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
		}
		add_action( 'restrict_manage_posts', array( $this, 'render_language_dropdown' ) );
		add_action( 'pre_get_posts', array( $this, 'filter_list_query' ) );
		add_filter( 'the_posts', array( $this, 'prime_list_table_rows' ), 10, 2 );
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
		if ( empty( $members ) ) {
			echo '<span class="wakalang-admin-language-flag wakalang-admin-language-flag--empty" aria-hidden="true">&mdash;</span>';
			return;
		}

		$items = array();
		foreach ( $this->languages->enabled() as $language ) {
			if ( ! isset( $members[ $language->code() ] ) ) {
				continue;
			}

			$item = $this->render_language_item( $language, (int) $members[ $language->code() ] );
			if ( '' !== $item ) {
				$items[] = $item;
			}
		}

		if ( empty( $items ) ) {
			echo '<span class="wakalang-admin-language-flag wakalang-admin-language-flag--empty" aria-hidden="true">&mdash;</span>';
			return;
		}

		echo '<div class="wakalang-admin-language-flags">' . implode( ' ', $items ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- items are escaped by render_language_item().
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
	 * @param array<int,\WakaLang\Translation\TranslationLink> $links Row links.
	 * @return void
	 */
	private function prime_group_members( array $links ) {
		foreach ( $links as $link ) {
			if ( isset( $this->group_members[ $link->group_id() ] ) ) {
				continue;
			}

			$this->group_members[ $link->group_id() ] = $this->group_members( $link->group_id() );
		}
	}

	/**
	 * Translation-group post members by language code.
	 *
	 * @param string $group_id Translation group id.
	 * @return array<string,int>
	 */
	private function group_members( $group_id ) {
		$members = array();
		foreach ( $this->translations->translations_in_group( $group_id ) as $member ) {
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
	 * @param int      $post_id  Target post id.
	 * @return string
	 */
	private function render_language_item( Language $language, $post_id ) {
		$flag = Flag::for_language( $language );
		if ( '' === $flag ) {
			return '';
		}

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
}
