<?php
/**
 * Translation Hub: content x language matrix admin screen (issue #284).
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

use WakaLang\Application\BulkTranslationDraftService;
use WakaLang\Infrastructure\TranslatablePostTypes;
use WakaLang\Permissions\TranslationPermissionService;
use WakaLang\Translation\TranslationHubMatrix;
use WakaLang\Translation\TranslationHubQuery;

defined( 'ABSPATH' ) || exit;

/**
 * One operations screen for translation coverage and next steps: a row per
 * piece of content, a column per enabled language, a status badge and an
 * action link (create translation / edit) in every cell.
 *
 * Filters (post type, language, status, updated date, search, sort) live
 * entirely in `$_GET` via a plain GET form, so every filtered/sorted view is a
 * bookmarkable/shareable URL. Row data comes from {@see TranslationHubMatrix},
 * which bounds the query count regardless of page size (no N+1 across rows x
 * languages). Rows-per-page (issue #443) is the one piece of view state kept
 * outside the URL, following WordPress's own Screen Options convention: it is
 * a per-admin preference (user meta), not a filter — sharing a Hub URL between
 * two admins with different preferences already behaves this way on every
 * core list-table screen.
 *
 * A user restricted by {@see TranslationPermissionService} (Issue #304) only
 * ever sees the language columns in their assigned allow-list — both the
 * table header/cells and the language filter dropdown, since both are driven
 * off the same (filtered) language list — and an out-of-allow-list `language`
 * GET filter is reset before it ever reaches the matrix query, so a crafted
 * URL cannot be used to infer which content has a translation in a language
 * outside the user's allow-list from row presence/absence alone. The same
 * allow-list re-gates a bulk "create translation" selection (see
 * {@see handle_bulk_create()}) since a crafted POST body could otherwise name
 * a language whose column was never rendered.
 */
class TranslationHubPage {

	/**
	 * Submenu page slug.
	 */
	const PAGE_SLUG = 'wakalang-translation-hub';

	/**
	 * Default rows per page, before a per-admin Screen Options preference.
	 */
	const PER_PAGE = 20;

	/**
	 * Screen Options `per_page` option/user-meta key.
	 */
	const PER_PAGE_OPTION = 'wakalang_hub_per_page';

	/**
	 * `$_GET` flag requesting a CSV export of the filtered result set.
	 */
	const EXPORT_VAR = 'wakalang_hub_export';

	/**
	 * CSV export row cap — a manual, admin-triggered export of a small/medium
	 * multilingual site's content (PRODUCT_SPEC §2.2/§2.5), not a paged/streamed
	 * bulk-data pipeline.
	 */
	const CSV_EXPORT_LIMIT = 5000;

	/**
	 * POST field name for the bulk "create translation" cell-selection checkboxes.
	 */
	const SELECTION_FIELD = 'wakalang_hub_selection';

	/**
	 * POST field name (also the submit button name) marking a bulk-create submission.
	 */
	const BULK_CREATE_FIELD = 'wakalang_hub_bulk_create';

	/**
	 * `$_GET` flag carrying the bulk-create result to the post-redirect notice.
	 */
	const BULK_STATUS_VAR = 'wakalang_hub_bulk';

	/**
	 * Matrix row builder.
	 *
	 * @var TranslationHubMatrix
	 */
	private $matrix;

	/**
	 * Translatable post type resolver (for the post-type filter's options).
	 *
	 * @var TranslatablePostTypes
	 */
	private $post_types;

	/**
	 * Language allow-list permission service.
	 *
	 * @var TranslationPermissionService
	 */
	private $permissions;

	/**
	 * Bulk translation-draft creation service (issue #443).
	 *
	 * @var BulkTranslationDraftService
	 */
	private $bulk_create;

	/**
	 * Memoized {@see status_choices()} result. A CSV export calls
	 * {@see status_label()} once per cell — up to {@see CSV_EXPORT_LIMIT} rows
	 * times the language count — so the 4-entry translated array is built at
	 * most once per request rather than once per cell.
	 *
	 * @var array<string,string>|null
	 */
	private $status_choices_cache;

	/**
	 * Constructor.
	 *
	 * @param TranslationHubMatrix         $matrix      Matrix row builder.
	 * @param TranslatablePostTypes        $post_types  Translatable post type resolver.
	 * @param TranslationPermissionService $permissions Language allow-list permission service.
	 * @param BulkTranslationDraftService  $bulk_create Bulk translation-draft creation service.
	 */
	public function __construct( TranslationHubMatrix $matrix, TranslatablePostTypes $post_types, TranslationPermissionService $permissions, BulkTranslationDraftService $bulk_create ) {
		$this->matrix      = $matrix;
		$this->post_types  = $post_types;
		$this->permissions = $permissions;
		$this->bulk_create = $bulk_create;
	}

	/**
	 * Register the admin_menu hook and the bulk-create POST dispatch.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_init', array( $this, 'handle_bulk_create' ) );
	}

	/**
	 * Register the submenu page under the WakaLang top-level menu, plus the
	 * page-scoped `load-{hook}` actions for Screen Options and CSV export.
	 *
	 * @return void
	 */
	public function register_menu() {
		$hook = add_submenu_page(
			LanguagesPage::MENU_SLUG,
			__( 'Translation Hub', 'wakalang' ),
			__( 'Translation Hub', 'wakalang' ),
			'edit_posts',
			self::PAGE_SLUG,
			array( $this, 'render' )
		);

		add_action( "load-{$hook}", array( $this, 'add_screen_options' ) );
		add_action( "load-{$hook}", array( $this, 'maybe_export_csv' ) );
		add_filter( 'set_screen_option_' . self::PER_PAGE_OPTION, array( $this, 'save_screen_option' ), 10, 3 );
	}

	/**
	 * Register the `per_page` Screen Options field (WordPress's own per-admin
	 * list-table row-count preference), gated on the same capability as the
	 * page itself.
	 *
	 * @return void
	 */
	public function add_screen_options() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		add_screen_option(
			'per_page',
			array(
				'label'   => __( 'Rows per page', 'wakalang' ),
				'default' => self::PER_PAGE,
				'option'  => self::PER_PAGE_OPTION,
			)
		);
	}

	/**
	 * Validate a submitted Screen Options `per_page` value.
	 *
	 * @param mixed  $status Value core would otherwise save (false to reject).
	 * @param string $option Option name the value was submitted for.
	 * @param mixed  $value  Submitted raw value.
	 * @return mixed The bounded integer to persist, or $status unchanged when this option or value is not ours to validate.
	 */
	public function save_screen_option( $status, $option, $value ) {
		if ( self::PER_PAGE_OPTION !== $option ) {
			return $status;
		}

		$value = (int) $value;

		return ( $value > 0 && $value <= 999 ) ? $value : $status;
	}

	/**
	 * The effective rows-per-page for the current admin: their stored Screen
	 * Options preference, or {@see PER_PAGE} without one.
	 *
	 * @return int
	 */
	private function per_page() {
		$stored = (int) get_user_meta( get_current_user_id(), self::PER_PAGE_OPTION, true );

		return $stored > 0 ? $stored : self::PER_PAGE;
	}

	/**
	 * Parse and sanitize the filter/paging/sort state from a `$_GET`-shaped array.
	 *
	 * Pure function (no super-global access) so it is directly unit-testable;
	 * {@see render()} is the only caller that reaches into `$_GET` itself.
	 *
	 * @param array<string,mixed> $get Raw request array.
	 * @return array{post_type:string,language:string,status:string,search:string,updated_since:string,updated_until:string,orderby:string,order:string,paged:int}
	 */
	public function filters_from_request( array $get ) {
		return array(
			'post_type'     => isset( $get['post_type'] ) ? sanitize_key( wp_unslash( $get['post_type'] ) ) : '',
			'language'      => isset( $get['language'] ) ? sanitize_key( wp_unslash( $get['language'] ) ) : '',
			'status'        => isset( $get['status'] ) ? sanitize_key( wp_unslash( $get['status'] ) ) : '',
			'search'        => isset( $get['search'] ) ? sanitize_text_field( wp_unslash( $get['search'] ) ) : '',
			'updated_since' => $this->sanitize_date( isset( $get['updated_since'] ) ? $get['updated_since'] : '' ),
			'updated_until' => $this->sanitize_date( isset( $get['updated_until'] ) ? $get['updated_until'] : '' ),
			'orderby'       => $this->sanitize_orderby( isset( $get['orderby'] ) ? $get['orderby'] : '' ),
			'order'         => $this->sanitize_order( isset( $get['order'] ) ? $get['order'] : '' ),
			'paged'         => isset( $get['paged'] ) ? max( 1, (int) $get['paged'] ) : 1,
		);
	}

	/**
	 * Reset the `language` filter to "all" when it names a language outside a
	 * restricted user's allow-list, before the filters ever reach the matrix
	 * query — an unrestricted user's filters are returned unchanged.
	 *
	 * @param array<string,mixed> $filters Filter state from {@see filters_from_request()}.
	 * @param int                 $user_id Current user id.
	 * @return array<string,mixed>
	 */
	private function scope_filters_to_allowed_languages( array $filters, $user_id ) {
		if ( '' === $filters['language'] || $this->permissions->can_access_language( $user_id, $filters['language'] ) ) {
			return $filters;
		}

		$filters['language'] = '';

		return $filters;
	}

	/**
	 * The language columns visible to the current user: every enabled language
	 * for an unrestricted user (`can_access_language()` is unconditionally true
	 * for one), or only the assigned allow-list for a restricted one.
	 *
	 * @param \WakaLang\Language\Language[] $languages Enabled languages from {@see TranslationHubMatrix::fetch()}.
	 * @param int                           $user_id   Current user id.
	 * @return \WakaLang\Language\Language[]
	 */
	private function visible_languages( array $languages, $user_id ) {
		$permissions = $this->permissions;

		return array_values(
			array_filter(
				$languages,
				static function ( $language ) use ( $permissions, $user_id ) {
					return $permissions->can_access_language( $user_id, $language->code() );
				}
			)
		);
	}

	/**
	 * Render the screen.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		$scoped  = $this->scoped_result( $_GET, $this->per_page() ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter state, the WP list-table convention; no state is written.
		$filters = $scoped['filters'];
		$result  = $scoped['result'];
		?>
		<div class="wrap">
			<?php ( new AdminHeader() )->render( self::PAGE_SLUG ); ?>
			<h1><?php esc_html_e( 'Translation Hub', 'wakalang' ); ?></h1>
			<p class="description">
				<?php esc_html_e( 'Every piece of content and how translated it is, in one place.', 'wakalang' ); ?>
			</p>
			<?php $this->render_bulk_notice(); ?>
			<?php $this->render_filter_form( $filters, $result['languages'] ); ?>
			<p>
				<a class="button" href="<?php echo esc_url( $this->export_csv_url( $filters ) ); ?>">
					<?php esc_html_e( 'Export CSV', 'wakalang' ); ?>
				</a>
			</p>
			<form method="post">
				<?php wp_nonce_field( PostTranslationMetaBox::CREATE_NONCE ); ?>
				<?php $this->render_filter_state_fields( $filters ); ?>
				<?php $this->render_table( $result, $filters ); ?>
				<?php if ( ! empty( $result['rows'] ) ) : ?>
					<?php $this->render_bulk_actions(); ?>
				<?php endif; ?>
			</form>
			<?php $this->render_pagination( $result, $filters ); ?>
		</div>
		<?php
	}

	/**
	 * Render the GET filter form.
	 *
	 * @param array<string,mixed>           $filters   Current filter state.
	 * @param \WakaLang\Language\Language[] $languages Enabled languages (shared with {@see render_table()} via the matrix result, so both read the same set).
	 * @return void
	 */
	private function render_filter_form( array $filters, array $languages ) {
		$language_choices = array();
		foreach ( $languages as $language ) {
			$language_choices[ $language->code() ] = $language->display_name();
		}
		?>
		<form method="get">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE_SLUG ); ?>" />
			<?php
			$this->render_filter_state_fields(
				array(
					'orderby' => $filters['orderby'],
					'order'   => $filters['order'],
				)
			);
			?>
			<p class="wakalang-hub-filters">
				<?php $this->render_select( 'post_type', __( 'Content type', 'wakalang' ), $this->post_type_choices(), $filters['post_type'], __( 'All types', 'wakalang' ) ); ?>
				<?php $this->render_select( 'language', __( 'Language', 'wakalang' ), $language_choices, $filters['language'], __( 'All languages', 'wakalang' ) ); ?>
				<?php $this->render_select( 'status', __( 'Status', 'wakalang' ), $this->status_choices(), $filters['status'], __( 'Any status', 'wakalang' ), '' === $filters['language'] ); ?>
				<label>
					<?php esc_html_e( 'Search', 'wakalang' ); ?>
					<input type="search" name="search" value="<?php echo esc_attr( $filters['search'] ); ?>" />
				</label>
				<label>
					<?php esc_html_e( 'Updated since', 'wakalang' ); ?>
					<input type="date" name="updated_since" value="<?php echo esc_attr( $filters['updated_since'] ); ?>" />
				</label>
				<label>
					<?php esc_html_e( 'Updated until', 'wakalang' ); ?>
					<input type="date" name="updated_until" value="<?php echo esc_attr( $filters['updated_until'] ); ?>" />
				</label>
				<button type="submit" class="button"><?php esc_html_e( 'Filter', 'wakalang' ); ?></button>
				<?php if ( $this->has_active_filter( $filters ) ) : ?>
					<a class="button-link" href="<?php echo esc_url( menu_page_url( self::PAGE_SLUG, false ) ); ?>"><?php esc_html_e( 'Clear filters', 'wakalang' ); ?></a>
				<?php endif; ?>
			</p>
		</form>
		<?php
	}

	/**
	 * Render one `<label><select>` filter control.
	 *
	 * @param string               $name        Field name.
	 * @param string               $label       Field label.
	 * @param array<string,string> $choices     Options as value => label.
	 * @param string               $current     Currently selected value ('' for the empty option).
	 * @param string               $empty_label Label for the leading "any/all" option.
	 * @param bool                 $is_disabled Whether to render the `disabled` attribute.
	 * @return void
	 */
	private function render_select( $name, $label, array $choices, $current, $empty_label, $is_disabled = false ) {
		?>
		<label>
			<?php echo esc_html( $label ); ?>
			<select name="<?php echo esc_attr( $name ); ?>" <?php disabled( true, $is_disabled ); ?>>
				<option value=""><?php echo esc_html( $empty_label ); ?></option>
				<?php foreach ( $choices as $value => $choice_label ) : ?>
					<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $current, $value ); ?>><?php echo esc_html( $choice_label ); ?></option>
				<?php endforeach; ?>
			</select>
		</label>
		<?php
	}

	/**
	 * Render every non-empty `$filters` entry as a hidden `<input>` — the state
	 * that has no visible control of its own in the context it is rendered in
	 * (e.g. `orderby`/`order` in the GET filter form, or the whole filter set in
	 * the bulk-create POST form) so submitting does not silently drop it.
	 *
	 * @param array<string,mixed> $filters Filter state (or a subset of it).
	 * @return void
	 */
	private function render_filter_state_fields( array $filters ) {
		foreach ( $filters as $key => $value ) {
			if ( '' === $value ) {
				continue;
			}
			printf( '<input type="hidden" name="%s" value="%s" />', esc_attr( $key ), esc_attr( $value ) );
		}
	}

	/**
	 * Render the matrix table.
	 *
	 * @param array<string,mixed> $result  {@see TranslationHubMatrix::fetch()} result.
	 * @param array<string,mixed> $filters Current filter/sort state.
	 * @return void
	 */
	private function render_table( array $result, array $filters ) {
		$languages = $result['languages'];
		?>
		<table class="wp-list-table widefat fixed striped">
			<thead>
				<tr>
					<?php $this->render_sortable_header( $filters, 'title', __( 'Content', 'wakalang' ) ); ?>
					<?php foreach ( $languages as $language ) : ?>
						<th><?php echo esc_html( $language->display_name() ); ?></th>
					<?php endforeach; ?>
					<?php $this->render_sortable_header( $filters, 'updated', __( 'Updated', 'wakalang' ) ); ?>
				</tr>
			</thead>
			<tbody>
				<?php if ( empty( $result['rows'] ) ) : ?>
					<tr><td colspan="<?php echo esc_attr( (string) ( 2 + count( $languages ) ) ); ?>"><?php esc_html_e( 'No content matches the current filters.', 'wakalang' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $result['rows'] as $row ) : ?>
					<?php
					$anchor_id       = (int) $row['id'];
					$can_edit_anchor = current_user_can( 'edit_post', $anchor_id );
					?>
					<tr>
						<td>
							<strong><?php echo esc_html( $row['title'] ); ?></strong>
							<div class="wakalang-hub-cell-actions"><?php echo esc_html( $row['post_type'] ); ?></div>
						</td>
						<?php foreach ( $languages as $language ) : ?>
							<td><?php $this->render_cell( isset( $row['cells'][ $language->code() ] ) ? $row['cells'][ $language->code() ] : null, $anchor_id, $can_edit_anchor ); ?></td>
						<?php endforeach; ?>
						<td><?php echo esc_html( $this->format_updated( isset( $row['updated'] ) ? $row['updated'] : '' ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Render one sortable column header: a link toggling the sort direction for
	 * `$column`, marked with the active direction when it is the current sort.
	 *
	 * @param array<string,mixed> $filters Current filter/sort state.
	 * @param string              $column  One of {@see TranslationHubQuery::SORTABLE_COLUMNS}' keys.
	 * @param string              $label   Column label.
	 * @return void
	 */
	private function render_sortable_header( array $filters, $column, $label ) {
		$is_active = $filters['orderby'] === $column;
		$classes   = 'wakalang-hub-sortable';
		if ( $is_active ) {
			$classes .= ' wakalang-hub-sortable--' . ( 'ASC' === $filters['order'] ? 'asc' : 'desc' );
		}
		?>
		<th class="<?php echo esc_attr( $classes ); ?>">
			<a href="<?php echo esc_url( $this->sort_url( $filters, $column ) ); ?>">
				<?php echo esc_html( $label ); ?>
				<?php if ( $is_active ) : ?>
					<span aria-hidden="true"><?php echo 'ASC' === $filters['order'] ? '&#9650;' : '&#9660;'; ?></span>
				<?php endif; ?>
			</a>
		</th>
		<?php
	}

	/**
	 * Build the URL that sorts by `$column`, preserving every other current
	 * filter and toggling direction when `$column` is already the active sort.
	 *
	 * @param array<string,mixed> $filters Current filter/sort state.
	 * @param string              $column  Target sort column.
	 * @return string
	 */
	private function sort_url( array $filters, $column ) {
		$next_order = ( $filters['orderby'] === $column && 'ASC' === $filters['order'] ) ? 'DESC' : 'ASC';

		return $this->filtered_url(
			$filters,
			array( 'paged', 'orderby', 'order' ),
			array(
				'orderby' => $column,
				'order'   => $next_order,
			)
		);
	}

	/**
	 * Render one (row, language) cell: a status badge plus its action link.
	 *
	 * Action links use a page-local `.wakalang-hub-cell-actions` wrapper, not
	 * WordPress core's `.row-actions` — that class is hover/focus-revealed by
	 * wp-admin's list-table CSS (built for `WP_List_Table`'s own markup
	 * contract), which would hide these links until the row is hovered.
	 *
	 * An untranslated cell the current user may act on (`edit_post` on the
	 * anchor) also gets a bulk-selection checkbox (issue #443); the checkbox
	 * value encodes `{anchor_id}:{language_code}` since selection spans several
	 * rows and language columns in one submission. `$can_edit_anchor` is
	 * computed once per row by the caller — it does not vary across a row's
	 * language columns, so it is passed in rather than re-checked per cell.
	 *
	 * @param array<string,mixed>|null $cell            Cell data, or null if the language is unknown.
	 * @param int                      $anchor_id       The owning row's anchor post id (for "create translation").
	 * @param bool                     $can_edit_anchor Whether the current user may edit the anchor post.
	 * @return void
	 */
	private function render_cell( $cell, $anchor_id, $can_edit_anchor ) {
		if ( null === $cell ) {
			return;
		}

		$status_class = 'wakalang-hub-status--' . sanitize_html_class( $cell['status'] );
		$origin       = $this->origin_label( isset( $cell['translation_status'] ) ? $cell['translation_status'] : null );
		?>
		<span class="wakalang-hub-status <?php echo esc_attr( $status_class ); ?>"><?php echo esc_html( $this->status_label( $cell['status'] ) ); ?></span>
		<?php if ( ! empty( $cell['needs_update'] ) ) : ?>
			<span class="wakalang-hub-status wakalang-hub-status--needs-update"><?php esc_html_e( 'Needs update', 'wakalang' ); ?></span>
		<?php endif; ?>
		<?php if ( '' !== $origin ) : ?>
			<span class="wakalang-hub-status wakalang-hub-status--origin-<?php echo esc_attr( sanitize_html_class( (string) $cell['translation_status'] ) ); ?>"><?php echo esc_html( $origin ); ?></span>
		<?php endif; ?>
		<div class="wakalang-hub-cell-actions">
			<?php $this->render_action_descriptors( $this->cell_actions( $cell, $anchor_id, $can_edit_anchor ) ); ?>
		</div>
		<?php
	}

	/**
	 * Build the Free action descriptors for one cell and let add-ons append
	 * their own controls without echoing raw markup (Issue #730).
	 *
	 * @param array<string,mixed> $cell            Cell data.
	 * @param int                 $anchor_id       Default-language anchor id.
	 * @param bool                $can_edit_anchor Whether the current user may edit the anchor.
	 * @return array<int,array<string,mixed>>
	 */
	private function cell_actions( array $cell, $anchor_id, $can_edit_anchor ) {
		$actions = array();

		if ( ! empty( $cell['post_id'] ) ) {
			$actions[] = array(
				'type'  => 'link',
				'label' => __( 'Edit', 'wakalang' ),
				'url'   => (string) get_edit_post_link( (int) $cell['post_id'], 'url' ),
			);

			$permalink = 'published' === $cell['status'] ? get_permalink( (int) $cell['post_id'] ) : false;
			if ( $permalink ) {
				$actions[] = array(
					'type'   => 'link',
					'label'  => __( 'View', 'wakalang' ),
					'url'    => (string) $permalink,
					'target' => '_blank',
				);
			}
		} elseif ( 'untranslated' === $cell['status'] ) {
			if ( $can_edit_anchor ) {
				$actions[] = array(
					'type'  => 'checkbox',
					'label' => __( 'Select', 'wakalang' ),
					'name'  => self::SELECTION_FIELD . '[]',
					'value' => $anchor_id . ':' . $cell['language'],
					'class' => 'wakalang-hub-select',
				);
			}

			$actions[] = array(
				'type'  => 'link',
				'label' => __( 'Create translation', 'wakalang' ),
				'url'   => PostTranslationMetaBox::create_translation_url( $anchor_id, (string) $cell['language'] ),
				'class' => 'button button-small',
			);
		}

		/**
		 * Filters the safely rendered action descriptors for one Translation Hub cell.
		 *
		 * @since 0.6.22
		 *
		 * @param array<int,array<string,mixed>> $actions   Free action descriptors.
		 * @param array<string,mixed>            $cell      Cell data.
		 * @param int                            $anchor_id Default-language anchor post id.
		 */
		return (array) apply_filters( 'wakalang_translation_hub_cell_actions', $actions, $cell, (int) $anchor_id );
	}

	/**
	 * Render the Translation Hub bulk toolbar through the public descriptor
	 * filter. With no add-on this is exactly the historical Free submit button.
	 *
	 * @return void
	 */
	private function render_bulk_actions() {
		$actions = array(
			array(
				'type'  => 'button',
				'label' => __( 'Create translations for selected', 'wakalang' ),
				'name'  => self::BULK_CREATE_FIELD,
				'value' => '1',
				'class' => 'button button-primary',
			),
		);

		/**
		 * Filters the safely rendered controls below the Translation Hub matrix.
		 *
		 * @since 0.6.22
		 *
		 * @param array<int,array<string,mixed>> $actions Free bulk controls.
		 */
		$actions = (array) apply_filters( 'wakalang_translation_hub_bulk_actions', $actions );

		// Keep this wrapper margin-neutral. The original Free control used
		// submit_button( ..., false ), so introducing a core-styled <p> here would
		// move the button down by the default wp-admin submit margin.
		echo '<div class="wakalang-hub-bulk-actions">';
		$this->render_action_descriptors( $actions );
		echo '</div>';
	}

	/**
	 * Render allow-listed link/button/checkbox descriptors. Add-ons supply data,
	 * while Free owns escaping and markup so this public seam cannot inject raw HTML.
	 *
	 * @param array<int,mixed> $actions Action descriptors (validated per element).
	 * @return void
	 */
	private function render_action_descriptors( array $actions ) {
		$previous_type = '';

		foreach ( $actions as $action ) {
			if ( ! is_array( $action ) || empty( $action['type'] ) || empty( $action['label'] ) ) {
				continue;
			}

			$type  = sanitize_key( (string) $action['type'] );
			$label = (string) $action['label'];
			$class = isset( $action['class'] ) ? (string) $action['class'] : '';

			if ( 'link' === $type && ! empty( $action['url'] ) ) {
				if ( 'link' === $previous_type ) {
					echo ' | ';
				} elseif ( '' !== $previous_type ) {
					echo ' ';
				}

				$target = isset( $action['target'] ) && '_blank' === $action['target'] ? ' target="_blank" rel="noopener noreferrer"' : '';
				printf( '<a href="%1$s" class="%2$s"%3$s>%4$s</a>', esc_url( (string) $action['url'] ), esc_attr( $class ), $target, esc_html( $label ) );
				$previous_type = $type;
				continue;
			}

			if ( 'button' === $type && ! empty( $action['name'] ) ) {
				if ( '' !== $previous_type ) {
					echo ' ';
				}

				printf( '<button type="submit" name="%1$s" value="%2$s" class="%3$s">%4$s</button>', esc_attr( (string) $action['name'] ), esc_attr( isset( $action['value'] ) ? (string) $action['value'] : '1' ), esc_attr( $class ), esc_html( $label ) );
				$previous_type = $type;
				continue;
			}

			if ( 'checkbox' === $type && ! empty( $action['name'] ) ) {
				if ( '' !== $previous_type ) {
					echo ' ';
				}

				printf( '<label class="%1$s"><input type="checkbox" name="%2$s" value="%3$s"%4$s /> %5$s</label>', esc_attr( $class ), esc_attr( (string) $action['name'] ), esc_attr( isset( $action['value'] ) ? (string) $action['value'] : '1' ), ! empty( $action['checked'] ) ? ' checked="checked"' : '', esc_html( $label ) );
				$previous_type = $type;
			}
		}
	}

	/**
	 * Render prev/next pagination.
	 *
	 * @param array<string,mixed> $result  {@see TranslationHubMatrix::fetch()} result.
	 * @param array<string,mixed> $filters Current filter state.
	 * @return void
	 */
	private function render_pagination( array $result, array $filters ) {
		$total_pages = (int) ceil( max( 0, (int) $result['total'] ) / max( 1, (int) $result['per_page'] ) );

		if ( $total_pages <= 1 ) {
			return;
		}

		$page = (int) $result['page'];
		?>
		<p class="wakalang-hub-pagination">
			<?php if ( $page > 1 ) : ?>
				<a class="button" href="<?php echo esc_url( $this->page_url( $filters, $page - 1 ) ); ?>">&laquo; <?php esc_html_e( 'Previous', 'wakalang' ); ?></a>
			<?php endif; ?>
			<?php
			printf(
				/* translators: 1: current page, 2: total pages */
				esc_html__( 'Page %1$d of %2$d', 'wakalang' ),
				(int) $page,
				(int) $total_pages
			);
			?>
			<?php if ( $page < $total_pages ) : ?>
				<a class="button" href="<?php echo esc_url( $this->page_url( $filters, $page + 1 ) ); ?>"><?php esc_html_e( 'Next', 'wakalang' ); ?> &raquo;</a>
			<?php endif; ?>
		</p>
		<?php
	}

	/**
	 * Build the URL for a given page number, preserving the current filters.
	 *
	 * @param array<string,mixed> $filters Current filter state.
	 * @param int                 $page    Target page number.
	 * @return string
	 */
	private function page_url( array $filters, $page ) {
		return $this->filtered_url( $filters, array( 'paged' ), array( 'paged' => max( 1, (int) $page ) ) );
	}

	/**
	 * The CSV export URL for the current filters (issue #443): a plain GET
	 * link, matching this screen's existing GET-state design so an export URL
	 * is itself shareable/bookmarkable.
	 *
	 * @param array<string,mixed> $filters Current filter/sort state.
	 * @return string
	 */
	private function export_csv_url( array $filters ) {
		return $this->filtered_url( $filters, array( 'paged' ), array( self::EXPORT_VAR => 'csv' ) );
	}

	/**
	 * Build a Translation Hub URL from the current filter/sort state: every
	 * non-empty `$filters` entry except `$exclude`, plus `$overrides` applied
	 * last. The shared core behind every link this screen builds off its own
	 * state — pagination, column sorting, and the CSV export link all differ
	 * only in which keys they drop and which they set.
	 *
	 * @param array<string,mixed> $filters   Current filter/sort state.
	 * @param string[]            $exclude   Filter keys to drop entirely.
	 * @param array<string,mixed> $overrides Keys to set (or overwrite) after filtering.
	 * @return string
	 */
	private function filtered_url( array $filters, array $exclude, array $overrides ) {
		$args = array();
		foreach ( $filters as $key => $value ) {
			if ( in_array( $key, $exclude, true ) || '' === $value ) {
				continue;
			}
			$args[ $key ] = $value;
		}

		return add_query_arg( array_merge( $args, $overrides ), menu_page_url( self::PAGE_SLUG, false ) );
	}

	/**
	 * Stream a CSV export of the current filtered result set, if requested.
	 *
	 * Hooked on `load-{hook}` (this page only), so it runs before any HTML is
	 * sent. Read-only and capability-gated like the rest of this GET-driven
	 * screen; no nonce (see the class docblock and {@see render()}'s own
	 * filter state) — the export mirrors exactly what is already on screen for
	 * this capability, just as a CSV rather than a table.
	 *
	 * @return void
	 */
	public function maybe_export_csv() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only export of the already-visible filtered view; capability + language allow-list scoped below.
		if ( ! isset( $_GET[ self::EXPORT_VAR ] ) || 'csv' !== sanitize_key( wp_unslash( $_GET[ self::EXPORT_VAR ] ) ) ) {
			return;
		}

		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		$scoped = $this->scoped_result( $_GET, self::CSV_EXPORT_LIMIT, 1 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see note above.

		$this->send_csv( $this->csv_rows( $scoped['result'] ) );
	}

	/**
	 * Parse `$get` into filters, scope both the `language` filter and the
	 * result's language columns to the current user's allow-list, and fetch
	 * the matching page from the matrix — the shared preamble {@see render()}
	 * and {@see maybe_export_csv()} both need before they diverge on page size
	 * (the on-screen page vs. the whole filtered set for a CSV export).
	 *
	 * @param array<string,mixed> $get      Raw request array (`$_GET`-shaped).
	 * @param int                 $per_page Page size.
	 * @param int|null            $page     Page number, or null to use the request's own `paged` value.
	 * @return array{filters:array<string,mixed>,result:array<string,mixed>}
	 */
	private function scoped_result( array $get, $per_page, $page = null ) {
		$filters = $this->filters_from_request( $get );
		$filters = $this->scope_filters_to_allowed_languages( $filters, get_current_user_id() );
		$page    = null === $page ? $filters['paged'] : (int) $page;

		$result              = $this->matrix->fetch( $filters, $page, $per_page );
		$result['languages'] = $this->visible_languages( $result['languages'], get_current_user_id() );

		return array(
			'filters' => $filters,
			'result'  => $result,
		);
	}

	/**
	 * Build the CSV rows (header first) for a matrix result — pure and
	 * directly testable, separate from the header/stream I/O in {@see send_csv()}.
	 *
	 * @param array<string,mixed> $result {@see TranslationHubMatrix::fetch()} result.
	 * @return array<int,array<int,string>>
	 */
	public function csv_rows( array $result ) {
		$languages = $result['languages'];

		$header = array(
			__( 'Content', 'wakalang' ),
			__( 'Content type', 'wakalang' ),
			__( 'Updated', 'wakalang' ),
		);
		foreach ( $languages as $language ) {
			$header[] = $language->display_name();
		}
		// Origin columns (issue #725) are appended after every status column
		// rather than interleaved, so the existing language-status columns keep
		// their column position for anyone already reading this export by offset.
		foreach ( $languages as $language ) {
			/* translators: %s: language display name. */
			$header[] = sprintf( __( '%s origin', 'wakalang' ), $language->display_name() );
		}

		$rows = array( $header );

		foreach ( $result['rows'] as $row ) {
			$line = array(
				isset( $row['title'] ) ? (string) $row['title'] : '',
				isset( $row['post_type'] ) ? (string) $row['post_type'] : '',
				$this->format_updated( isset( $row['updated'] ) ? $row['updated'] : '' ),
			);

			$cells = array();
			foreach ( $languages as $language ) {
				$cells[ $language->code() ] = isset( $row['cells'][ $language->code() ] ) ? $row['cells'][ $language->code() ] : null;
				$line[]                     = $this->csv_cell_label( $cells[ $language->code() ] );
			}
			foreach ( $languages as $language ) {
				$line[] = $this->csv_cell_origin( $cells[ $language->code() ] );
			}

			$rows[] = $line;
		}

		return $rows;
	}

	/**
	 * The CSV label for one cell: its status label, plus a "needs update" suffix.
	 *
	 * @param array<string,mixed>|null $cell Cell data, or null if the language is unknown.
	 * @return string
	 */
	private function csv_cell_label( $cell ) {
		if ( null === $cell ) {
			return '';
		}

		$label = $this->status_label( $cell['status'] );
		if ( ! empty( $cell['needs_update'] ) ) {
			$label .= ' (' . __( 'Needs update', 'wakalang' ) . ')';
		}

		return $label;
	}

	/**
	 * The CSV label for one cell's translation-status origin (issue #725):
	 * blank for an untranslated cell or a manual translation, a short label
	 * otherwise (mirrors {@see origin_label()}, the on-screen badge equivalent).
	 *
	 * @param array<string,mixed>|null $cell Cell data, or null if the language is unknown.
	 * @return string
	 */
	private function csv_cell_origin( $cell ) {
		if ( null === $cell ) {
			return '';
		}

		return $this->origin_label( isset( $cell['translation_status'] ) ? $cell['translation_status'] : null );
	}

	/**
	 * Stream the CSV rows as a file download and stop.
	 *
	 * Overridable seam: sending real headers and ending the request can never
	 * run inside the test process, so the unit suite captures the rows instead
	 * of executing this body (mirrors {@see ToolsPage::send_download()}).
	 *
	 * @codeCoverageIgnore
	 *
	 * @param array<int,array<int,string>> $rows CSV rows (header first).
	 * @return void
	 */
	protected function send_csv( array $rows ) {
		nocache_headers();
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="translation-hub.csv"' );

		$handle = fopen( 'php://output', 'w' );
		foreach ( $rows as $row ) {
			fputcsv( $handle, $row );
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closing the php://output stream opened above, not a local file; WP_Filesystem has no equivalent for streaming a download to the response body.

		exit;
	}

	/**
	 * Dispatch a bulk "create translation" POST from the matrix form (issue #443).
	 *
	 * Reuses {@see PostTranslationMetaBox::CREATE_NONCE} for the nonce check and
	 * the same per-post `edit_post` capability check the single-cell
	 * admin-post.php action performs, so the bulk path never grants more than
	 * that existing route already allows. Each selected pair is independently
	 * re-validated against the current user's language allow-list (Issue
	 * #304) before it ever reaches {@see BulkTranslationDraftService}, since a
	 * crafted POST body could otherwise name a language whose column was never
	 * rendered for a restricted user.
	 *
	 * @return void
	 */
	public function handle_bulk_create() {
		if ( ! isset( $_POST[ self::BULK_CREATE_FIELD ] ) ) {
			return;
		}

		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		check_admin_referer( PostTranslationMetaBox::CREATE_NONCE );

		$raw = isset( $_POST[ self::SELECTION_FIELD ] ) && is_array( $_POST[ self::SELECTION_FIELD ] ) ? array_map(
			static function ( $value ) {
				return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
			},
			// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the bulk nonce is verified above; each scalar checkbox value is sanitized before parse_selection() validates its id and language.
			wp_unslash( $_POST[ self::SELECTION_FIELD ] )
		) : array();
		$user_id = get_current_user_id();
		$pairs   = array();

		foreach ( (array) $raw as $value ) {
			$pair = $this->parse_selection( (string) $value );

			if ( null === $pair ) {
				continue;
			}

			if ( ! current_user_can( 'edit_post', $pair['post_id'] ) ) {
				continue;
			}

			if ( ! $this->permissions->can_access_language( $user_id, $pair['language'] ) ) {
				continue;
			}

			$pairs[] = $pair;
		}

		$result = $this->bulk_create->create_for_pairs( $pairs );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above; re-parses the hidden filter-state fields the matrix form carried through.
		$posted_filters = $this->filters_from_request( wp_unslash( $_POST ) );

		wp_safe_redirect(
			$this->filtered_url(
				$posted_filters,
				array(),
				array(
					self::BULK_STATUS_VAR => 1,
					'created'             => (int) $result['created'],
					'skipped'             => (int) $result['skipped'],
				)
			)
		);
		exit;
	}

	/**
	 * Parse one `"{post_id}:{language_code}"` selection checkbox value.
	 *
	 * @param string $value Raw checkbox value.
	 * @return array{post_id:int,language:string}|null Null when malformed.
	 */
	private function parse_selection( $value ) {
		if ( 1 !== substr_count( $value, ':' ) ) {
			return null;
		}

		list( $post_id, $language ) = explode( ':', $value, 2 );
		$post_id                    = (int) $post_id;
		$language                   = sanitize_key( $language );

		if ( $post_id <= 0 || '' === $language ) {
			return null;
		}

		return array(
			'post_id'  => $post_id,
			'language' => $language,
		);
	}

	/**
	 * Render the bulk-create result notice from the redirect's query args.
	 *
	 * Read-only summary of an action already nonce-verified before redirecting
	 * here (see {@see handle_bulk_create()}); no state change, so no nonce is
	 * re-checked (same rationale as {@see PostListLanguageFlags::render_bulk_action_notice()}).
	 *
	 * @return void
	 */
	private function render_bulk_notice() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only summary of an already-verified bulk action redirect; no state change.
		if ( ! isset( $_GET[ self::BULK_STATUS_VAR ] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see note above.
		$created = isset( $_GET['created'] ) ? (int) $_GET['created'] : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see note above.
		$skipped = isset( $_GET['skipped'] ) ? (int) $_GET['skipped'] : 0;

		printf(
			'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: 1: number of translation drafts created, 2: number of selections skipped. */
					__( 'Created %1$d translation draft(s); skipped %2$d.', 'wakalang' ),
					$created,
					$skipped
				)
			)
		);
	}

	/**
	 * Whether any filter is currently active (for the "clear filters" link).
	 * Sort state is not a "filter" for this purpose — like `paged`, it is
	 * excluded so a merely-sorted, unfiltered view does not show the link.
	 *
	 * @param array<string,mixed> $filters Current filter state.
	 * @return bool
	 */
	private function has_active_filter( array $filters ) {
		foreach ( array( 'post_type', 'language', 'status', 'search', 'updated_since', 'updated_until' ) as $key ) {
			if ( '' !== $filters[ $key ] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Post-type filter options: translatable types the current user may edit.
	 *
	 * @return array<string,string>
	 */
	private function post_type_choices() {
		$choices = array();
		foreach ( $this->post_types->all() as $slug ) {
			$object = get_post_type_object( $slug );
			if ( $object && isset( $object->cap->edit_posts ) && ! current_user_can( $object->cap->edit_posts ) ) {
				continue;
			}
			$choices[ $slug ] = $this->post_types->label( $slug );
		}

		return $choices;
	}

	/**
	 * Status filter options.
	 *
	 * @return array<string,string>
	 */
	private function status_choices() {
		if ( null === $this->status_choices_cache ) {
			$this->status_choices_cache = array(
				'untranslated' => __( 'Untranslated', 'wakalang' ),
				'draft'        => __( 'Draft', 'wakalang' ),
				'published'    => __( 'Published', 'wakalang' ),
				'needs_update' => __( 'Needs update', 'wakalang' ),
			);
		}

		return $this->status_choices_cache;
	}

	/**
	 * Human label for a cell status (including add-on statuses this class does
	 * not itself produce, e.g. Pro's "pending_review" — falls back to the raw
	 * value so an unrecognised status still renders legibly).
	 *
	 * @param string $status Status value.
	 * @return string
	 */
	private function status_label( $status ) {
		$labels = $this->status_choices();

		return isset( $labels[ $status ] ) ? $labels[ $status ] : ucwords( str_replace( '_', ' ', (string) $status ) );
	}

	/**
	 * Human label for a cell's translation-status provenance (issue #725):
	 * blank for 'manual' (the overwhelming default — a badge would just be
	 * noise) and for an untranslated cell (`null`), a short badge for anything
	 * else so an AI-generated or imported translation is visible at a glance.
	 *
	 * @param string|null $translation_status The cell's link's translation_status, or null when untranslated.
	 * @return string
	 */
	private function origin_label( $translation_status ) {
		$labels = array(
			'ai'          => __( 'AI', 'wakalang' ),
			'ai_reviewed' => __( 'AI (reviewed)', 'wakalang' ),
			'imported'    => __( 'Imported', 'wakalang' ),
		);

		return isset( $labels[ $translation_status ] ) ? $labels[ $translation_status ] : '';
	}

	/**
	 * Validate a `Y-m-d` date filter value.
	 *
	 * @param mixed $value Raw request value.
	 * @return string The value unchanged if it looks like `Y-m-d`, otherwise ''.
	 */
	private function sanitize_date( $value ) {
		$value = is_string( $value ) ? trim( wp_unslash( $value ) ) : '';

		return ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) ? $value : '';
	}

	/**
	 * Validate an `orderby` filter value against the query's sortable-column
	 * allowlist, falling back to the default column.
	 *
	 * @param mixed $value Raw request value.
	 * @return string
	 */
	private function sanitize_orderby( $value ) {
		$value = is_string( $value ) ? sanitize_key( wp_unslash( $value ) ) : '';

		return isset( TranslationHubQuery::SORTABLE_COLUMNS[ $value ] ) ? $value : TranslationHubQuery::DEFAULT_ORDERBY;
	}

	/**
	 * Validate an `order` filter value, falling back to the default direction.
	 *
	 * @param mixed $value Raw request value.
	 * @return string 'ASC' or 'DESC'.
	 */
	private function sanitize_order( $value ) {
		$value = is_string( $value ) ? strtoupper( sanitize_key( wp_unslash( $value ) ) ) : '';

		return in_array( $value, array( 'ASC', 'DESC' ), true ) ? $value : TranslationHubQuery::DEFAULT_ORDER;
	}

	/**
	 * Format a `Y-m-d H:i:s` GMT timestamp for display, trimmed to the minute.
	 *
	 * @param mixed $value Raw `updated` row value.
	 * @return string
	 */
	private function format_updated( $value ) {
		$value = (string) $value;

		return '' !== $value ? substr( $value, 0, 16 ) : '';
	}
}
